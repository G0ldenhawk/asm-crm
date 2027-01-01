<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

/** Explicit one-time/re-runnable provisioning; never calls PipelineRepository::update. */
final class AidosPipelines
{
    public function provision(): void
    {
        DB::transaction(function () {
            $existing=DB::table('lead_pipelines')->where('id',2)->lockForUpdate()->first();
            if (! $existing || ! in_array($existing->name,['Main','Консалтинг'],true) || (int)$existing->is_default !== 1) throw new \RuntimeException('pipeline2_precondition');
            if (DB::table('lead_pipelines')->where('name','Консалтинг')->where('id','<>',2)->exists()) throw new \RuntimeException('duplicate_consulting');
            $stages=DB::table('lead_pipeline_stages')->where('lead_pipeline_id',2)->orderBy('sort_order')->orderBy('id')->lockForUpdate()->get();
            foreach ([7,8,9,10,11,12,13] as $id) if (! $stages->contains(fn($s)=>(int)$s->id===$id)) throw new \RuntimeException('stage_precondition');
            if ($stages->where('code','new')->count() !== 1) throw new \RuntimeException('new_stage_ambiguous');
            DB::table('lead_pipelines')->where('id',2)->update(['name'=>'Консалтинг']);
            $inactive=$this->ensureInactive(2);
            $this->map('consulting',2,(int)$stages->firstWhere('code','new')->id,$inactive);
            foreach (['sites24'=>'Сайт24','investment'=>'Инвестиции'] as $direction=>$name) {
                $p=DB::table('lead_pipelines')->where('name',$name)->lockForUpdate()->get();
                if ($p->count()>1) throw new \RuntimeException('duplicate_pipeline');
                if ($p->isEmpty()) {
                    $id=DB::table('lead_pipelines')->insertGetId(['name'=>$name,'is_default'=>0,'rotten_days'=>$existing->rotten_days,'created_at'=>now(),'updated_at'=>now()]);
                    foreach ($stages as $s) {
                        if ($s->code === 'inactive' || $s->name === 'Неактив') continue;
                        if ($direction==='sites24' && in_array($s->code,['consulting_meeting_scheduled','consulting_negotiating','aidos_no_show'],true)) continue;
                        $code=$s->code;
                        if ($direction==='investment') $code=match ($s->code) {
                            'consulting_meeting_scheduled'=>'investment_meeting_scheduled',
                            'consulting_negotiating'=>'investment_negotiating',
                            default=>$s->code,
                        };
                        DB::table('lead_pipeline_stages')->insert(['lead_pipeline_id'=>$id,'code'=>$code,'name'=>$s->name,'probability'=>$s->probability,'sort_order'=>$s->sort_order]);
                    }
                } else {
                    $id=(int)$p->first()->id;
                    $owned=DB::table('aidos_pipeline_map')->where('direction',$direction)->where('pipeline_id',$id)->exists();
                    if (! $owned) throw new \RuntimeException('unowned_existing_pipeline');
                    if ($id===2 || (int)$p->first()->is_default !== 0) throw new \RuntimeException('unexpected_existing_pipeline');
                    // Existing non-owned names cannot be silently adopted without exact staged topology.
                    foreach ($stages as $s) {
                        if ($s->code==='inactive' || $s->name==='Неактив') continue;
                        if ($direction==='sites24' && in_array($s->code,['consulting_meeting_scheduled','consulting_negotiating','aidos_no_show'],true)) continue;
                        $expectedCode=$s->code;
                        if ($direction==='investment') $expectedCode=match ($s->code) {
                            'consulting_meeting_scheduled'=>'investment_meeting_scheduled',
                            'consulting_negotiating'=>'investment_negotiating',
                            default=>$s->code,
                        };
                        if (! DB::table('lead_pipeline_stages')->where('lead_pipeline_id',$id)->where('code',$expectedCode)->where('name',$s->name)->exists()) throw new \RuntimeException('pipeline_topology_mismatch');
                    }
                }
                $inactive=$this->ensureInactive($id);
                $new=DB::table('lead_pipeline_stages')->where('lead_pipeline_id',$id)->where('code','new')->get();
                if ($new->count()!==1) throw new \RuntimeException('new_stage_ambiguous');
                $this->map($direction,$id,(int)$new->first()->id,$inactive);
            }
        },3);
    }
    private function ensureInactive(int $pipeline): int
    {
        $rows=DB::table('lead_pipeline_stages')->where('lead_pipeline_id',$pipeline)->where(function($q){$q->where('code','inactive')->orWhere('name','Неактив');})->lockForUpdate()->get();
        if ($rows->count()>1 || ($rows->count()===1 && ($rows[0]->code!=='inactive' || $rows[0]->name!=='Неактив'))) throw new \RuntimeException('inactive_stage_conflict');
        if ($rows->count()===1) return (int)$rows[0]->id;
        return (int)DB::table('lead_pipeline_stages')->insertGetId(['lead_pipeline_id'=>$pipeline,'code'=>'inactive','name'=>'Неактив','probability'=>0,'sort_order'=>((int)DB::table('lead_pipeline_stages')->where('lead_pipeline_id',$pipeline)->max('sort_order'))+1]);
    }
    private function map(string $direction,int $pipeline,int $new,int $inactive): void
    {
        $existing=DB::table('aidos_pipeline_map')->where('direction',$direction)->lockForUpdate()->first();
        if ($existing && ((int)$existing->pipeline_id!==$pipeline || (int)$existing->new_stage_id!==$new || (int)$existing->inactive_stage_id!==$inactive)) throw new \RuntimeException('mapping_conflict');
        if (! $existing) DB::table('aidos_pipeline_map')->insert(['direction'=>$direction,'pipeline_id'=>$pipeline,'new_stage_id'=>$new,'inactive_stage_id'=>$inactive]);
    }
}
