<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

/** Check actual prior deliveries; only verified earlier scheduled steps are exempt. */
final class NativeFlowDuplicateGuard
{
    private static function tokens(string $body): array
    {
        $body=str_replace('ё','е',mb_strtolower($body,'UTF-8'));
        preg_match_all('/[a-zа-я0-9]{4,}/u',$body,$matches);
        $stop=['если','тогда','сейчас','можно','нужно','будем','сайт','сайта','кнопки','кнопку','клиент','клиента','напишите','пришлите','материалов','материалы','фото','лого','пример','примеры','принял','понял','передаю','правки','правку','обновим','страницу','ссылку','просмотр','сюда','третье','третью','четвертое','четвертую','ниже','выше','маркетологу','версию','новую','пришлю','поднять','опустить','обрезать'];
        return array_unique(array_map(fn($w)=>mb_substr($w,0,7,'UTF-8'),array_diff($matches[0],$stop)));
    }
    private static function similar(string $a,string $b): bool
    {
        $x=self::tokens($a);$y=self::tokens($b);
        return count($x)>=3 && count($y)>=3 && count(array_intersect($x,$y))/min(count($x),count($y))>=0.42;
    }
    public static function matchesPrior(string $prior, string $body): bool
    {
        return trim($prior) === trim($body) || self::similar($prior, $body);
    }

    public function clear(object $campaign, object $job, ?int &$duplicateMessage = null): bool
    {
        $duplicateMessage = null;
        if ($campaign->legacy_row_sha256) {
            if (!is_string($campaign->legacy_history_json) || !is_string($campaign->legacy_history_sha256) || !hash_equals($campaign->legacy_history_sha256,hash('sha256',$campaign->legacy_history_json))) return false;
            try { $history=json_decode($campaign->legacy_history_json,true,32,JSON_THROW_ON_ERROR); } catch (\Throwable $e) { return false; }
            if (!is_array($history) || !array_is_list($history)) return false;
            foreach ($history as $h) {
                if (!is_array($h) || !is_string($h['body']??null) || !is_string($h['sent_at']??null) || !is_string($h['body_sha256']??null) || !hash_equals($h['body_sha256'],hash('sha256',$h['body']))) return false;
                try { $time=new \DateTimeImmutable($h['sent_at']); } catch (\Throwable $e) { return false; }
                if (trim($h['body'])===trim($job->body)) return false;
                if (!self::similar($h['body'],$job->body)) continue;
                $sealed=$campaign->active_provider_id ? AidosWhatsAppTranscript::legacyMessage($campaign,$campaign->active_provider_id) : null;
                $proven=$sealed && AidosWhatsAppTranscript::providerCore($h['provider_id']??'')===AidosWhatsAppTranscript::providerCore($campaign->active_provider_id) && hash_equals($sealed['body_sha256'],$h['body_sha256']);
                if (is_string($h['source_receipt_id']??null) && AidosWhatsAppTranscript::providerCore($h['source_receipt_id'])===AidosWhatsAppTranscript::providerCore($campaign->source_provider_id)) {
                    for ($i=0;$i<(int)$campaign->next_step;$i++) if ($h['body']===NativeFlowSchedule::TEXTS[$campaign->direction][$i]) {$proven=true;break;}
                }
                if (!$proven) return false;
            }
        }
        $rows=DB::table('owner_whatsapp_messages')->where('conversation_id',$job->conversation_id)->where('direction','outbound')
            ->lockForUpdate()->get();
        foreach ($rows as $row) {
            if (!$row->occurred_at || !is_string($row->body) || !is_string($row->provider_message_id)) return false;
            $confirmed = in_array($row->delivery_status,['sent','delivered','read','played'],true)
                && AidosWhatsAppTranscript::providerCore($row->provider_message_id);
            if (trim($row->body)===trim($job->body)) {
                if ($confirmed) $duplicateMessage=(int)$row->id;
                return false;
            }
            if (!self::similar($row->body,$job->body)) continue;
            $core=AidosWhatsAppTranscript::providerCore($row->provider_message_id);
            if (!in_array($row->delivery_status,['sent','delivered','read','played'],true) || !$core) return false;
            $sealed=$campaign->active_provider_id ? AidosWhatsAppTranscript::legacyMessage($campaign,$campaign->active_provider_id) : null;
            $proven=$sealed && $core===AidosWhatsAppTranscript::providerCore($campaign->active_provider_id) && hash_equals($sealed['body_sha256'],hash('sha256',$row->body));
            for ($i=0;$i<(int)$campaign->next_step;$i++) {
                if (!NativeFlowSchedule::validBody($campaign->direction,$i,$row->body)) continue;
                $earlier=DB::table('aidos_native_jobs')->where('identity',NativeFlowSchedule::jobIdentity($campaign,$i))->where('state','sent')->lockForUpdate()->first();
                if ($earlier && $earlier->provider_id && $earlier->body===$row->body && AidosWhatsAppTranscript::providerCore($earlier->provider_id)===$core) { $proven=true;break; }
                // A migrated campaign carries only its last exact, source-verified receipt.
                if ($i===(int)$campaign->next_step-1 && $campaign->legacy_row_sha256 && $campaign->active_provider_id && AidosWhatsAppTranscript::providerCore($campaign->active_provider_id)===$core) { $proven=true;break; }
            }
            if (!$proven) {
                $duplicateMessage=(int)$row->id;
                return false;
            }
        }
        return true;
    }
}
