<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            PermissionSeeder::class,
            CompanySeeder::class,
            RoleSeeder::class,
            DemoAdminSeeder::class,
            WarehouseSeeder::class,
            CustomerSeeder::class,
            ChartOfAccountSeeder::class,
            ModuleSeeder::class,
        ]);
    }
}
