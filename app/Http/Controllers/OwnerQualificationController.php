<?php
namespace App\Http\Controllers;
use App\Services\AidosWire;
use App\Services\OwnerQualification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
final class OwnerQualificationController extends Controller {
 public function handle(Request $request,string $action):JsonResponse {
  $keyId=(string)getenv('AIDOS_ASM_KEY_ID');$keyPath=(string)getenv('AIDOS_ASM_KEY_FILE');
  $ts=(string)$request->header('X-Aidos-Timestamp');$sig=(string)$request->header('X-Aidos-Signature');$provided=(string)$request->header('X-Aidos-Key-Id');
  if((int)$request->header('Content-Length',0)>8192)return response()->json(['status'=>'invalid'],413);
  $raw=stream_get_contents($request->getContent(true),8193);
  if($raw===false||strlen($raw)>8192)return response()->json(['status'=>'invalid'],413);
  if(!$keyId||!$keyPath||is_link($keyPath)||!is_file($keyPath)||(fileperms($keyPath)&077)!==0||filesize($keyPath)>4096)return response()->json(['status'=>'unavailable'],503);
  $secret=@file_get_contents($keyPath);
  if(!is_string($secret)||strlen($secret)<16)return response()->json(['status'=>'unavailable'],503);
  if($request->getQueryString()||!hash_equals($keyId,$provided)||!preg_match('/\A\d{10}\z/',$ts)||abs(time()-(int)$ts)>AidosWire::SKEW||!hash_equals(AidosWire::signature($secret,$ts,'POST','/'.$request->path(),$raw),$sig))return response()->json(['status'=>'unauthorized'],401);
  try{$a=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if(!is_array($a)||array_is_list($a))throw new \InvalidArgumentException('body');[$code,$result]=app(OwnerQualification::class)->dispatch($action,$a);}
  catch(\InvalidArgumentException){return response()->json(['status'=>'invalid_schema'],422);}
  catch(\DomainException $e){return response()->json(['status'=>'blocked','reason'=>$e->getMessage()],422);}
  catch(\Throwable){return response()->json(['status'=>'unavailable'],503);}
  return response()->json($result,$code)->header('Cache-Control','no-store');
 }
}
