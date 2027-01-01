<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** One durable claim per fixed CRM job; network is never inside a DB transaction. */
final class NativeFlowLedger
{
    /** Caller performs identity, CRM stage/touch and STOP/owner checks under the same lock. */
    public function claim(int $id, string $now, callable $lockedGuard): bool
    {
        return DB::transaction(function () use ($id,$now,$lockedGuard) {
            $job=DB::table('aidos_native_jobs')->where('id',$id)->lockForUpdate()->first();
            if (!$job || $job->state!=='waiting' || $job->due_at>$now || !$lockedGuard($job)) return false;
            return DB::table('aidos_native_jobs')->where('id',$id)->where('state','waiting')
                ->update(['state'=>'sending','updated_at'=>$now])===1;
        },3);
    }

    /** A missing/ambiguous gateway response is terminal uncertainty, never a replay. */
    public function submitted(int $id, ?string $providerId, string $now): bool
    {
        $valid=is_string($providerId) && preg_match('/\A[A-Za-z0-9_@.:-]{12,255}\z/',$providerId);
        return DB::table('aidos_native_jobs')->where('id',$id)->where('state','sending')->update([
            'state'=>$valid?'awaiting_receipt':'uncertain',
            'provider_id'=>$valid?$providerId:null,
            'updated_at'=>$now,
        ])===1;
    }

    /** Only a confirmed native message with this ID and body can advance a job. */
    public function confirm(int $id, string $providerId, string $body, string $confirmedAt): bool
    {
        return DB::transaction(function () use ($id,$providerId,$body,$confirmedAt) {
            $job=DB::table('aidos_native_jobs')->where('id',$id)->lockForUpdate()->first();
            if (!$job || $job->state!=='awaiting_receipt' || !$job->provider_id ||
                !hash_equals(AidosWhatsAppTranscript::providerCore($job->provider_id),AidosWhatsAppTranscript::providerCore($providerId)) ||
                !hash_equals($job->body_sha256,hash('sha256',$body))) return false;
            $message=DB::table('owner_whatsapp_messages')->where('conversation_id',$job->conversation_id)
                ->where('provider_message_id',$providerId)->where('direction','outbound')
                ->whereIn('delivery_status',['sent','delivered','read','played'])->lockForUpdate()->first();
            if (!$message || !hash_equals(hash('sha256',$message->body),$job->body_sha256)) return false;
            return DB::table('aidos_native_jobs')->where('id',$id)->where('state','awaiting_receipt')->update([
                'state'=>'sent','confirmed_at'=>$confirmedAt,'updated_at'=>$confirmedAt,
            ])===1;
        },3);
    }
}
