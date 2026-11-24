<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Seed the editable preset list of zone pause reasons.
     *
     * Idempotent: an existing row keeps whatever list the admin already saved;
     * only its label, help text and grouping are re-asserted.
     */
    public function up(): void
    {
        $attributes = [
            'group' => 'operations',
            'label' => 'Zone pause reasons',
            'help_text' => 'Preset reasons offered when pausing a service in a zone. "Other" is always available.',
            'type' => 'json',
            'is_public' => false,
            'sort_order' => 50,
            'updated_at' => now(),
        ];

        if (DB::table('app_settings')->where('key', 'zone_closure_reasons')->exists()) {
            DB::table('app_settings')->where('key', 'zone_closure_reasons')->update($attributes);

            return;
        }

        DB::table('app_settings')->insert($attributes + [
            'key' => 'zone_closure_reasons',
            'value' => json_encode([
                ['code' => 'riot', 'label' => 'Riot / law & order'],
                ['code' => 'festival', 'label' => 'Festival'],
                ['code' => 'weather', 'label' => 'Weather / natural calamity'],
                ['code' => 'maintenance', 'label' => 'Maintenance'],
                ['code' => 'other', 'label' => 'Other'],
            ]),
            'created_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('app_settings')->where('key', 'zone_closure_reasons')->delete();
    }
};
