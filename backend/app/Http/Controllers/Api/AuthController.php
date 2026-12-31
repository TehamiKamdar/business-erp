<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private function setupAlerts(?Company $company): array
    {
        if (! $company) {
            return [];   // platform admin
        }

        $today = now()->toDateString();
        $open = fn ($q) => $q->where('status', 'open')
            ->whereDate('start_date', '<=', $today)
            ->whereDate('end_date', '>=', $today);

        $year = $open($company->fiscalYears())->first();

        if (! $year) {
            return [['code' => 'fiscal_year_missing',
                'message' => 'Aaj ki date ke liye koi open fiscal year nahi hai.']];
        }

        if (! $open($year->accountingPeriods())->exists()) {
            return [['code' => 'accounting_period_missing',
                'message' => 'Aaj ki date ke liye koi open accounting period nahi hai.']];
        }

        return [];
    }

    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $validated['email'])
            ->where('status', 'active')
            ->first();

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Invalid email or password.'],
            ]);
        }

        $token = $user->createToken('erp-auth-token')->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'data' => [
                'user' => $user,
                'token' => $token,
            ],
        ]);
    }

    public function me(Request $request)
    {
        $user = $request->user();

        $branch = $request->user()->branches()->first();

        $modules = $branch?->company->modules()
            ->where(fn ($q) => $q->whereNull('company_modules.expires_at')
                ->orWhere('company_modules.expires_at', '>', now()))
            ->pluck('modules.code') ?? collect();

        $canFix = $user->roles()
            ->whereHas('permissions', fn ($q) => $q->whereIn('slug', [
                'fiscal_years.create',
                'accounting_periods.create',
            ]))
            ->exists();

        return response()->json([
        'success' => true,
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'status' => $user->status,
                ],
                'permissions' => $user->roles()
                    ->with('permissions')
                    ->get()
                    ->pluck('permissions')
                    ->flatten()
                    ->unique('id')
                    ->values(),
                'roles' => $user->roles,
                'branches' => $user->branches,
                'modules' => $modules,
                'setup_alerts' => $canFix
                    ? $this->setupAlerts($user->branches()->first()?->company)
                    : [],
            ],
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Logout successful.',
        ]);
    }
}
