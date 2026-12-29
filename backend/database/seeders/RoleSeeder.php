<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $roleDefinitions = [

            [
                'name' => 'Company Super Admin',
                'slug' => 'company-super-admin',
                'description' => 'Full access to all company modules and permissions.',
                'all_permissions' => true,
            ],

            [
                'name' => 'Accountant',
                'slug' => 'accountant',
                'description' => 'Handles routine accounting and financial operations.',
                'module_actions' => [
                    'Accounting' => ['view', 'create', 'edit', 'submit', 'export', 'print'],
                    'Financial Management' => ['view', 'create', 'edit', 'submit', 'export', 'print'],
                    'Warehouse Management' => ['view'],
                ],
                'report_prefixes' => [
                    'financial_reports',
                    'profit_loss_report',
                    'balance_sheet_report',
                ],
            ],

            [
                'name' => 'Finance Manager',
                'slug' => 'finance-manager',
                'description' => 'Supervises accounting, financial operations and financial reporting.',
                'module_actions' => [
                    'Accounting' => [
                        'view', 'create', 'edit', 'submit',
                        'approve', 'reject', 'post', 'reverse',
                        'cancel', 'export', 'print',
                        'close', 'reopen', 'lock', 'activate', 'archive',
                    ],
                    'Financial Management' => [
                        'view', 'create', 'edit', 'submit',
                        'approve', 'reject', 'cancel', 'export', 'print', 'opening_balance',
                    ],
                ],
                'report_prefixes' => [
                    'financial_reports',
                    'profit_loss_report',
                    'balance_sheet_report',
                ],
            ],

            [
                'name' => 'Journal Approver',
                'slug' => 'journal-approver',
                'description' => 'Reviews, approves, posts and reverses manual journal entries.',
                'module_actions' => [
                    'Accounting' => ['view', 'approve', 'reject', 'post', 'reverse', 'cancel', 'export', 'print'],
                ],
            ],

            [
                'name' => 'Sales Manager',
                'slug' => 'sales-manager',
                'description' => 'Manages customers, sales operations and sales approvals.',
                'module_actions' => [
                    'Sales' => [
                        'view', 'create', 'edit', 'submit',
                        'approve', 'reject', 'cancel',
                        'export', 'print', 'apply_discount',
                    ],
                    'Warehouse Management' => ['view'],
                ],
                'report_prefixes' => [
                    'sales_reports',
                    'customer_reports',
                ],
            ],

            [
                'name' => 'Sales Executive',
                'slug' => 'sales-executive',
                'description' => 'Handles daily customer and sales operations.',
                'module_actions' => [
                    'Sales' => [
                        'view', 'create', 'edit', 'submit', 
                        'cancel', 'export', 'print', 'apply_discount',
                    ],
                ],
            ],

            [
                'name' => 'Purchase Manager',
                'slug' => 'purchase-manager',
                'description' => 'Manages suppliers, purchasing operations and purchase approvals.',
                'module_actions' => [
                    'Purchasing' => [
                        'view', 'create', 'edit', 'submit',
                        'post', 'approve', 'reject', 'cancel',
                        'receive', 'export', 'print',
                    ],
                    'Warehouse Management' => ['view'],
                ],
                'report_prefixes' => [
                    'purchasing_reports',
                    'supplier_reports',
                ],
            ],

            [
                'name' => 'Purchase Officer',
                'slug' => 'purchase-officer',
                'description' => 'Handles daily supplier and purchasing operations.',
                'module_actions' => [
                    'Purchasing' => [
                        'view', 'create', 'edit', 'submit',
                        'receive', 'export', 'print',
                    ],
                ],
            ],

            [
                'name' => 'Inventory Manager',
                'slug' => 'inventory-manager',
                'description' => 'Manages inventory, product catalog and stock approvals.',
                'module_actions' => [
                    'Inventory Management' => [
                        'view', 'create', 'edit', 'submit',
                        'approve', 'reject', 'receive',
                        'cancel', 'export', 'print', 'manage',
                    ],
                    'Product Catalog' => [
                        'view', 'create', 'edit', 'deactivate',
                        'activate', 'archive', 'restore',
                        'export', 'print',
                    ],
                    "Warehouse Management" => [
                        'view', 'create', 'edit', 'deactivate',
                    ],
                ],
                'report_prefixes' => [
                    'inventory_reports',
                ],
            ],

            [
                'name' => 'Storekeeper',
                'slug' => 'storekeeper',
                'description' => 'Handles day-to-day warehouse and stock operations.',
                'module_actions' => [
                    'Inventory Management' => [
                        'view', 'create', 'edit', 'submit',
                        'receive', 'cancel', 'manage',
                    ],
                    'Product Catalog' => ['view'],
                    'Warehouse Management' => ['view'],
                ],
            ],

            [
                'name' => 'HR Manager',
                'slug' => 'hr-manager',
                'description' => 'Manages employees, departments, designations and HR records.',
                'module_actions' => [
                    'Employee Management' => [
                        'view', 'create', 'edit', 'deactivate',
                        'activate', 'export', 'print',
                        'upload', 'delete', 'manage',
                    ],
                ],
                'report_prefixes' => [
                    'employee_reports',
                ],
            ],

            [
                'name' => 'Auditor',
                'slug' => 'auditor',
                'description' => 'Read-only access to company records, financial reports and audit logs.',
                'all_readonly' => true,
            ],

            [
                'name' => 'Branch Manager',
                'slug' => 'branch-manager',
                'description' => 'Supervises operational activities within assigned branches.',
                'module_actions' => [
                    'Dashboard' => ['view'],
                    'Branch Management' => ['view'],
                    'Warehouse Management' => ['view'],
                    'User Management' => ['view'],
                    'Employee Management' => ['view', 'export', 'print'],
                    'Product Catalog' => ['view'],
                    'Inventory Management' => [
                        'view', 'create', 'edit', 'submit',
                        'approve', 'reject', 'receive',
                        'cancel', 'export', 'print',
                    ],
                    'Sales' => [
                        'view', 'create', 'edit', 'submit',
                        'approve', 'reject', 'cancel', 'export', 'print',
                    ],
                    'Purchasing' => [
                        'view', 'create', 'edit', 'submit',
                        'approve', 'reject', 'receive',
                        'cancel', 'export', 'print',
                    ],
                    'Financial Management' => ['view', 'create', 'submit', 'export', 'print'],
                ],
                'report_prefixes' => [
                    'branch_reports',
                    'sales_reports',
                    'inventory_reports',
                    'purchasing_reports',
                ],
            ],
        ];

        $permissions = Permission::query()
            ->get(['id', 'slug', 'module']);

        Company::query()->chunkById(100, function ($companies) use (
            $roleDefinitions,
            $permissions
        ) {
            foreach ($companies as $company) {
                DB::transaction(function () use (
                    $company,
                    $roleDefinitions,
                    $permissions
                ) {
                    foreach ($roleDefinitions as $definition) {
                        $role = Role::updateOrCreate(
                            [
                                'company_id' => $company->id,
                                'slug' => $definition['slug'],
                            ],
                            [
                                'name' => $definition['name'],
                                'description' => $definition['description'],
                                'status' => 'active',
                            ]
                        );

                        $permissionIds = $this->resolvePermissionIds(
                            $definition,
                            $permissions
                        );

                        $role->permissions()->sync($permissionIds);
                    }
                });
            }
        }, 'id');
    }

    private function resolvePermissionIds(
        array $definition,
        $permissions
    ) {
        if ($definition['all_permissions'] ?? false) {
            return $permissions->pluck('id');
        }

        $allowedActions = $definition['module_actions'] ?? [];
        $reportPrefixes = $definition['report_prefixes'] ?? [];

        return $permissions
            ->filter(function ($permission) use (
                $definition,
                $allowedActions,
                $reportPrefixes
            ) {
                $action = Str::afterLast($permission->slug, '.');

                if ($definition['all_readonly'] ?? false) {
                    return in_array($action, [
                        'view',
                        'view_all',
                        'export',
                        'print',
                    ], true);
                }

                if (
                    isset($allowedActions[$permission->module]) &&
                    in_array($action, $allowedActions[$permission->module], true)
                ) {
                    return true;
                }

                foreach ($reportPrefixes as $prefix) {
                    if (
                        Str::startsWith($permission->slug, $prefix . '.') &&
                        in_array($action, ['view', 'export', 'print'], true)
                    ) {
                        return true;
                    }
                }

                return false;
            })
            ->pluck('id');
    }
}
