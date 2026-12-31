<?php

namespace App\Services;

use App\Models\ChartOfAccount;
use App\Models\Company;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ChartOfAccountService
{
    public function createDefaults(Company $company): void
    {
        DB::transaction(function () use ($company) {
            $ids = [];

            foreach (config('chart_of_accounts') as [$code, $name, $type, $subtype, $balance, $parent, $isControl, $manual]) {
                if ($parent !== null && ! isset($ids[$parent])) {
                    throw new RuntimeException("Parent account {$parent} not found.");
                }

                $ids[$code] = ChartOfAccount::firstOrCreate(
                    ['company_id' => $company->id, 'account_code' => $code],
                    [
                        'parent_id' => $parent === null ? null : $ids[$parent],
                        'name' => $name,
                        'account_type' => $type,
                        'account_subtype' => $subtype,
                        'normal_balance' => $balance,
                        'is_control_account' => $isControl,
                        'allow_manual_entries' => $manual,
                        'status' => true,
                    ]
                )->id;
            }
        });
    }
}