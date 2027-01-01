<?php
namespace App\Http\Controllers;
use App\Services\AidosWire;
use App\Services\NativeFlowControlEvents;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

/** Same private HMAC wire contract as AidosIntake; no client text in logs. */
final class NativeFlowControlController extends Controller
{
    public function receive(Request $request): JsonResponse
    {
        if (config('aidos_native_flow.enabled',false)!==true && config('aidos_native_flow.staging',false)!==true) return response()->json(['status'=>'disabled'],503);
        $keyId=(string)getenv('AIDOS_ASM_KEY_ID');$keyPath=(string)getenv('AIDOS_ASM_KEY_FILE');
        $ts=(string)$request->header('X-Aidos-Timestamp');$sig=(string)$request->header('X-Aidos-Signature');$provided=(string)$request->header('X-Aidos-Key-Id');
        $stream=$request->getContent(true);$raw=stream_get_contents($stream,65537);
        if ($raw===false || strlen($raw)>65536) return response()->json(['status'=>'invalid'],413);
        if ($keyId==='' || !$keyPath || is_link($keyPath) || !is_file($keyPath) || filesize($keyPath)>4096 || ((fileperms($keyPath)&077)!==0)) return response()->json(['status'=>'unavailable'],503);
        $secret=@file_get_contents($keyPath);
        if (!is_string($secret) || strlen($secret)<16 || strlen($secret)>4096) return response()->json(['status'=>'unavailable'],503);
        if ($request->getQueryString() || !hash_equals($keyId,$provided) || !preg_match('/\A\d{10}\z/',$ts) || abs(time()-(int)$ts)>AidosWire::SKEW || !hash_equals(AidosWire::signature($secret,$ts,'POST','/'.$request->path(),$raw),$sig)) return response()->json(['status'=>'unauthorized'],401);
        try {
            $event=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
            if (!is_array($event) || array_is_list($event)) throw new \DomainException('invalid_event');
            $result=match ($event['action']??null) {
                'owner43116_provider_thread'=> $this->owner43116ProviderThread($event),
                'lookup'=>app(NativeFlowControlEvents::class)->lookup($event),
                'known_inbound_route'=>app(NativeFlowControlEvents::class)->knownInboundRoute($event),
                'owner_draft_context'=>app(NativeFlowControlEvents::class)->ownerDraftContext($event),
                'owner_inbound_authority'=>app(NativeFlowControlEvents::class)->bootstrapOwnerInboundAuthority($event),
                'lookup_appointment_name'=>app(NativeFlowControlEvents::class)->lookupAppointmentName($event),
                'appointment_agreed','owner_reschedule','due_edit','no_show'=>app(\App\Services\NativeFlowOwnerActions::class)->apply($event),
                'lookup_owner_initial_contact','dispatch_owner_initial_contact'=>app(\App\Services\NativeFlowTick::class)->ownerInitialContact($event,$event['action']==='dispatch_owner_initial_contact'),
                'lookup_owner_first_contact'=>app(\App\Services\NativeFlowExternalOutbound::class)->lookupFirstContact($event),
                'outbound_begin'=>app(\App\Services\NativeFlowExternalOutbound::class)->begin($event),
                'outbound_finish'=>app(\App\Services\NativeFlowExternalOutbound::class)->finish($event),
                default=>app(NativeFlowControlEvents::class)->apply($event),
            };
            return response()->json($result)->header('Cache-Control','no-store');
        } catch (\DomainException $e) { return response()->json(['status'=>'conflict'],409); }
        catch (\Throwable $e) { return response()->json(['status'=>'unavailable'],503); }
    }
    /** One authorized provider thread, read-only; never return credentials or raw protocol. */
    private function owner43116ProviderThread(array $event): array
    {
        throw new \DomainException('private_override_disabled');
    }

}
