<?php

namespace App\Http\Controllers\Api\UserManagement;

use App\Http\Controllers\Controller;
use App\Models\{Permission, Role};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RoleController extends Controller
{
    private function roles(Request $request)
    {
        return Role::where('company_id', $request->attributes->get('currentBranch')->company_id);
    }

    public function index(Request $request)
    {
        return response()->json(['success' => true,
            'data' => $this->roles($request)->with('permissions')->get()]);
    }

    public function permissions()
    {
        return response()->json(['success' => true,
            'data' => Permission::orderBy('slug')->get()->groupBy('module')]);
    }

    public function store(Request $request)
    {
        return $this->save($request, new Role());
    }

    public function update(Request $request, string $id)
    {
        $role = $this->roles($request)->findOrFail($id);
        abort_if($role->slug === 'company-admin', 422, 'Company Admin role cannot be edited.');
        $this->ensureOwns($request, $role->permissions()->pluck('permissions.id')->all());

        return $this->save($request, $role);
    }

    private function save(Request $request, Role $role)
    {
        $data = $request->validate([
            'name'             => ['required', 'string', 'max:100'],
            'permission_ids'   => ['present', 'array'],
            'permission_ids.*' => ['distinct', 'exists:permissions,id'],
        ]);
        $this->ensureOwns($request, $data['permission_ids']);

        DB::transaction(function () use ($request, $role, $data) {
            if (! $role->exists) {
                $slug = Str::slug($data['name']);
                abort_if($this->roles($request)->where('slug', $slug)->exists(), 422,
                    'A role with this name already exists.');

                $role->company_id = $request->attributes->get('currentBranch')->company_id;
                $role->slug = $slug;
                $role->status = 'active';
            }

            $role->name = $data['name'];
            $role->save();
            $role->permissions()->sync($data['permission_ids']);
        });

        return response()->json(['success' => true, 'data' => $role->load('permissions')]);
    }

    // sirf wohi permissions de sakte hain jo khud ke paas hain
    private function ensureOwns(Request $request, array $ids): void
    {
        $mine = Permission::whereHas('roles', fn ($q) => $q->whereIn(
            'roles.id', $request->user()->roles()->pluck('roles.id')
        ))->pluck('id');

        abort_if(collect($ids)->diff($mine)->isNotEmpty(), 403,
            'You cannot grant permissions you do not have.');
    }
}
