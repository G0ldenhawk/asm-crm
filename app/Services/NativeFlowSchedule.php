<?php
namespace App\Services;

/** Fixed, deterministic owner-authorized timetable; no IO, send, or stage effects. */
final class NativeFlowSchedule
{
    private const ZONE = 'Asia/Almaty';
    public const PIPELINES = [
        'investment' => ['new'=>23, 'chat'=>24, 'lost1'=>25, 'lost2'=>26, 'manual'=>27, 'meeting'=>31, 'hour'=>11],
        'consulting' => ['new'=>7, 'chat'=>8, 'lost1'=>9, 'lost2'=>10, 'manual'=>11, 'meeting'=>33, 'hour'=>11],
    ];
    public const TEXTS = [
        'investment' => [
            'Подскажите, пожалуйста, вы планируете самостоятельно строить или хотите просто проинвестировать?',
            'Может быть, у вас есть ещё какие-то вопросы? Задавайте, с удовольствием отвечу.',
            'Добрый день, как ваши дела сегодня? Как насчёт созвона с нашим Директором для уточнения деталей? Сегодня ближе к вечеру удобно будет?',
            'Добрый день, как вы? Если ещё актуально, давайте согласуем время для созвона, чтобы закрыть все вопросы по инвестированию в жилой комплекс.',
            'Добрый день, подскажите, пожалуйста, ваша заявка по инвестированию актуальна?',
        ],
        'consulting' => [
            'Подскажите, пожалуйста, вы владелец компании или руководитель отдела?',
            'Может быть, у вас есть ещё какие-то вопросы? Спрашивайте, с радостью отвечу.',
            'Добрый день, как ваши дела? Когда вам удобно, чтобы наш менеджер связался с вами и рассказал, как проходит разбор?',
            'Добрый день! Если разбор бизнеса ещё актуален, подскажите, когда наш менеджер может коротко созвониться с вами и рассказать детали.',
            'Добрый день! Подскажите, пожалуйста, ваша заявка на разбор бизнеса ещё актуальна?',
        ],
    ];

    public static function body(string $direction, int $step, bool $noCall): string
    {
        $original=self::TEXTS[$direction][$step] ?? null;
        if ($original===null) throw new \InvalidArgumentException('invalid_flow');
        if (!$noCall) return $original;
        $textOnly=[
            'investment'=>[2=>'Добрый день! Если у вас остались вопросы по инвестированию, напишите здесь — с удовольствием отвечу.',3=>'Добрый день! Если инвестирование ещё актуально, можем обсудить ваши вопросы здесь в переписке.'],
            'consulting'=>[2=>'Добрый день! Если у вас остались вопросы по разбору бизнеса, напишите здесь — с удовольствием отвечу.'],
        ];
        return $textOnly[$direction][$step] ?? $original;
    }
    public static function validBody(string $direction, int $step, string $body): bool
    {
        return isset(self::TEXTS[$direction][$step]) && ($body===self::body($direction,$step,false)
            || $body===self::body($direction,$step,true) || $body===self::followupAlternative($direction,$step));
    }

    /** Different questions for consulting when the call invitation was already sent. */
    public static function followupAlternative(string $direction, int $step): ?string
    {
        if ($direction!=='consulting') return null;
        return match ($step) {
            2=>'Добрый день! Чтобы подготовиться к разбору, подскажите, какую задачу в продажах хотите решить в первую очередь?',
            3=>'Добрый день! Скажите, вы сейчас измеряете, сколько обращений превращается в сделки? Это поможет понять, с чего начать разбор.',
            default=>null,
        };
    }

    public static function stageEntryHash(int $lead, int $chat, string $at): string
    {
        return hash('sha256', json_encode(['native-chat-stage/1', $lead, $chat, $at], JSON_THROW_ON_ERROR));
    }

    public static function isChatStageCampaign(object $campaign): bool
    {
        $digest = self::stageEntryHash((int) $campaign->lead_id, (int) $campaign->conversation_id, (string) $campaign->greeting_at);
        return empty($campaign->legacy_row_sha256) && $campaign->source_provider_id === 'chat-stage:'.$digest
            && $campaign->source_sha256 === $digest && $campaign->source_event_sha256 === $digest;
    }

    /** Native receipt generations coexist with untouched imported/old identities. */
    public static function generation(object $campaign): ?string
    {
        return empty($campaign->legacy_row_sha256) ? ($campaign->source_event_sha256 ?? null) : null;
    }

