<?php
namespace App\Services;

/** Conservative, shared native refusal recognition; never infers consent. */
final class NativeFlowStop
{
    public static function matches(string $text): bool
    {
        // Channel-specific call refusal is not a prohibition on written contact.
        // Contextual objections do not become a permanent stop.
        return (bool)preg_match('/(?:\b(?:стоп|stop|hold|отписка)\b|не\s+(?:пишите|пиши|связывайтесь|связывайся|контактируйте)|прекратите(?!\s+(?:звонить|звонки|созваниваться))|удалите\s+(?:мой\s+)?номер|жазбаңыз|жазба|хабарласпаңыз|нөмірімді\s+өшіріңіз|отказываюсь\s+от\s+(?:рассылки|сообщений|контактов))/ui',$text);
    }
    /** Canonical inbound text bound to the exact lead, person, phone and conversation. */
    public static function noCall(int $leadId, int $conversationId): bool
    {
        $rows=\Illuminate\Support\Facades\DB::table('owner_whatsapp_messages as m')
            ->join('owner_whatsapp_conversations as c','c.id','=','m.conversation_id')
            ->join('leads as l','l.id','=','c.lead_id')
            ->join('aidos_sender_links as sl',function ($j) { $j->on('sl.lead_id','=','l.id')->on('sl.person_id','=','l.person_id')->on('sl.canonical_phone','=','c.canonical_phone'); })
            ->leftJoin('aidos_native_ingress as i',function ($j) { $j->on('i.message_id','=','m.id')->on('i.lead_id','=','l.id')->on('i.conversation_id','=','c.id'); })
            ->where('l.id',$leadId)->where('c.id',$conversationId)->whereColumn('c.person_id','l.person_id')
            ->where('sl.inactive_by_adapter',0)->where('m.direction','inbound')->lockForUpdate()
            ->get(['m.body','m.provider_message_id','c.canonical_phone','i.id as ingress_id','i.state as ingress_state','i.body_sha256','i.processed_sha256']);
        foreach ($rows as $row) {
            if (!preg_match('/\A7[0-9]{10}\z/',(string)$row->canonical_phone) || !preg_match('/\A[A-Za-z0-9_@.:-]{12,255}\z/',(string)$row->provider_message_id)) continue;
            if (!is_string($row->body) || trim($row->body)==='' || preg_match('/\A(?:\[(?:audio|image|video)\]|<media:[^>]+>)/i',trim($row->body))) continue;
            // An ingress record, when present, must authenticate this exact body.
            if ($row->ingress_id!==null && ($row->ingress_state!=='processed' || !is_string($row->processed_sha256) || !hash_equals((string)$row->body_sha256,hash('sha256',$row->body)) || !hash_equals($row->processed_sha256,hash('sha256',$row->body)))) continue;
            if (self::noCallText($row->body)) return true;
        }
        return false;
    }
    public static function noCallText(string $text): bool
    {
        return (bool)preg_match('/(?:не\s+(?:звоните|звони|позвоните|звонить)|не\s+(?:надо|нужно)\s+звонить|прекратите\s+(?:звонить|звонки|созваниваться)|қоңырау\s+шалмаңыз)/ui',$text);
    }

}
