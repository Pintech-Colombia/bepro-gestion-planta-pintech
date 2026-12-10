<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\SystemRole;
use App\Models\User;
use App\Support\DeploymentEnvironment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        // Solo en local y testing: la contraseña de respaldo está en el repositorio, que es público. En staging y producción
        // el primer usuario se crea con `php artisan users:create-admin` y el resto desde la pantalla de usuarios.
        if (DeploymentEnvironment::isProtected()) {
            $this->command?->warn('UserSeeder omitido en entornos de producción o compartidos. Crea el primer usuario con: php artisan users:create-admin');

            return;
        }

        $defaultPassword = config('app.default_user_password', env('SEED_USER_PASSWORD', 'Pintech_2026'));

        // Correos ficticios (`.test`, dominio reservado que no recibe correo): el repositorio es público y un correo real
        // aquí quedaría expuesto a phishing y a que alguien le bloquee el login con intentos fallidos.

        // Usuario de soporte técnico con acceso total. En producción se otorga con `users:grant-super-admin`.
        $superAdmin = User::firstOrCreate(
            ['email' => 'soporte@pintech.test'],
            [
                'name' => 'Soporte Técnico',
                'password' => Hash::make($defaultPassword),
                'email_verified_at' => now(),
                'is_active' => true,
                'last_login_at' => now()->subMinutes(30),
            ]
        );
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $admin = User::firstOrCreate(
            ['email' => 'admin@pintech.test'],
            [
                'name' => 'Admin Sistemas',
                'password' => Hash::make($defaultPassword),
                'email_verified_at' => now(),
                'is_active' => true,
                'last_login_at' => now()->subMinutes(12),
            ]
        );
        $admin->assignRole(SystemRole::Admin->value);

        $production = User::firstOrCreate(
            ['email' => 'produccion@pintech.test'],
            [
                'name' => 'Auxiliar Producción',
                'password' => Hash::make($defaultPassword),
                'email_verified_at' => now(),
                'is_active' => true,
                'last_login_at' => now()->subHours(2),
            ]
        );
        $production->assignRole(SystemRole::Production->value);

        $commercial = User::firstOrCreate(
            ['email' => 'comercial@pintech.test'],
            [
                'name' => 'Gerente Comercial',
                'password' => Hash::make($defaultPassword),
                'email_verified_at' => now(),
                'is_active' => false,
                'last_login_at' => now()->subDays(3),
            ]
        );
        $commercial->assignRole(SystemRole::Commercial->value);

        $operator = User::firstOrCreate(
            ['email' => 'operador@pintech.test'],
            [
                'name' => 'Operador Planta',
                'password' => Hash::make($defaultPassword),
                'email_verified_at' => now(),
                'is_active' => true,
                'last_login_at' => now()->subHours(1),
            ]
        );
        $operator->assignRole(SystemRole::Operator->value);

        $this->command?->info('Created/Updated 5 users.');
    }
}
