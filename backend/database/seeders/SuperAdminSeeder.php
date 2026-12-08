<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        DatabaseSeeder::ensureDemoEnvironment();

        DB::transaction(function (): void {
            $email = 'admin@example.test';
            $matches = User::query()->whereRaw('lower(trim(email)) = ?', [$email])->limit(2)->get();
            $existing = $matches->first();

            if ($existing !== null) {
                if ($matches->count() !== 1 || $existing->email !== $email || $existing->role !== UserRole::SuperAdmin
                    || $existing->employee()->withTrashed()->exists()) {
                    throw new LogicException('The demonstration Super Admin identity is already in use.');
                }

                return;
            }

            DatabaseSeeder::createDemoUser('Demo Super Admin', $email, UserRole::SuperAdmin);
        });
    }
}
