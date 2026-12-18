<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        User::query()->updateOrCreate(
            ['email' => 'admin@jcautopartes.mx'],
            [
                'name' => 'Administrador JC Autopartes',
                'role' => User::ROLE_ADMIN,
                'area' => User::AREA_ADMIN,
                'is_active' => true,
                'available_for_crm' => true,
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
            ]
        );
    }
}
