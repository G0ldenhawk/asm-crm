<?php
namespace App\Services;

/** v1 wire verification only. No client-controlled owner or pipeline identifiers. */
final class AidosWire
{
    public const SCHEMA = 'aidos-asm-intake/1';
    public const WEBSITE_SCHEMA = 'investor-form-asm-intake/1';

    public const CONSULTING_WEBSITE_SCHEMA = 'consulting-form-asm-intake/1';


    public static function isWebsiteSchema(string $schema): bool
    {
        return in_array($schema, [self::WEBSITE_SCHEMA, self::CONSULTING_WEBSITE_SCHEMA], true);
    }
    public const SKEW = 120;

    public static function canonical(mixed $value): string
    {
        if ($value instanceof \stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);
            $parts = [];
            foreach ($properties as $key => $item) {
                $parts[] = self::encode($key).':'.self::canonical($item);
            }
            return '{'.implode(',', $parts).'}';
        }
        if (is_array($value)) {
            return '['.implode(',', array_map(self::canonical(...), $value)).']';
        }
        return self::encode($value);
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    public static function signature(string $secret, string $timestamp, string $method, string $path, string $raw): string
    {
        return 'v1='.hash_hmac('sha256', $timestamp.'.'.$method.'.'.$path.'.'.$raw, $secret);
    }

    private static function fields(mixed $o, array $required, array $optional = []): void
    {
        if (! $o instanceof \stdClass) throw new \InvalidArgumentException('object_required');
        $keys = array_keys(get_object_vars($o));
        if (array_diff($required, $keys) || array_diff($keys, array_merge($required, $optional))) {
            throw new \InvalidArgumentException('schema_fields');
        }
    }

