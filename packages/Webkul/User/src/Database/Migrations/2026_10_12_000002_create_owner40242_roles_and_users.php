<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;


return new class extends Migration
{
    private function managerPermissions(): array
    {
        return [
            'dashboard', 'leads', 'leads.create', 'leads.create.quick-create', 'leads.view', 'leads.edit',
            'quotes', 'quotes.create', 'quotes.mail', 'quotes.edit', 'quotes.print',
            'mail', 'mail.inbox', 'mail.draft', 'mail.outbox', 'mail.sent', 'mail.trash', 'mail.compose',
            'mail.compose.quick-create', 'mail.view', 'mail.edit', 'mail.delete',
            'activities', 'activities.create', 'activities.edit', 'activities.delete',
            'contacts', 'contacts.persons', 'contacts.persons.create', 'contacts.persons.create.quick-create',
            'contacts.persons.edit', 'contacts.persons.view', 'contacts.organizations', 'contacts.organizations.create',
            'contacts.organizations.create.quick-create', 'contacts.organizations.edit',
            'products', 'products.create', 'products.create.quick-create', 'products.edit', 'products.delete', 'products.view',
            'settings', 'settings.lead', 'settings.lead.sources', 'settings.lead.sources.create', 'settings.lead.sources.edit',
            'settings.lead.sources.delete', 'settings.lead.types', 'settings.lead.types.create', 'settings.lead.types.edit',
            'settings.lead.types.delete', 'settings.inventory', 'settings.inventory.warehouse',
            'settings.inventory.warehouse.create', 'settings.inventory.warehouse.edit',
            'settings.other_settings', 'settings.other_settings.tags', 'settings.other_settings.tags.create',
            'settings.other_settings.tags.edit', 'settings.other_settings.tags.delete', 'help',
        ];
    }

    private function ropPermissions(): array
    {
        return [
            'dashboard', 'leads', 'leads.create', 'leads.create.quick-create', 'leads.view', 'leads.edit', 'leads.delete',
            'quotes', 'quotes.create', 'quotes.mail', 'quotes.edit', 'quotes.print', 'quotes.delete',
            'mail', 'mail.inbox', 'mail.draft', 'mail.outbox', 'mail.sent', 'mail.trash', 'mail.compose',
            'mail.compose.quick-create', 'mail.view', 'mail.edit', 'mail.delete',
            'activities', 'activities.create', 'activities.edit', 'activities.delete',
            'contacts', 'contacts.persons', 'contacts.persons.create', 'contacts.persons.create.quick-create',
            'contacts.persons.edit', 'contacts.persons.view', 'contacts.organizations', 'contacts.organizations.create',
            'contacts.organizations.create.quick-create', 'contacts.organizations.edit',
            'products', 'products.create', 'products.create.quick-create', 'products.edit', 'products.delete', 'products.view',
            'settings', 'settings.user', 'settings.user.groups', 'settings.user.groups.create', 'settings.user.groups.edit',
            'settings.user.groups.delete', 'settings.user.users', 'settings.user.users.create', 'settings.user.users.edit',
            'settings.user.users.delete', 'settings.lead', 'settings.lead.sources', 'settings.lead.sources.create',
            'settings.lead.sources.edit', 'settings.lead.sources.delete', 'settings.lead.types', 'settings.lead.types.create',
            'settings.lead.types.edit', 'settings.lead.types.delete', 'settings.inventory', 'settings.inventory.warehouse',
            'settings.inventory.warehouse.create', 'settings.inventory.warehouse.edit', 'settings.inventory.warehouse.delete',
            'settings.automation', 'settings.automation.attributes', 'settings.automation.attributes.create',
            'settings.automation.attributes.edit', 'settings.automation.attributes.delete', 'settings.automation.email_templates',
            'settings.automation.email_templates.create', 'settings.automation.email_templates.edit',
            'settings.automation.email_templates.delete', 'settings.automation.workflows', 'settings.automation.workflows.create',
            'settings.automation.workflows.edit', 'settings.automation.workflows.delete', 'settings.automation.events',
            'settings.automation.events.create', 'settings.automation.events.edit', 'settings.automation.events.delete',
            'settings.automation.campaigns', 'settings.automation.campaigns.create', 'settings.automation.campaigns.edit',
            'settings.automation.campaigns.delete', 'settings.other_settings', 'settings.other_settings.tags',
            'settings.other_settings.tags.create', 'settings.other_settings.tags.edit', 'settings.other_settings.tags.delete',
            'configuration', 'help',
        ];
    }

    public function up(): void
    {
        DB::transaction(function () {
            $managerPermissions = $this->managerPermissions();
            $managerPermissions[] = 'whatsapp';
            $ropPermissions = $this->ropPermissions();
            $ropPermissions[] = 'whatsapp';
            $adminId = DB::table('roles')->where('name', 'Администратор')->value('id');
            if (! $adminId) {
                $adminId = DB::table('roles')->insertGetId(['id' => 1, 'name' => 'Администратор', 'description' => 'Роль администратора', 'permission_type' => 'all', 'created_at' => now(), 'updated_at' => now()]);
            }

            $managerId = DB::table('roles')->where('name', 'МОП')->value('id');
            if (! $managerId) {
                $managerId = DB::table('roles')->insertGetId([
                    'name' => 'МОП', 'description' => 'Менеджер отдела продаж', 'permission_type' => 'custom',
                    'permissions' => json_encode($managerPermissions), 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                DB::table('roles')->where('id', $managerId)->update(['permission_type' => 'custom', 'permissions' => json_encode($managerPermissions), 'updated_at' => now()]);
            }

            $ropId = DB::table('roles')->where('name', 'РОП')->value('id');
            if (! $ropId) {
                $ropId = DB::table('roles')->insertGetId([
                    'name' => 'РОП', 'description' => 'Руководитель отдела продаж', 'permission_type' => 'custom',
                    'permissions' => json_encode($ropPermissions), 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                DB::table('roles')->where('id', $ropId)->update(['permission_type' => 'custom', 'permissions' => json_encode($ropPermissions), 'updated_at' => now()]);
            }

        });
    }

    public function down(): void
    {
        // Do not remove tenant-managed accounts.
    }
};
