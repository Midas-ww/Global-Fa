<?php

use App\Models\User;
use App\Models\UserBusinessUnit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $siskaEmails = [
            'fransiskalia21@gmail.com',
            'paskaliaspbu89@gmail.com',
        ];

        $users = User::query()
            ->whereIn(DB::raw('LOWER(email)'), $siskaEmails)
            ->get();

        foreach ($users as $user) {
            foreach (['spbu', 'kandang', 'dkk'] as $unitCode) {
                UserBusinessUnit::updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'business_unit_code' => $unitCode,
                    ],
                    [
                        'can_edit' => true,
                    ]
                );
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $siskaEmails = [
            'fransiskalia21@gmail.com',
            'paskaliaspbu89@gmail.com',
        ];

        $userIds = User::query()
            ->whereIn(DB::raw('LOWER(email)'), $siskaEmails)
            ->pluck('id');

        if ($userIds->isNotEmpty()) {
            UserBusinessUnit::query()
                ->whereIn('user_id', $userIds)
                ->where('business_unit_code', 'dkk')
                ->delete();
        }
    }
};
