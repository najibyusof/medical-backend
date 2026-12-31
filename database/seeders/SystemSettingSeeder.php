<?php

namespace Database\Seeders;

use App\Models\SystemSetting;
use Illuminate\Database\Seeder;

class SystemSettingSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            ['key' => 'brand.name', 'value' => 'MyFamily Health', 'group' => 'public', 'description' => 'Application name shown in clients'],
            ['key' => 'brand.primary_language', 'value' => 'en', 'group' => 'public', 'description' => 'Default interface language (en or ms)'],
            ['key' => 'documents.retention_days', 'value' => 2555, 'group' => 'compliance', 'description' => 'Retention period for medical documents (days) before review'],
            ['key' => 'sync.cache_ttl_hours', 'value' => 72, 'group' => 'sync', 'description' => 'Mobile cache validity window (hours)'],
            ['key' => 'sync.reauth_hours', 'value' => 168, 'group' => 'sync', 'description' => 'Maximum offline period before re-authentication (hours)'],
        ];

        foreach ($settings as $setting) {
            SystemSetting::updateOrCreate(['key' => $setting['key']], $setting);
        }
    }
}
