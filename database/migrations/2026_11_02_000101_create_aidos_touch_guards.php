<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('aidos_manual_touches', function (Blueprint $t) {
            $t->bigIncrements('id'); $t->unsignedInteger('lead_id')->index(); $t->timestamp('created_at')->useCurrent();
        });
        DB::unprepared("CREATE TRIGGER aidos_touch_lead_update AFTER UPDATE ON leads FOR EACH ROW BEGIN IF COALESCE(@aidos_adapter_mutation,0) <> 1 AND EXISTS (SELECT 1 FROM aidos_sender_links WHERE lead_id=NEW.id) THEN INSERT INTO aidos_manual_touches(lead_id) VALUES (NEW.id); END IF; END");
        foreach (['lead_activities','lead_tags','lead_quotes','lead_products'] as $table) {
            $trigger='aidos_touch_'.$table;
            DB::unprepared("CREATE TRIGGER {$trigger} AFTER INSERT ON {$table} FOR EACH ROW BEGIN IF EXISTS (SELECT 1 FROM aidos_sender_links WHERE lead_id=NEW.lead_id) THEN INSERT INTO aidos_manual_touches(lead_id) VALUES (NEW.lead_id); END IF; END");
        }
        DB::unprepared("CREATE TRIGGER aidos_touch_attribute_values AFTER INSERT ON attribute_values FOR EACH ROW BEGIN IF NEW.entity_type='leads' AND EXISTS (SELECT 1 FROM aidos_sender_links WHERE lead_id=NEW.entity_id) THEN INSERT INTO aidos_manual_touches(lead_id) VALUES (NEW.entity_id); END IF; END");
    }
    public function down(): void { throw new \RuntimeException('Explicit reviewed rollback required'); }
};
