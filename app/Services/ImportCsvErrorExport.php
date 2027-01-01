<?php
namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Webkul\DataTransfer\Helpers\Import as ImportHelper;

/** Bounded CSV synthesis. Prior records and source-identified runtime records are not joined. */
final class ImportCsvErrorExport
{
    public const FILE_LIMIT=2097152, ROW_LIMIT=10000, COL_LIMIT=64, CELL_LIMIT=16384, OUTPUT_LIMIT=8388608, SUMMARY_LIMIT=262144;
    private function guardTime(int $start): void { if (hrtime(true)-$start > 5000000000) throw new \RuntimeException('runtime_report_time_limit'); }
    private function path($disk, string $name): string {
        $path=$disk->path($name); $size=@filesize($path);
        if ($size===false || $size>self::FILE_LIMIT) throw new \RuntimeException('runtime_report_file_limit_or_missing');
        return $path;
    }
    public static function summarize(iterable $rows): array
    {
        $summaries=[];$bytes=0;$invalid=false;$runtime=false;$count=0;$start=hrtime(true);
        foreach($rows as $row){
            if(hrtime(true)-$start>5000000000)throw new \App\Exceptions\ImportSummaryUnavailable();
            if(++$count>256)throw new \App\Exceptions\ImportSummaryUnavailable();
            $raw=$row->summary;if($raw===null)continue;
            if(!is_string($raw)||($bytes+=strlen($raw))>self::SUMMARY_LIMIT)throw new \App\Exceptions\ImportSummaryUnavailable();
            $summary=json_decode($raw,true);
            if(json_last_error()!==JSON_ERROR_NONE||!is_array($summary)){$invalid=true;continue;}
            if(array_key_exists('runtime_errors',$summary)||array_key_exists('runtime_failure',$summary))$runtime=true;
            $summaries[]=$summary;
        }
        if($invalid)throw new \App\Exceptions\ImportSummaryUnavailable();
        return [$runtime,$summaries];
    }
    public static function nonCsvMessages(array $messages, ?string $priorUrl=null): string
    {
        if(count($messages)>256)throw new \RuntimeException('runtime_report_messages_limit');
        $stream=fopen('php://temp/maxmemory:262144','w+');
        try{
            fputcsv($stream,['notice','message'],',','"','');
            fputcsv($stream,['runtime_only','Original spreadsheet rows are not included; use the prior report link if available.'],',','"','');
            if($priorUrl!==null){if(strlen($priorUrl)>16384)throw new \RuntimeException('runtime_report_messages_limit');fputcsv($stream,['prior_report_url',$priorUrl],',','"','');}
            foreach($messages as $message){if(!is_string($message)||strlen($message)>16384)throw new \RuntimeException('runtime_report_messages_limit');if(preg_match('/^\s*[=+\-@]/u',$message))$message="'".$message;fputcsv($stream,['message',$message],',','"','');if(ftell($stream)>262144)throw new \RuntimeException('runtime_report_messages_limit');}
            rewind($stream);$result=stream_get_contents($stream);if($result===false)throw new \RuntimeException('runtime_report_output_failed');return $result;
        }finally{fclose($stream);}
    }
    public function build(object $import, array $summaries, ImportHelper $helper): string
    {
        $start=hrtime(true);$disk=Storage::disk('public');
        if (strtolower(pathinfo($import->file_path,PATHINFO_EXTENSION))!=='csv') throw new \RuntimeException('runtime_report_csv_only');
        $delimiter=$import->field_separator;
        if (!is_string($delimiter)||strlen($delimiter)!==1||in_array($delimiter,["\r","\n",'"'],true)) throw new \RuntimeException('runtime_report_separator_invalid');
        $this->path($disk,$import->file_path);
        $priorPath=$import->error_file_path ? $this->path($disk,$import->error_file_path) : null;
        if (strlen(json_encode($summaries,JSON_THROW_ON_ERROR))>self::SUMMARY_LIMIT) throw new \RuntimeException('runtime_report_summary_limit');
        $runtime=[];
        foreach ($summaries as $summary) {
            if (!is_array($summary)) throw new \RuntimeException('runtime_report_summary_invalid');
            if (!is_array($summary['runtime_errors']??[])) throw new \RuntimeException('runtime_report_summary_invalid');
            foreach ($summary['runtime_errors']??[] as $error) {
                $row=$error['row']??null;$message=$error['message']??null;
                if (!is_int($row)||$row<1||!is_string($message)||$message===''||strlen($message)>self::CELL_LIMIT||isset($runtime[$row])||count($runtime)>=self::ROW_LIMIT) throw new \RuntimeException('runtime_report_row_invalid');
                $runtime[$row]=$message;
            }
        }
        $source=$helper->setImport($import)->getSource();$source->rewind();$columns=array_values($source->getColumnNames());
        if (!$columns||count($columns)>self::COL_LIMIT) throw new \RuntimeException('runtime_report_columns_invalid');
        foreach($columns as $cell) if (!is_string($cell)||strlen($cell)>self::CELL_LIMIT) throw new \RuntimeException('runtime_report_cell_limit');
        $messages=$import->errors??[];if(!is_array($messages))throw new \RuntimeException('runtime_report_messages_invalid');
        $messages=json_encode($messages,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if(strlen($messages)>self::CELL_LIMIT)throw new \RuntimeException('runtime_report_messages_limit');
        $out=fopen('php://temp/maxmemory:1048576','w+'); if(!$out)throw new \RuntimeException('runtime_report_output_failed');
        $prior=null;$written=0;$rows=0;$first=true;
        try {
            $write=function(array $record)use($out,$delimiter,$start,&$written,&$rows){
                $this->guardTime($start);if(++$rows>self::ROW_LIMIT)throw new \RuntimeException('runtime_report_row_limit');
                foreach($record as &$cell){$cell=(string)($cell??'');if(strlen($cell)>self::CELL_LIMIT)throw new \RuntimeException('runtime_report_cell_limit');if(preg_match('/^\s*[=+\-@]/u',$cell))$cell="'".$cell;}unset($cell);
                $line=fopen('php://temp','w+');try{fputcsv($line,$record,$delimiter,'"','');$size=ftell($line);if($size===false||$written+$size>self::OUTPUT_LIMIT)throw new \RuntimeException('runtime_report_output_limit');rewind($line);if(stream_copy_to_stream($line,$out)!==$size)throw new \RuntimeException('runtime_report_write_failed');$written+=$size;}finally{fclose($line);}
            };
            $write(array_merge($columns,['_asm_record_kind','_asm_source_row','error','_asm_summary']));
            $append=function(array $values,string $kind,string $id,string $error)use(&$first,$messages,$write,$columns){
                if(count($values)!==count($columns))throw new \RuntimeException('runtime_report_width_invalid');
                $write(array_merge($values,[$kind,$id,$error,$first?$messages:'']));$first=false;
            };
            if($priorPath!==null){
                $prior=fopen($priorPath,'rb');if(!$prior)throw new \RuntimeException('runtime_report_prior_missing');
                $head=fgetcsv($prior,0,$delimiter,'"','');if($head!==array_merge($columns,['error']))throw new \RuntimeException('runtime_report_prior_header_mismatch');
                while(($record=fgetcsv($prior,0,$delimiter,'"',''))!==false){$this->guardTime($start);if(count($record)!==count($columns)+1)throw new \RuntimeException('runtime_report_prior_width_invalid');$error=array_pop($record);$append($record,'prior_report','',(string)$error);}
                fclose($prior);$prior=null;
            }
            $seen=[];$visited=0;
            while($source->valid()){
                $this->guardTime($start);if(++$visited>self::ROW_LIMIT)throw new \RuntimeException('runtime_report_row_limit');
                try{$data=array_values($source->current());}catch(\InvalidArgumentException $e){$source->next();continue;}
                $number=$source->getCurrentRowNumber();
                if(!is_int($number)||$number<1||isset($seen[$number]))throw new \RuntimeException('runtime_report_source_invalid');
                if(isset($runtime[$number])){$append($data,'runtime_error',(string)$number,$runtime[$number]);$seen[$number]=true;}
                $source->next();
            }
            if(array_diff_key($runtime,$seen))throw new \RuntimeException('runtime_report_runtime_row_unavailable');
            if($first)$append(array_fill(0,count($columns),''),'summary','','');
            rewind($out);$result=stream_get_contents($out,self::OUTPUT_LIMIT+1);if($result===false||strlen($result)>self::OUTPUT_LIMIT)throw new \RuntimeException('runtime_report_output_limit');return $result;
        }finally{if(is_resource($prior))fclose($prior);fclose($out);}
    }
}
