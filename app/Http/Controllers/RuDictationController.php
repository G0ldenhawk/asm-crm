<?php
namespace App\Http\Controllers;

final class RuDictationController
{
    public function dictateRu(\Illuminate\Http\Request $request)
    {
        $fail = static fn ($code) => response('', $code, ['Cache-Control'=>'no-store']);
        if ($request->header('X-Audio-Language') !== 'ru' || $request->header('Content-Type') !== 'audio/wav'
            || $request->getQueryString() || $request->header('Content-Encoding')) return $fail(400);
        $size = (int) $request->header('Content-Length');
        if ($size < 46 || $size > 1472044 || $size % 2) return $fail(413);
        $wav = $request->getContent();
        $header = 'RIFF'.pack('V', $size-8).'WAVEfmt '.pack('VvvVVvv',16,1,1,16000,32000,2,16).'data'.pack('V',$size-44);
        if (strlen($wav) !== $size || substr($wav,0,44) !== $header) return $fail(422);
        try {
            $ch = curl_init('http://localhost/transcribe');
            curl_setopt_array($ch, [
                CURLOPT_UNIX_SOCKET_PATH => \App\Services\Tenant::value('asr_socket'),
                CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_POSTFIELDS => $wav, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Content-Type: audio/wav','X-Audio-Language: ru','Expect:'],
                CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 150,
            ]);
            $body = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($status === 204) return $fail(204);
            if ($status !== 200 || !is_string($body)) return $fail(503);
            $text = json_decode($body,true)['text'] ?? null;
            if (!is_string($text) || !trim($text)) return $fail(503);
            return response()->json(['text'=>trim($text)],200,['Cache-Control'=>'no-store']);
        } catch (\Throwable) {
            return $fail(503);
        }
    }

}
