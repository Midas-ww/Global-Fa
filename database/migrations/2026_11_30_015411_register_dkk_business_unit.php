<?php

use App\Models\GlobalBusinessUnit;
use App\Models\GlobalEntity;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $unit = GlobalBusinessUnit::updateOrCreate(
            ['code' => 'dkk'],
            [
                'name' => 'Café DKK',
                'description' => 'PT Mekar Jetayu Auto Boga - Operasional Café DKK (Kitchen, Bar & Gelato).',
                'icon' => 'utensils',
                'color' => '#BE185D',
                'data_source' => 'excel',
                'sort_order' => 13,
                'is_active' => true,
            ]
        );

        GlobalEntity::updateOrCreate(
            ['code' => 'DKK'],
            [
                'business_unit_id' => $unit->id,
                'name' => 'Café DKK (PT Mekar Jetayu Auto Boga)',
                'sort_order' => 1,
                'is_active' => true,
            ]
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        GlobalEntity::where('code', 'DKK')->delete();
        GlobalBusinessUnit::where('code', 'dkk')->delete();
    }
};
