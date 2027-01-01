<?php

namespace App\Services;

final class Tenant
{
    public static function value(string $key): string
    {
        $value = config('tenant.'.$key);
        if (!is_string($value) || trim($value) === '') {
            throw new \DomainException('tenant_setting_required:'.$key);
        }
        return $value;
    }

    public static function datasets(): array
    {
        return [
            'investment' => self::value('investment_dataset'),
            'consulting' => self::value('consulting_dataset'),
            'sites24' => self::value('sites24_dataset'),
        ];
    }
}