    /** Domain separation prevents the prospective rule touching older campaigns. */
    public static function firstMessageGeneration(int $lead, int $chat, string $provider, string $digest, string $at): string
    {
        return hash('sha256',json_encode(['native-first-message/1',$lead,$chat,$provider,$digest,$at],JSON_THROW_ON_ERROR));
    }

    public static function isFirstMessageCampaign(object $campaign): bool
    {
        return empty($campaign->legacy_row_sha256) && is_string($campaign->source_event_sha256 ?? null) &&
            hash_equals($campaign->source_event_sha256,self::firstMessageGeneration((int)$campaign->lead_id,(int)$campaign->conversation_id,
                (string)$campaign->source_provider_id,(string)$campaign->source_sha256,(string)$campaign->greeting_at));
    }

    /** A new early slot may run only in its first minute-scheduler opportunity. */
    public static function firstOpportunityPassed(\DateTimeImmutable $due, \DateTimeImmutable $now): bool
    {
        $due=self::reminderTime($due);
        $schedulerMinute=60;
        return intdiv($now->getTimestamp(),$schedulerMinute) > intdiv($due->getTimestamp()+$schedulerMinute-1,$schedulerMinute);
    }
    public static function jobIdentity(object $campaign, int $step): string
    {
        $generation=self::generation($campaign);
        return 'campaign:'.$campaign->id.($generation ? ':g:'.$generation : '').':'.$step;
    }
    public static function currentJob(object $campaign, object $job): bool
    {
        return ($job->identity??null)===self::jobIdentity($campaign,(int)$campaign->next_step)
            && ($job->event_sha256??null)===self::generation($campaign)
            && (int)$job->conversation_id===(int)$campaign->conversation_id
            && $job->due_at===$campaign->due_at;
    }

    private static function local(\DateTimeImmutable $value): \DateTimeImmutable
    {
        return $value->setTimezone(new \DateTimeZone(self::ZONE));
    }

    public static function keepsEarlyDeadline(object $campaign): bool
    {
        return in_array((int) $campaign->next_step, [0, 1], true);
    }

    /** Outbound reminder window; ordinary replies and internal stage changes are unrestricted. */
    public static function reminderTime(\DateTimeImmutable $at): \DateTimeImmutable
    {
        $local=self::local($at);
        $hour=(int)$local->format('G');
        if ($hour>=22) return $local->modify('+1 day')->setTime(9,0);
        if ($hour<9) return $local->setTime(9,0);
        return $at;
    }

    public static function earlyTime(\DateTimeImmutable $at): \DateTimeImmutable
    {
        $local=self::local($at);
        return (int)$local->format('G')<9 ? $local->setTime(9,0)->setTimezone($at->getTimezone()) : $at;
    }

    public static function firstDue(\DateTimeImmutable $greeting): \DateTimeImmutable
    {
        return self::earlyTime($greeting->modify('+30 minutes'));
    }

    /** After each confirmed step, calculate from actual receipt and previous deadline. */
    public static function nextDue(string $pipeline, int $completedStep, \DateTimeImmutable $confirmed, \DateTimeImmutable $scheduled, \DateTimeImmutable $greeting): ?\DateTimeImmutable
    {
        if (!isset(self::PIPELINES[$pipeline]) || $completedStep < 0 || $completedStep > 4) throw new \InvalidArgumentException('invalid_flow');
        if ($completedStep === 4) return null;
        if ($completedStep === 0) return self::earlyTime($confirmed->modify('+20 minutes'));
        $base = self::local($completedStep === 1 ? $greeting : $scheduled);
        return $base->modify('+1 day')->setTime(self::PIPELINES[$pipeline]['hour'], 0);
    }

    /** Due-date edits change only the deadline, never the current stage. */
    public static function decision(string $pipeline, int $step, int $currentStage, int $savedTouch, int $currentTouch, \DateTimeImmutable $due, \DateTimeImmutable $now, bool $sourceVerified, bool $clear, string $state, bool $noCall=false): array
    {
        $p = self::PIPELINES[$pipeline] ?? null;
        if (!$p || !isset(self::TEXTS[$pipeline][$step])) return ['action'=>'invalid'];
        if ($state !== 'waiting' || !$sourceVerified || !$clear) return ['action'=>'hold'];
        if ($savedTouch !== $currentTouch) return ['action'=>'manual_change'];
        $expected = [$p['chat'], $p['chat'], $p['chat'], $p['lost1'], $p['lost2']][$step];
        if ($currentStage !== $expected) return ['action'=>'stage_changed'];
        if ($now < $due) return ['action'=>'not_due'];
        // Missed day-specific deadlines require reconciliation, never a burst.
        if ($step >= 2 && self::local($now)->format('Y-m-d') !== self::local($due)->format('Y-m-d')) return ['action'=>'expired_review'];
        return ['action'=>'send', 'body'=>self::body($pipeline,$step,$noCall), 'target_stage'=>[null,null,$p['lost1'],$p['lost2'],$p['manual']][$step]];
    }

