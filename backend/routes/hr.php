
<?php

use App\Http\Controllers\Api\HR\DepartmentController;
use App\Http\Controllers\Api\HR\DesignationController;
use App\Http\Controllers\Api\HR\EmployeeAttendanceController;
use App\Http\Controllers\Api\HR\EmployeeBranchHistoryController;
use App\Http\Controllers\Api\HR\EmployeeController;
use App\Http\Controllers\Api\HR\EmployeeDocumentController;
use App\Http\Controllers\Api\HR\EmployeeEmergencyContactController;
use App\Http\Controllers\Api\HR\EmployeeEmploymentHistoryController;
use App\Http\Controllers\Api\HR\EmployeeStatusHistoryController;
use Illuminate\Support\Facades\Route;

// Departments
Route::prefix('departments')->group(function () {
    Route::get('/', [DepartmentController::class, 'index'])
        ->middleware('permission:departments.view');

    Route::post('/', [DepartmentController::class, 'store'])
        ->middleware('permission:departments.create');

    Route::get('/{id}', [DepartmentController::class, 'show'])
        ->middleware('permission:departments.view');

    Route::put('/{id}', [DepartmentController::class, 'update'])
        ->middleware('permission:departments.edit');

    Route::patch('/{id}', [DepartmentController::class, 'update'])
        ->middleware('permission:departments.edit');

    Route::patch('/{id}/activate', [DepartmentController::class, 'activate'])
        ->middleware('permission:departments.activate');

    Route::patch('/{id}/deactivate', [DepartmentController::class, 'deactivate'])
        ->middleware('permission:departments.deactivate');
});

// Designations
Route::prefix('designations')->group(function () {
    Route::get('/', [DesignationController::class, 'index'])
        ->middleware('permission:designations.view');

    Route::post('/', [DesignationController::class, 'store'])
        ->middleware('permission:designations.create');

    Route::get('/{id}', [DesignationController::class, 'show'])
        ->middleware('permission:designations.view');

    Route::put('/{id}', [DesignationController::class, 'update'])
        ->middleware('permission:designations.edit');

    Route::patch('/{id}', [DesignationController::class, 'update'])
        ->middleware('permission:designations.edit');

    Route::patch('/{id}/activate', [DesignationController::class, 'activate'])
        ->middleware('permission:designations.activate');

    Route::patch('/{id}/deactivate', [DesignationController::class, 'deactivate'])
        ->middleware('permission:designations.deactivate');
});

// Employees
Route::prefix('employees')->group(function () {
    Route::get('/', [EmployeeController::class, 'index'])
        ->middleware('permission:employees.view');

    Route::post('/', [EmployeeController::class, 'store'])
        ->middleware('permission:employees.create');

    Route::get('/{id}', [EmployeeController::class, 'show'])
        ->middleware('permission:employees.view');

    Route::put('/{id}', [EmployeeController::class, 'update'])
        ->middleware('permission:employees.edit');

    Route::patch('/{id}', [EmployeeController::class, 'update'])
        ->middleware('permission:employees.edit');

    Route::patch('/{id}/activate', [EmployeeController::class, 'activate'])
        ->middleware('permission:employees.activate');

    Route::patch('/{id}/deactivate', [EmployeeController::class, 'deactivate'])
        ->middleware('permission:employees.deactivate');

    // Employee Documents
    Route::prefix('/{employeeId}/documents')->group(function () {

        // List documents
        Route::get('/', [EmployeeDocumentController::class, 'index'])
            ->middleware('permission:employees.view');

        // Upload document
        Route::post('/', [EmployeeDocumentController::class, 'store'])
            ->middleware('permission:employees.create');

        // View document details
        Route::get('/{documentId}', [EmployeeDocumentController::class, 'show'])
            ->middleware('permission:employees.view');

        // Update document details
        Route::put('/{documentId}', [EmployeeDocumentController::class, 'update'])
            ->middleware('permission:employees.edit');

        Route::patch('/{documentId}', [EmployeeDocumentController::class, 'update'])
            ->middleware('permission:employees.edit');

        // Download document file
        Route::get('/{documentId}/download', [EmployeeDocumentController::class, 'download'])
            ->middleware('permission:employees.view');

        // Delete document
        Route::delete('/{documentId}', [EmployeeDocumentController::class, 'destroy'])
            ->middleware('permission:employees.edit');

        Route::patch('/{documentId}/restore', [EmployeeDocumentController::class, 'restore'])
            ->middleware('permission:employees.edit');
    });

    // Employee Emergency Contacts
    Route::prefix('/{employeeId}/emergency-contacts')->group(function () {
        
        Route::get('/', [EmployeeEmergencyContactController::class, 'index'])
            ->middleware('permission:employees.view');

        Route::post('/', [EmployeeEmergencyContactController::class, 'store'])
            ->middleware('permission:employees.create');

        Route::get('/{contactId}', [EmployeeEmergencyContactController::class, 'show'])
            ->middleware('permission:employees.view');

        Route::put('/{contactId}', [EmployeeEmergencyContactController::class, 'update'])
            ->middleware('permission:employees.edit');

        Route::patch('/{contactId}', [EmployeeEmergencyContactController::class, 'update'])
            ->middleware('permission:employees.edit');

        Route::delete('/{contactId}', [EmployeeEmergencyContactController::class, 'destroy'])
            ->middleware('permission:employees.edit');
    });
    
    // Employee Employment History
    Route::prefix('/{employeeId}/employment-history')->group(function () {
        
        Route::get('/', [EmployeeEmploymentHistoryController::class, 'index'])
            ->middleware('permission:employees.view');
        
        Route::get('/{historyId}', [EmployeeEmploymentHistoryController::class, 'show'])
            ->middleware('permission:employees.view');
    });
        
    // Employee Status History
    Route::prefix('/{employeeId}/status-history')->group(function () {

        Route::get('/', [EmployeeStatusHistoryController::class, 'index'])
            ->middleware('permission:employees.view');

        Route::get('/{historyId}', [EmployeeStatusHistoryController::class, 'show'])
            ->middleware('permission:employees.view');
    });
        
    // Employee Branch History
    Route::prefix('/{employeeId}/branch-history')->group(function () {

        Route::get('/', [EmployeeBranchHistoryController::class, 'index'])
            ->middleware('permission:employees.view');

        Route::get('/{historyId}', [EmployeeBranchHistoryController::class, 'show'])
            ->middleware('permission:employees.view');
    });
});

Route::middleware('active.branch')->prefix('attendance')->group(function () {

    Route::get('/', [EmployeeAttendanceController::class, 'index'])
        ->middleware('permission:attendance.view');

    Route::post('/', [EmployeeAttendanceController::class, 'store'])
        ->middleware('permission:attendance.create');

    Route::get('/{id}', [EmployeeAttendanceController::class, 'show'])
        ->middleware('permission:attendance.view');

    Route::patch('/{id}', [EmployeeAttendanceController::class, 'update'])
        ->middleware('permission:attendance.edit');

    Route::post('/bulk', [EmployeeAttendanceController::class, 'bulkStore'])
        ->middleware('permission:attendance.create');
});