<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ModuleSeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('modules') as $code => $module) {
            DB::table('modules')->updateOrInsert(['code' => $code], $module);
        }
    }
}