    /** Only future reminders; a missed appointment never creates no-show itself. */
    public static function appointmentDeadlines(\DateTimeImmutable $appointment, \DateTimeImmutable $now): array
    {
        $out=[];
        foreach (['24h','2h','30m'] as $window) {
            $due=self::appointmentDue($appointment,$window);
            if ($due>$now) $out[$window]=$due;
        }
        return $out;
    }

    public static function appointmentDue(\DateTimeImmutable $appointment, string $window): \DateTimeImmutable
    {
        $offset=match ($window) {
            '24h'=>'PT24H', '2h'=>'PT2H', '30m'=>'PT30M',
            default=>throw new \InvalidArgumentException('invalid_appointment_window'),
        };
        return $appointment->setTimezone(new \DateTimeZone('UTC'))->sub(new \DateInterval($offset))
            ->setTimezone($appointment->getTimezone());
    }

    /** The persisted meeting_2h category holds same-day jobs; identity distinguishes 30m. */
    public static function appointmentWindow(object $job): ?string
    {
        return match ($job->kind) {
            'meeting_24h'=>'24h',
            'meeting_2h'=>$job->identity==="appointment:{$job->activity_id}:{$job->appointment_revision}:30m" ? '30m' : '2h',
            default=>null,
        };
    }

    public static function appointmentText(string $kind, string $type, \DateTimeImmutable $appointment, ?string $location = null): string
    {
        $forms=['call'=>['созвон','созваниваемся','был согласован созвон'], 'meeting'=>['встреча','встречаемся','была согласована встреча']];
        if (!isset($forms[$type]) || !in_array($kind,['24h','2h','30m','no_show'],true)) throw new \InvalidArgumentException('invalid_appointment');
        [$event,$action,$past]=$forms[$type];
        $local=self::local($appointment); $date=$local->format('d.m.Y'); $time=$local->format('H:i');
        $where=trim((string)$location);
        $place=$where!=='' ? " Место: {$where}" : '';
        $closing=$type==='call' ? 'До связи!' : 'До встречи!';
        return match ($kind) {
            '24h'=>"Добрый день! Завтра в {$time} у нас {$event}. Если есть вопросы, которые хотите обсудить, можете прислать их заранее.".$place,
            '2h'=>"Здравствуйте! Сегодня {$action} в {$time}. Если планы изменились, напишите — подберём другое время.".$place,
            '30m'=>"Через полчаса {$action}. {$closing}".$place,
            'no_show'=>"Добрый день! У нас {$date} в {$time} {$past}, но, к сожалению, вы не смогли присоединиться. Подскажите, пожалуйста, на какой день и время вам удобнее перенести?",
        };
    }

    /** Date binds the reminder to a moved occurrence, even if its hour did not change. */
    public static function movedAppointmentText(string $window, string $type, \DateTimeImmutable $start, ?string $location): string
    {
        return self::appointmentText($window,$type,$start,$location)
            .' Дата и время: '.self::local($start)->format('d.m.Y, H:i').'.';
    }

    /** Absolute wording for a deliberately edited reminder, independent of its original slot. */
    public static function editedAppointmentText(string $kind, string $type, \DateTimeImmutable $start, ?string $location): string
    {
        $local=self::local($start);$event=$type==='call'?'созвон':'встреча';
        $prefix=$kind==='meeting_24h'?'Добрый день! Напоминаем: ':'Напоминаем о договорённости: ';
        return $prefix.$local->format('d.m.Y').' в '.$local->format('H:i').' у нас '.$event.'.'.($location?' Место: '.$location.'.':'').' До связи!';
    }

    public static function noShow(bool $explicitEntry, string $appointmentId): bool
    {
        return $explicitEntry && trim($appointmentId) !== '';
    }
}
