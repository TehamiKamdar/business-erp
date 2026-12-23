<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetActiveBranch
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        // Only branches assigned to this user
        $branches = $user->branches()->get();

        if ($branches->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No branch assigned to this user.',
            ], 403);
        }

        $branchId = $request->header('X-Branch-Id');

        // Automatically select when user has only one branch
        if (!$branchId && $branches->count() === 1) {
            $branch = $branches->first();
        } else {
            if (!$branchId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please select an active branch.',
                ], 422);
            }

            // Verify selected branch belongs to user's assigned branches
            $branch = $branches->firstWhere('id', $branchId);

            if (!$branch) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not assigned to this branch.',
                ], 403);
            }
        }

        // Make active branch available to controllers
        $request->attributes->set('currentBranch', $branch);

        return $next($request);
    }
}