<?php

use App\Models\User;
use App\Models\UserBusinessUnit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Batasi akses user Titie (titizie@gmail.com) hanya ke unit bisnis Xtrans.
     */
    public function up(): void
    {
        $user = User::query()
            ->where(DB::raw('LOWER(email)'), 'titizie@gmail.com')
            ->first();

        if (! $user) {
            return;
        }

        UserBusinessUnit::query()
            ->where('user_id', $user->id)
            ->where('business_unit_code', '!=', 'xtrans')
            ->delete();

        UserBusinessUnit::updateOrCreate(
            [
                'user_id' => $user->id,
                'business_unit_code' => 'xtrans',
            ],
            [
                'can_edit' => true,
            ]
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $userId = User::query()
            ->where(DB::raw('LOWER(email)'), 'titizie@gmail.com')
            ->value('id');

        if ($userId) {
            UserBusinessUnit::query()
                ->where('user_id', $userId)
                ->where('business_unit_code', 'xtrans')
                ->delete();
        }
    }
};
