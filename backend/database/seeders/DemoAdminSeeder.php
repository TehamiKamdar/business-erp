<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoAdminSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::where('email', 'admin@demo-tradeflow.com')
            ->firstOrFail();

        $mainBranch = $company->branches()
            ->where('is_main_branch', true)
            ->firstOrFail();

        $commonPassword = Hash::make('ChangeMe@12345');

        $demoUsers = [
            [
                'name' => 'Demo Admin',
                'email' => 'admin@demo-tradeflow.com',
                'role' => 'company-super-admin',
            ],
            [
                'name' => 'Demo Finance Manager',
                'email' => 'finance.manager@demo-tradeflow.com',
                'role' => 'finance-manager',
                'employee_code' => 'TF-EMP-001',
                'first_name' => 'Finance',
                'last_name' => 'Manager',
            ],
            [
                'name' => 'Demo Accountant',
                'email' => 'accountant@demo-tradeflow.com',
                'role' => 'accountant',
                'employee_code' => 'TF-EMP-002',
                'first_name' => 'Demo',
                'last_name' => 'Accountant',
            ],
            [
                'name' => 'Demo Journal Approver',
                'email' => 'journal.approver@demo-tradeflow.com',
                'role' => 'journal-approver',
                'employee_code' => 'TF-EMP-003',
                'first_name' => 'Journal',
                'last_name' => 'Approver',
            ],
            [
                'name' => 'Demo Sales Manager',
                'email' => 'sales.manager@demo-tradeflow.com',
                'role' => 'sales-manager',
                'employee_code' => 'TF-EMP-004',
                'first_name' => 'Sales',
                'last_name' => 'Manager',
            ],
            [
                'name' => 'Demo Sales Executive',
                'email' => 'sales.executive@demo-tradeflow.com',
                'role' => 'sales-executive',
                'employee_code' => 'TF-EMP-005',
                'first_name' => 'Sales',
                'last_name' => 'Executive',
            ],
            [
                'name' => 'Demo Purchase Manager',
                'email' => 'purchase.manager@demo-tradeflow.com',
                'role' => 'purchase-manager',
                'employee_code' => 'TF-EMP-006',
                'first_name' => 'Purchase',
                'last_name' => 'Manager',
            ],
            [
                'name' => 'Demo Purchase Officer',
                'email' => 'purchase.officer@demo-tradeflow.com',
                'role' => 'purchase-officer',
                'employee_code' => 'TF-EMP-007',
                'first_name' => 'Purchase',
                'last_name' => 'Officer',
            ],
            [
                'name' => 'Demo Inventory Manager',
                'email' => 'inventory.manager@demo-tradeflow.com',
                'role' => 'inventory-manager',
                'employee_code' => 'TF-EMP-008',
                'first_name' => 'Inventory',
                'last_name' => 'Manager',
            ],
            [
                'name' => 'Demo Storekeeper',
                'email' => 'storekeeper@demo-tradeflow.com',
                'role' => 'storekeeper',
                'employee_code' => 'TF-EMP-009',
                'first_name' => 'Demo',
                'last_name' => 'Storekeeper',
            ],
            [
                'name' => 'Demo HR Manager',
                'email' => 'hr.manager@demo-tradeflow.com',
                'role' => 'hr-manager',
                'employee_code' => 'TF-EMP-010',
                'first_name' => 'HR',
                'last_name' => 'Manager',
            ],
            [
                'name' => 'Demo Auditor',
                'email' => 'auditor@demo-tradeflow.com',
                'role' => 'auditor',
                'employee_code' => 'TF-EMP-011',
                'first_name' => 'Demo',
                'last_name' => 'Auditor',
            ],
            [
                'name' => 'Demo Branch Manager',
                'email' => 'branch.manager@demo-tradeflow.com',
                'role' => 'branch-manager',
                'employee_code' => 'TF-EMP-012',
                'first_name' => 'Branch',
                'last_name' => 'Manager',
            ],
        ];

        foreach ($demoUsers as $definition) {
            $role = Role::where('company_id', $company->id)
                ->where('slug', $definition['role'])
                ->firstOrFail();

            $user = User::updateOrCreate(
                [
                    'email' => $definition['email'],
                ],
                [
                    'name' => $definition['name'],
                    'password' => $commonPassword,
                    'status' => 'active',
                    'email_verified_at' => now(),
                ]
            );

            $user->branches()->sync([$mainBranch->id]);

            $user->roles()->sync([$role->id]);

            if (isset($definition['employee_code'])) {
                Employee::updateOrCreate(
                    [
                        'user_id' => $user->id,
                    ],
                    [
                        'company_id' => $company->id,
                        'employee_code' => $definition['employee_code'],
                        'first_name' => $definition['first_name'],
                        'last_name' => $definition['last_name'],
                        'joining_date' => '2026-01-01',
                        'employment_type' => 'full_time',
                        'employment_status' => 'active',
                    ]
                );
            }
        }
    }
}
