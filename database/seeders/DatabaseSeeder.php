<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    /**
     * Create (or update) the operator account that can open the admin report.
     * Safe to run on every deploy.
     */
    public function run(): void
    {
        $password = env('ADMIN_PASSWORD');

        if (! $password) {
            throw new RuntimeException('Set ADMIN_PASSWORD before seeding the admin account.');
        }

        $admin = User::query()->firstOrNew(['email' => env('ADMIN_EMAIL', 'admin@example.com')]);

        $admin->forceFill([
            'name' => 'Admin',
            'password' => Hash::make($password),
            'email_verified_at' => now(),
            'is_admin' => true,
        ])->save();
    }
}
