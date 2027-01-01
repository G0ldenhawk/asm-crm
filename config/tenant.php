<?php

return [
    'actor' => env('ASM_OWNER_ACTOR'),
    'investment' => env('ASM_INVESTMENT_ACCOUNT'),
    'consulting' => env('ASM_CONSULTING_ACCOUNT'),
    'daily_key' => env('ASM_DAILY_PUBLIC_KEY'),
    'webhook' => env('WHATSAPP_WEBHOOK_URL'),
    'investment_dataset' => env('ASM_INVESTMENT_DATASET'),
    'consulting_dataset' => env('ASM_CONSULTING_DATASET'),
    'sites24_dataset' => env('ASM_SITES24_DATASET'),
    'asr_socket' => env('ASM_ASR_SOCKET'),
    'cutover' => env('ASM_CUTOVER_AT'),
    'WHATSAPP_API_KEY' => env('WHATSAPP_API_KEY'),
    'WHATSAPP_API_URL' => env('WHATSAPP_API_URL'),
    'WHATSAPP_HOOK_HMAC_KEY' => env('WHATSAPP_HOOK_HMAC_KEY'),
];
