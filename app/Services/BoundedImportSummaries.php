<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use App\Exceptions\ImportSummaryUnavailable;

/** Two server-bounded projections; the elapsed budget is cooperative, not a DB timeout. */
final class BoundedImportSummaries
{
    private static function time(int $start): void {if(hrtime(true)-$start>5000000000)throw new ImportSummaryUnavailable();}
    private static function metadata(int $importId, int $start): array
    {
        $meta=DB::table('import_batches')->where('import_id',$importId)->selectRaw('id, OCTET_LENGTH(summary) AS summary_bytes')->orderBy('id')->limit(257)->get();
        self::time($start);if(count($meta)>256)throw new ImportSummaryUnavailable();
        $result=[];$sum=0;
        foreach($meta as $row){
            self::time($start);$id=(int)$row->id;$size=$row->summary_bytes;
            if($id<1||array_key_exists($id,$result))throw new ImportSummaryUnavailable();
            if($size!==null){if(!is_numeric($size)||(int)$size<0||($sum+=(int)$size)>262144)throw new ImportSummaryUnavailable();$size=(int)$size;}
            $result[$id]=$size;
        }
        return $result;
    }
    public static function load(int $importId): array
    {
        $start=hrtime(true);$initial=self::metadata($importId,$start);
        $expected=[];$case=[];$bindings=[];
        foreach($initial as $id=>$size){
            if($size!==null){$case[]='WHEN id = ? AND OCTET_LENGTH(summary) = ? THEN summary';$bindings[]=$id;$bindings[]=$size;}
            $expected[$id]=['bytes'=>$size,'found'=>false];
        }
        if(!$expected){if(self::metadata($importId,$start)!==$initial)throw new ImportSummaryUnavailable();return [];}
        $projection=$case ? 'CASE '.implode(' ',$case).' ELSE NULL END AS summary' : 'NULL AS summary';
        $payload=DB::table('import_batches')->where('import_id',$importId)->whereIn('id',array_keys($expected))->selectRaw('id, OCTET_LENGTH(summary) AS summary_bytes')->selectRaw($projection,$bindings)->orderBy('id')->limit(256)->get();
        self::time($start);if(count($payload)!==count($expected))throw new ImportSummaryUnavailable();
        $out=[];
        foreach($payload as $row){
            self::time($start);$id=(int)$row->id;if(!isset($expected[$id])||$expected[$id]['found'])throw new ImportSummaryUnavailable();
            $size=$expected[$id]['bytes'];$observed=$row->summary_bytes===null?null:(int)$row->summary_bytes;
            if($observed!==$size||($size===null&&$row->summary!==null)||($size!==null&&(!is_string($row->summary)||strlen($row->summary)!==$size)))throw new ImportSummaryUnavailable();
            $expected[$id]['found']=true;$out[]=(object)['summary'=>$row->summary];
        }
        if(self::metadata($importId,$start)!==$initial)throw new ImportSummaryUnavailable();
        return $out;
    }
}
