<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
 public function up(): void {
  DB::transaction(function () {
   $rows=DB::table('lead_pipeline_stages')->where('lead_pipeline_id',4)->lockForUpdate()->get();
   foreach ([25=>'negotiation',26=>'-2',27=>'-',28=>'won',29=>'lost',30=>'inactive'] as $id=>$code) {
    $row=$rows->firstWhere('id',$id);
    if (!$row || $row->code!==$code) throw new RuntimeException('investment_stage_preimage_changed');
   }
   if ($rows->contains(fn($r)=>in_array($r->code,['investment_meeting_scheduled','investment_negotiating'],true) || in_array($r->name,['Встреча назначена','Ведём переговоры'],true))) throw new RuntimeException('new_investment_stage_already_exists');
   DB::table('lead_pipeline_stages')->where('lead_pipeline_id',4)->where('sort_order','>=',3)->increment('sort_order',2);
   DB::table('lead_pipeline_stages')->insert([
    ['code'=>'investment_meeting_scheduled','name'=>'Встреча назначена','probability'=>50,'sort_order'=>3,'lead_pipeline_id'=>4],
    ['code'=>'investment_negotiating','name'=>'Ведём переговоры','probability'=>60,'sort_order'=>4,'lead_pipeline_id'=>4],
   ]);
  });
 }
 public function down(): void { throw new RuntimeException('Explicit owner approval required for rollback'); }
};
