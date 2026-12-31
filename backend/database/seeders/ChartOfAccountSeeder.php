<?php

namespace Database\Seeders;

use App\Models\Company;
use Illuminate\Database\Seeder;

class ChartOfAccountSeeder extends Seeder
{
    public function run(): void
    {
        $service = app(\App\Services\ChartOfAccountService::class);
        Company::query()->each(fn ($company) => $service->createDefaults($company));
    }
}
