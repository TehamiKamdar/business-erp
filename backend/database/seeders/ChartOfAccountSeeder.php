<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\ChartOfAccount;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ChartOfAccountSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = [

            /*
            |--------------------------------------------------------------------------
            | ASSETS
            |--------------------------------------------------------------------------
            */

            ['1000', 'Assets', 'asset', null, 'debit', null, false, false],
            ['1100', 'Current Assets', 'asset', 'current_asset', 'debit', '1000', false, false],

            ['1110', 'Cash and Bank', 'asset', 'current_asset', 'debit', '1100', false, false],
            ['1111', 'Cash and Bank Control', 'asset', 'current_asset', 'debit', '1110', true, false],
            ['1112', 'Cash in Hand', 'asset', 'current_asset', 'debit', '1110', false, true],
            ['1113', 'Bank Accounts', 'asset', 'current_asset', 'debit', '1110', false, true],

            ['1120', 'Accounts Receivable', 'asset', 'current_asset', 'debit', '1100', false, false],
            ['1121', 'Accounts Receivable Control', 'asset', 'current_asset', 'debit', '1120', true, false],

            ['1130', 'Inventory', 'asset', 'current_asset', 'debit', '1100', false, false],
            ['1131', 'Inventory Control', 'asset', 'current_asset', 'debit', '1130', true, false],

            ['1140', 'Input Tax Recoverable', 'asset', 'current_asset', 'debit', '1100', true, false],
            ['1150', 'Supplier Advances', 'asset', 'current_asset', 'debit', '1100', false, true],
            ['1160', 'Prepaid Expenses', 'asset', 'current_asset', 'debit', '1100', false, true],

            ['1200', 'Fixed Assets', 'asset', 'fixed_asset', 'debit', '1000', false, false],
            ['1210', 'Land and Buildings', 'asset', 'fixed_asset', 'debit', '1200', false, true],
            ['1220', 'Furniture and Fixtures', 'asset', 'fixed_asset', 'debit', '1200', false, true],
            ['1230', 'Vehicles', 'asset', 'fixed_asset', 'debit', '1200', false, true],
            ['1240', 'Office Equipment', 'asset', 'fixed_asset', 'debit', '1200', false, true],
            ['1250', 'Accumulated Depreciation', 'asset', 'contra_asset', 'credit', '1200', false, true],

            /*
            |--------------------------------------------------------------------------
            | LIABILITIES
            |--------------------------------------------------------------------------
            */

            ['2000', 'Liabilities', 'liability', null, 'credit', null, false, false],
            ['2100', 'Current Liabilities', 'liability', 'current_liability', 'credit', '2000', false, false],

            ['2110', 'Accounts Payable', 'liability', 'current_liability', 'credit', '2100', false, false],
            ['2111', 'Accounts Payable Control', 'liability', 'current_liability', 'credit', '2110', true, false],

            ['2120', 'Output Tax Payable', 'liability', 'current_liability', 'credit', '2100', true, false],
            ['2130', 'Customer Advances', 'liability', 'current_liability', 'credit', '2100', false, true],
            ['2140', 'Accrued Expenses', 'liability', 'current_liability', 'credit', '2100', false, true],
            ['2150', 'Salaries Payable', 'liability', 'current_liability', 'credit', '2100', false, true],
            ['2160', 'Goods Received Not Invoiced', 'liability', 'current_liability', 'credit', '2100', true, false],
            
            ['2200', 'Long Term Liabilities', 'liability', 'long_term_liability', 'credit', '2000', false, false],
            ['2210', 'Long Term Loans', 'liability', 'long_term_liability', 'credit', '2200', false, true],

            /*
            |--------------------------------------------------------------------------
            | EQUITY
            |--------------------------------------------------------------------------
            */

            ['3000', 'Equity', 'equity', null, 'credit', null, false, false],
            ['3100', 'Owner Capital', 'equity', 'capital', 'credit', '3000', false, true],
            ['3200', 'Retained Earnings', 'equity', 'retained_earnings', 'credit', '3000', false, false],
            ['3300', 'Opening Balance Equity', 'equity', 'opening_balance_equity', 'credit', '3000', false, false],

            /*
            |--------------------------------------------------------------------------
            | INCOME
            |--------------------------------------------------------------------------
            */

            ['4000', 'Income', 'income', null, 'credit', null, false, false],
            ['4100', 'Sales Revenue', 'income', 'revenue', 'credit', '4000', false, true],
            ['4200', 'Sales Returns and Allowances', 'income', 'contra_revenue', 'debit', '4000', false, true],
            ['4300', 'Sales Discounts Allowed', 'income', 'contra_revenue', 'debit', '4000', false, true],
            ['4400', 'Other Income', 'income', 'other_income', 'credit', '4000', false, true],
            ['4500', 'Gain on Foreign Exchange', 'income', 'other_income', 'credit', '4000', false, true],

            /*
            |--------------------------------------------------------------------------
            | EXPENSES
            |--------------------------------------------------------------------------
            */

            ['5000', 'Expenses', 'expense', null, 'debit', null, false, false],

            ['5100', 'Cost of Goods Sold', 'expense', 'cost_of_goods_sold', 'debit', '5000', false, true],
            ['5110', 'Purchase Discounts', 'expense', 'cost_of_goods_sold', 'credit', '5100', false, true],
            ['5120', 'Freight Inward', 'expense', 'cost_of_goods_sold', 'debit', '5100', false, true],

            ['5200', 'Operating Expenses', 'expense', 'operating_expense', 'debit', '5000', false, false],
            ['5210', 'Salaries Expense', 'expense', 'operating_expense', 'debit', '5200', false, true],
            ['5220', 'Rent Expense', 'expense', 'operating_expense', 'debit', '5200', false, true],
            ['5230', 'Utilities Expense', 'expense', 'operating_expense', 'debit', '5200', false, true],
            ['5240', 'Office Expenses', 'expense', 'operating_expense', 'debit', '5200', false, true],
            ['5250', 'Marketing and Advertising', 'expense', 'operating_expense', 'debit', '5200', false, true],
            ['5260', 'Freight Outward', 'expense', 'operating_expense', 'debit', '5200', false, true],
            ['5270', 'Bank Charges', 'expense', 'operating_expense', 'debit', '5200', false, true],
            ['5280', 'Depreciation Expense', 'expense', 'operating_expense', 'debit', '5200', false, true],
            ['5290', 'Purchase Price Variance', 'expense', 'operating_expense', 'debit', '5200', false, false],
            
            ['5300', 'Other Expenses', 'expense', 'other_expense', 'debit', '5000', false, true],
            ['5310', 'Loss on Foreign Exchange', 'expense', 'other_expense', 'debit', '5300', false, true],
        ];

        Company::query()->each(function ($company) use ($accounts) {

            DB::transaction(function () use ($company, $accounts) {

                $accountIds = [];

                foreach ($accounts as $item) {

                    [
                        $code,
                        $name,
                        $type,
                        $subtype,
                        $normalBalance,
                        $parentCode,
                        $isControl,
                        $allowManual
                    ] = $item;

                    $parentId = null;

                    if ($parentCode !== null) {
                        $parentId = $accountIds[$parentCode]
                            ?? ChartOfAccount::where('company_id', $company->id)
                                ->where('account_code', $parentCode)
                                ->value('id');

                        if (!$parentId) {
                            throw new \RuntimeException(
                                "Parent account {$parentCode} not found for company {$company->id}."
                            );
                        }
                    }

                    $account = ChartOfAccount::firstOrCreate(
                        [
                            'company_id' => $company->id,
                            'account_code' => $code,
                        ],
                        [
                            'parent_id' => $parentId,
                            'name' => $name,
                            'account_type' => $type,
                            'account_subtype' => $subtype,
                            'normal_balance' => $normalBalance,
                            'is_control_account' => $isControl,
                            'allow_manual_entries' => $allowManual,
                            'status' => true,
                        ]
                    );

                    $accountIds[$code] = $account->id;
                }
            });
        });
    }
}
