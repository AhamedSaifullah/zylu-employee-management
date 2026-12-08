<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public const DEMO_PASSWORD = 'ZyluLocalDemo2026!';

    public function run(): void
    {
        self::ensureDemoEnvironment();

        DB::transaction(fn () => $this->call([
            SuperAdminSeeder::class,
            EmployeeSeeder::class,
        ]));
    }

    public static function ensureDemoEnvironment(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new LogicException('Demonstration seeding requires the local or testing environment.');
        }
    }

    public static function createDemoUser(string $name, string $email, UserRole $role): User
    {
        self::ensureDemoEnvironment();

        $user = new User(['name' => $name, 'email' => $email]);
        $user->role = $role;
        $user->password = self::DEMO_PASSWORD;

        try {
            $user->save();
        } catch (QueryException) {
            // The failed insert's bound values can include a password hash.
            throw new RuntimeException('Could not create the demonstration account.');
        }

        return $user;
    }
}
