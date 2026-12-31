<?php

namespace App\Http\Controllers\Api\Platform\Company;

use App\Http\Controllers\Controller;
use App\Models\{Company, Module, Permission, User};
use App\Services\ChartOfAccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CompanyController extends Controller
{
    public function index()
    {
        return response()->json(['success' => true,
            'data' => Company::with('modules')->latest()->paginate(20)]);
    }

    public function show(Company $company)
    {
        return response()->json(['success' => true,
            'data' => $company->load('modules', 'branches')]);
    }

    public function store(Request $request, ChartOfAccountService $accounts)
    {
        $data = $request->validate([
            'name'           => ['required', 'string', 'max:255'],
            'email'          => ['nullable', 'email', 'unique:companies,email'],
            'phone'          => ['nullable', 'string', 'max:50'],
            'currency'       => ['nullable', 'string', 'size:3'],
            'admin_name'     => ['required', 'string', 'max:255'],
            'admin_email'    => ['required', 'email', 'unique:users,email'],
            'admin_password' => ['required', 'string', 'min:8'],
            'branch_name'    => ['nullable', 'string', 'max:255'],
            'branch_code'    => ['nullable', 'string', 'max:20'],
            'modules'        => ['required', 'array'],
            'modules.*'      => ['distinct', 'exists:modules,code'],
        ]);
        $this->checkDependencies($data['modules']);

        $company = DB::transaction(function () use ($data, $accounts) {
            $company = Company::create([
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'currency' => $data['currency'] ?? 'PKR',
                'status' => 'active',
            ]);

            $accounts->createDefaults($company);

            $branch = $company->branches()->create([
                'name' => $data['branch_name'] ?? 'Main Branch',
                'code' => $data['branch_code'] ?? 'MAIN',
                'is_main_branch' => true,
                'status' => 'active',
            ]);

            $role = $company->roles()->create([
                'name' => 'Company Admin', 'slug' => 'company-admin', 'status' => 'active',
            ]);
            $role->permissions()->sync(Permission::pluck('id'));

            $admin = User::create([
                'name' => $data['admin_name'],
                'email' => $data['admin_email'],
                'password' => $data['admin_password'], // model cast hash karta hai
                'status' => 'active',
            ]);
            $admin->roles()->attach($role->id);
            $admin->branches()->attach($branch->id);

            $company->modules()->sync($data['modules']);

            return $company;
        });

        return response()->json(['success' => true,
            'data' => $company->load('modules', 'branches')], 201);
    }

    public function updateModules(Request $request, Company $company)
    {
        $data = $request->validate([
            'modules'   => ['present', 'array'],
            'modules.*' => ['distinct', 'exists:modules,code'],
        ]);
        $this->checkDependencies($data['modules']);
        $company->modules()->sync($data['modules']);

        return response()->json(['success' => true, 'data' => $company->load('modules')]);
    }

    private function checkDependencies(array $codes): void
    {
        $missing = Module::whereIn('code', $codes)->get()
            ->first(fn ($m) => $m->depends_on && ! in_array($m->depends_on, $codes));

        abort_if($missing !== null, 422,
            $missing ? "{$missing->code} requires {$missing->depends_on}." : '');
    }
}