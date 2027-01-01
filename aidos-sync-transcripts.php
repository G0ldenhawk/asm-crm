<?php
// Fixed local CLI consumer. There is no new HTTP route, account, or WhatsApp sender.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(__DIR__);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
try {
    $raw = stream_get_contents(STDIN, 3000001);
    $input = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (strlen($raw)>3000000 || ($input['schema'] ?? '') !== 'aidos-existing-whatsapp-transcript/1'
        || !is_array($input['events'] ?? null) || count($input['events'])>100) throw new DomainException('invalid_batch');
    $out = [];
    foreach ($input['events'] as $event) {
        try { $out[] = app(App\Services\AidosWhatsAppTranscript::class)->apply($event); }
        catch (DomainException $e) { $out[] = ['status'=>'deferred','reason'=>$e->getMessage(),'provider_message_id'=>$event['provider_message_id'] ?? null]; }
    }
    echo json_encode(['results'=>$out], JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, json_encode(['status'=>'sync_failed','error'=>get_class($e)])."\n");
    exit(2);
}
