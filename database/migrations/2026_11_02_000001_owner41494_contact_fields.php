<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $fields = [
            'first_name' => 'Имя',
            'last_name' => 'Фамилия',
            'whatsapp' => 'WhatsApp',
            'telegram' => 'Telegram',
            'instagram' => 'Instagram',
            'social_link' => 'Другая соцсеть',
        ];

        DB::transaction(function () use ($fields) {
            $existing = DB::table('attributes')->where('entity_type', 'persons')
                ->whereIn('code', array_keys($fields))->pluck('code')->all();
            if ($existing) {
                throw new RuntimeException('Contact attributes already exist: '.implode(', ', $existing));
            }
            foreach ($fields as $code => $name) {
                DB::table('attributes')->insert([
                    'code' => $code, 'name' => $name, 'type' => 'text', 'entity_type' => 'persons',
                    'is_required' => 0, 'is_unique' => 0, 'quick_add' => 0, 'is_user_defined' => 1,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        // Forward-only: deleting definitions can cascade-delete contact values.
    }
};
