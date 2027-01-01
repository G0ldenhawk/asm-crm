<?php
namespace App\Http\Controllers;
use App\Services\AidosIntake;
use App\Services\AidosWire;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AidosIntakeController extends Controller
{
    public function intake(Request $request): JsonResponse { return $this->dispatch($request,false); }
    public function receipt(Request $request): JsonResponse { return $this->dispatch($request,true); }
    private function dispatch(Request $request,bool $lookup): JsonResponse
    {
        $keyId=(string)getenv('AIDOS_ASM_KEY_ID'); $keyPath=(string)getenv('AIDOS_ASM_KEY_FILE');
        $account=(string)getenv('AIDOS_ASM_ACCOUNT'); $owner=(string)getenv('AIDOS_ASM_OWNER_ID');
        $ts=(string)$request->header('X-Aidos-Timestamp'); $sig=(string)$request->header('X-Aidos-Signature');
        $providedKey=(string)$request->header('X-Aidos-Key-Id');
        $length=(int)$request->header('Content-Length',0);
        if ($length>65536) return response()->json(['status'=>'invalid'],413);
        $stream=$request->getContent(true);
        $raw=stream_get_contents($stream,65537);
        if ($raw===false || strlen($raw)>65536) return response()->json(['status'=>'invalid'],413);
        // Fail closed on an unconfigured or non-private key. No secrets in error output/logs.
        if ($keyId==='' || $account==='' || ! ctype_digit($owner) || ! $keyPath || is_link($keyPath) || ! is_file($keyPath) || filesize($keyPath)>4096 || ((fileperms($keyPath)&077)!==0)) return response()->json(['status'=>'unavailable'],503);
        $secret=@file_get_contents($keyPath);
        if (! is_string($secret) || strlen($secret)<16 || strlen($secret)>4096) return response()->json(['status'=>'unavailable'],503);
        if ($request->getQueryString() || ! hash_equals($keyId,$providedKey) || ! preg_match('/\A\d{10}\z/',$ts) || abs(time()-(int)$ts)>AidosWire::SKEW || strlen($raw)>65536) return response()->json(['status'=>'unauthorized'],401);
        $path='/'.$request->path();
        if (! hash_equals(AidosWire::signature($secret,$ts,'POST',$path,$raw),$sig)) return response()->json(['status'=>'unauthorized'],401);
        try { $data=AidosWire::validate($raw,$lookup,$account); }
        catch (\Throwable) { return response()->json(['status'=>'invalid'],422); }
        try { [$status,$response]=app(AidosIntake::class)->process($data,$lookup,(int)$ts,(int)$owner); }
        catch (\DomainException $e) { return response()->json(['status'=>'configuration_or_contact_conflict'],422); }
        catch (\Throwable $e) { return response()->json(['status'=>'unavailable'],503); }
        return response()->json($response,$status)->header('Cache-Control','no-store');
    }
}
