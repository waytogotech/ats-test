<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::firstOrCreate(
            ['mobile_number' => '9999999999'],
            [
                'first_name' => 'Super',
                'last_name' => 'Admin',
                'email' => 'admin@ats.com',
                'mobile_country_code' => '+91',
                'password' => 'password',
                'status' => 'active',
            ]
        );

        $user->assignRole('super-admin');
    }
}