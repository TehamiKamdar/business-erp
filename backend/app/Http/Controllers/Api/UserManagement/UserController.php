<?php

namespace App\Http\Controllers\Api\UserManagement;


use App\Http\Controllers\Controller;
use App\Models\{Branch, Permission, Role, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    private function companyId(Request $request): string
    {
        return $request->attributes->get('currentBranch')->company_id;
    }

    private function companyUsers(Request $request)
    {
        return User::whereHas('branches',
            fn ($q) => $q->where('company_id', $this->companyId($request)));
    }

    public function index(Request $request)
    {
        return response()->json(['success' => true,
            'data' => $this->companyUsers($request)->with('roles', 'branches', 'employee')->paginate(20)]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        $user = DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'], 'email' => $data['email'],
                'password' => $data['password'], 'status' => 'active',
            ]);
            $user->roles()->sync($data['role_ids']);
            $user->branches()->sync($data['branch_ids']);

            return $user;
        });

        return response()->json(['success' => true,
            'data' => $user->load('roles', 'branches', 'employee')], 201);
    }

    public function update(Request $request, string $id)
    {
        $user = $this->companyUsers($request)->findOrFail($id);
        abort_if($user->is($request->user()), 422, 'You cannot change your own access here.');
        $this->ensureCanGrant($request, $user->roles()->pluck('roles.id')->all());

        $data = $this->validated($request, $user);

        DB::transaction(function () use ($user, $data) {
            $user->update([
                'name' => $data['name'], 'email' => $data['email'], 'status' => $data['status'],
            ]);
            $user->roles()->sync($data['role_ids']);
            $user->branches()->sync($data['branch_ids']);

            if ($data['status'] !== 'active') {
                $user->tokens()->delete(); // foran logout
            }
        });

        return response()->json(['success' => true, 'data' => $user->load('roles', 'branches', 'employee')]);
    }

    private function validated(Request $request, ?User $user = null): array
    {
        $companyId = $this->companyId($request);

        $data = $request->validate([
            'name'         => ['required', 'string', 'max:255'],
            'email'        => ['required', 'email', Rule::unique('users')->ignore($user?->id)],
            'password'     => [$user ? 'exclude' : 'required', 'string', 'min:8'],
            'status'       => [$user ? 'required' : 'exclude', Rule::in(['active', 'inactive'])],
            'role_ids'     => ['required', 'array', 'min:1'],
            'role_ids.*'   => [Rule::exists(Role::class, 'id')->where('company_id', $companyId)],
            'branch_ids'   => ['required', 'array', 'min:1'],
            'branch_ids.*' => [Rule::exists(Branch::class, 'id')->where('company_id', $companyId)],
        ]);
        $this->ensureCanGrant($request, $data['role_ids']);

        return $data;
    }

    // koi apne se zyada access kisi ko na de sake
    private function ensureCanGrant(Request $request, array $roleIds): void
    {
        $slugs = fn ($ids) => Permission::whereHas('roles',
            fn ($q) => $q->whereIn('roles.id', $ids))->pluck('slug');

        $mine = $slugs($request->user()->roles()->pluck('roles.id'));

        abort_if($slugs($roleIds)->diff($mine)->isNotEmpty(), 403,
            'You cannot manage a role with more access than yours.');
    }
}