    public static function validate(string $raw, bool $lookup, string $account): \stdClass
    {
        if (strlen($raw) > 65536) throw new \InvalidArgumentException('size');
        $data = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        self::fields($data, $lookup ? ['schema','identity','fingerprint'] : ['schema','identity','fingerprint','payload']);
        if (is_string($data->schema) && self::isWebsiteSchema($data->schema)) return self::validateWebsite($data, $lookup);
        if ($data->schema !== self::SCHEMA || ! is_string($data->fingerprint) || ! preg_match('/\A[a-f0-9]{64}\z/', $data->fingerprint)) throw new \InvalidArgumentException('schema');
        self::fields($data->identity, ['source','channel','account','provider_event_id']);
        $i=$data->identity;
        if ($i->source !== 'aidos_native_inbound' || $i->channel !== 'whatsapp' || $i->account !== $account || ! is_string($i->provider_event_id) || trim($i->provider_event_id) === '' || strlen($i->provider_event_id) > 300) throw new \InvalidArgumentException('identity');
        if ($lookup) return $data;
        self::fields($data->payload, ['received_at','sender','content_sha256','classification','contact']);
        $p=$data->payload;
        if (! is_string($p->received_at) || ! preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)\z/', $p->received_at)) throw new \InvalidArgumentException('received_at');
        try { new \DateTimeImmutable($p->received_at); $errors=\DateTimeImmutable::getLastErrors(); if ($errors && ($errors['warning_count'] || $errors['error_count'])) throw new \InvalidArgumentException('received_at'); } catch (\Throwable) { throw new \InvalidArgumentException('received_at'); }
        if (! is_string($p->sender) || ! preg_match('/\A\+?\d{8,15}\z/', $p->sender) || ! is_string($p->content_sha256) || ! preg_match('/\A[a-f0-9]{64}\z/', $p->content_sha256)) throw new \InvalidArgumentException('sender');
        self::fields($p->contact, ['phone']);
        if (! is_string($p->contact->phone) || ! preg_match('/\A\d{8,15}\z/', $p->contact->phone) || ltrim($p->sender, '+') !== $p->contact->phone) throw new \InvalidArgumentException('phone');
        self::fields($p->classification, ['kind'], ['direction','reason']);
        $c=$p->classification;
        if ($c->kind === 'matched') {
            if (! isset($c->direction) || ! in_array($c->direction, ['sites24','consulting','investment'], true) || isset($c->reason)) throw new \InvalidArgumentException('direction');
        } elseif ($c->kind === 'eligible_unmatched') {
            if (! isset($c->reason) || ! in_array($c->reason, ['no_confident_intent','multiple_intents'], true) || isset($c->direction)) throw new \InvalidArgumentException('reason');
        } else throw new \InvalidArgumentException('classification');
        if (! hash_equals($data->fingerprint, hash('sha256', self::canonical($p)))) throw new \InvalidArgumentException('fingerprint');
        return $data;
    }
    /** Website evidence is explicitly self-submitted, never a native WhatsApp sender. */
    private static function validateWebsite(\stdClass $data, bool $lookup): \stdClass
    {
        if (! is_string($data->fingerprint) || ! preg_match('/\A[a-f0-9]{64}\z/', $data->fingerprint)) throw new \InvalidArgumentException('fingerprint');
        self::fields($data->identity, ['source','channel','account','provider_event_id']);
        $i=$data->identity;
        $consulting=$data->schema===self::CONSULTING_WEBSITE_SCHEMA;
        $source=$consulting ? 'consulting_quiz_form' : 'investor_quiz_form';
        $account=$consulting ? Tenant::value('consulting') : Tenant::value('investment');
        $eventPattern=$consulting ? '/\Acq_[a-zA-Z0-9_-]{20,80}\z/' : '/\Aiq_[a-zA-Z0-9_-]{20,80}\z/';
        if ($i->source !== $source || $i->channel !== 'website' || $i->account !== $account
            || ! is_string($i->provider_event_id) || ! preg_match($eventPattern, $i->provider_event_id)) throw new \InvalidArgumentException('website_identity');
        if ($lookup) return $data;
        self::fields($data->payload, ['received_at','phone','name','answers','attribution','content_sha256','consent','consent_version']);
        $p=$data->payload;
        if (! is_string($p->received_at) || ! preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)\z/', $p->received_at)) throw new \InvalidArgumentException('received_at');
        try { new \DateTimeImmutable($p->received_at); $errors=\DateTimeImmutable::getLastErrors(); if ($errors && ($errors['warning_count'] || $errors['error_count'])) throw new \InvalidArgumentException('received_at'); } catch (\Throwable) { throw new \InvalidArgumentException('received_at'); }
        if (! is_string($p->phone) || ! preg_match('/\A[1-9]\d{9,14}\z/', $p->phone) || count(array_unique(str_split($p->phone))) < 3) throw new \InvalidArgumentException('phone');
        if (! is_string($p->name) || mb_strlen($p->name)>100 || preg_match('/[\x00-\x1f\x7f]/', $p->name)) throw new \InvalidArgumentException('name');
        if ($consulting && trim($p->name)==='') throw new \InvalidArgumentException('name');
        if ($p->consent !== true || $p->consent_version !== ($consulting ? 'consulting-contact-v1' : 'investor-contact-v1')) throw new \InvalidArgumentException('consent');
        if ($consulting) {
            self::fields($p->answers, ['business','city','employees','sales_managers'], ['problem']);
            foreach (['business'=>200,'city'=>100] as $key=>$limit) {
                if (! is_string($p->answers->$key) || trim($p->answers->$key)==='' || mb_strlen($p->answers->$key)>$limit || preg_match('/[\x00-\x1f\x7f]/',$p->answers->$key)) throw new \InvalidArgumentException('answers');
            }
            foreach (['employees'=>[1,100000],'sales_managers'=>[0,10000]] as $key=>$range) {
                if (! is_int($p->answers->$key) || $p->answers->$key<$range[0] || $p->answers->$key>$range[1]) throw new \InvalidArgumentException('answers');
            }
            if (property_exists($p->answers,'problem') && (! is_string($p->answers->problem) || mb_strlen($p->answers->problem)>1000 || preg_match('/[\x00-\x1f\x7f]/',$p->answers->problem))) throw new \InvalidArgumentException('answers');
        } else {
            self::fields($p->answers, ['experience','budget','timeline']);
            foreach (['experience'=>['developer','investor','none'], 'budget'=>['under50','50to299','300plus'], 'timeline'=>['now','quarter','later']] as $key=>$values) {
                if (! in_array($p->answers->$key, $values, true)) throw new \InvalidArgumentException('answers');
            }
        }
        self::fields($p->attribution, [], ['utm_source','utm_medium','utm_campaign','utm_content','utm_term']);
        foreach (get_object_vars($p->attribution) as $value) {
            if (! is_string($value) || mb_strlen($value)>200 || preg_match('/[\x00-\x1f\x7f]/', $value)) throw new \InvalidArgumentException('attribution');
        }
        $content=(object)['phone'=>$p->phone,'name'=>$p->name,'answers'=>$p->answers,'attribution'=>$p->attribution];
        if (! is_string($p->content_sha256) || ! hash_equals(hash('sha256',self::canonical($content)),$p->content_sha256)
            || ! hash_equals(hash('sha256',self::canonical($p)),$data->fingerprint)) throw new \InvalidArgumentException('fingerprint');
        return $data;
    }

}
