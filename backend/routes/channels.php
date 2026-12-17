<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});
Broadcast::channel('company.{companyId}', function ($user, $companyId) {
    return $user->branches()
        ->where('branches.company_id', $companyId)
        ->exists();
});

Broadcast::channel('branch.{branchId}', function ($user, $branchId) {
    return $user->branches()
        ->where('branches.id', $branchId)
        ->exists();
});