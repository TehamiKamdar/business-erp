<?php

use App\Http\Controllers\Api\Accounting\AccountingPeriodController;
use App\Http\Controllers\Api\Accounting\BalanceSheetController;
use App\Http\Controllers\Api\Accounting\CashBankAccountController;
use App\Http\Controllers\Api\Accounting\ChartOfAccountController;
use App\Http\Controllers\Api\Accounting\FiscalYearController;
use App\Http\Controllers\Api\Accounting\GeneralLedgerController;
use App\Http\Controllers\Api\Accounting\JournalEntryController;
use App\Http\Controllers\Api\Accounting\ProfitLossController;
use App\Http\Controllers\Api\Accounting\TrialBalanceController;
use Illuminate\Support\Facades\Route;

Route::prefix('chart-of-accounts')->group(function () {

    Route::get('/', [ChartOfAccountController::class, 'index'])
        ->middleware('permission:chart_of_accounts.view');

    Route::post('/', [ChartOfAccountController::class, 'store'])
        ->middleware('permission:chart_of_accounts.create');

    Route::get('/{accountId}', [ChartOfAccountController::class, 'show'])
        ->middleware('permission:chart_of_accounts.view');

    Route::put('/{accountId}', [ChartOfAccountController::class, 'update'])
        ->middleware('permission:chart_of_accounts.edit');

    Route::post('/{accountId}/deactivate', [ChartOfAccountController::class, 'deactivate'])
        ->middleware('permission:chart_of_accounts.deactivate');

});

Route::prefix('journal-entries')->group(function () {

    Route::get('/', [JournalEntryController::class, 'index'])
        ->middleware('permission:journal_entries.view');

    Route::post('/', [JournalEntryController::class, 'store'])
        ->middleware('permission:journal_entries.create');

    Route::get('/{entryId}', [JournalEntryController::class, 'show'])
        ->middleware('permission:journal_entries.view');

    Route::put('/{entryId}', [JournalEntryController::class, 'update'])
        ->middleware('permission:journal_entries.edit');

    Route::post('/{entryId}/post', [JournalEntryController::class, 'post'])
        ->middleware('permission:journal_entries.post');
});

// Fiscal Years
Route::prefix('fiscal-years')->group(function () {
    Route::get('/', [FiscalYearController::class, 'index'])
        ->middleware('permission:fiscal_years.view');

    Route::post('/', [FiscalYearController::class, 'store'])
        ->middleware('permission:fiscal_years.create');

    Route::get('/{yearId}', [FiscalYearController::class, 'show'])
        ->middleware('permission:fiscal_years.view');

    Route::put('/{yearId}', [FiscalYearController::class, 'update'])
        ->middleware('permission:fiscal_years.edit');

    Route::post('/{yearId}/close', [FiscalYearController::class, 'close'])
        ->middleware('permission:fiscal_years.close');

    Route::post('/{yearId}/reopen', [FiscalYearController::class, 'reopen'])
        ->middleware('permission:fiscal_years.reopen');
});

// Accounting Periods
Route::prefix('accounting-periods')->group(function () {
    Route::get('/', [AccountingPeriodController::class, 'index'])
        ->middleware('permission:accounting_periods.view');

    Route::post('/', [AccountingPeriodController::class, 'store'])
        ->middleware('permission:accounting_periods.create');

    Route::get('/{periodId}', [AccountingPeriodController::class, 'show'])
        ->middleware('permission:accounting_periods.view');

    Route::put('/{periodId}', [AccountingPeriodController::class, 'update'])
        ->middleware('permission:accounting_periods.edit');

    Route::post('/{periodId}/close', [AccountingPeriodController::class, 'close'])
        ->middleware('permission:accounting_periods.close');

    Route::post('/{periodId}/lock', [AccountingPeriodController::class, 'lock'])
        ->middleware('permission:accounting_periods.lock');

    Route::post('/{periodId}/reopen', [AccountingPeriodController::class, 'reopen'])
        ->middleware('permission:accounting_periods.reopen');
});

Route::prefix('general-ledger')->group(function () {
    Route::get('/', [GeneralLedgerController::class, 'index'])
        ->middleware('permission:general_ledger.view');
});

Route::prefix('trial-balance')->group(function () {
    Route::get('/', [TrialBalanceController::class, 'index'])
        ->middleware('permission:trial_balance.view');
});

Route::prefix('profit-loss')->group(function () {
    Route::get('/', [ProfitLossController::class, 'index'])
        ->middleware('permission:profit_loss_report.view');
});

Route::prefix('balance-sheet')->group(function () {
    Route::get('/', [BalanceSheetController::class, 'index'])
        ->middleware('permission:balance_sheet_report.view');
});

Route::middleware('active.branch')->group(function(){
    Route::prefix('cash-bank-accounts')->group(function () {

        Route::get('/', [CashBankAccountController::class, 'index'])
            ->middleware('permission:cash_bank_accounts.view');

        Route::post('/', [CashBankAccountController::class, 'store'])
            ->middleware('permission:cash_bank_accounts.create');

        Route::post('/opening-balance', [CashBankAccountController::class, 'openingBalance'])
            ->middleware('permission:cash_bank_accounts.opening_balance');

        Route::get('/{id}', [CashBankAccountController::class, 'show'])
            ->middleware('permission:cash_bank_accounts.view');

    });
});