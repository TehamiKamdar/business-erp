<?php

namespace App\Console\Commands;

use App\Models\FiscalYear;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ActivateFiscalYears extends Command
{
    protected $signature = 'fiscal-years:activate';
    protected $description = 'Open upcoming fiscal years whose start date has arrived';

    public function handle(): int
    {
        $today = now('Asia/Karachi')->toDateString();

        FiscalYear::where('status', 'upcoming')
            ->whereDate('start_date', '<=', $today)
            ->get()
            ->each(fn (FiscalYear $year) => DB::transaction(function () use ($year) {
                FiscalYear::where('company_id', $year->company_id)
                    ->update(['is_current' => false]);

                $year->update(['status' => 'open', 'is_current' => true]);

                $year->accountingPeriods()
                    ->where('status', 'upcoming')
                    ->update(['status' => 'open']);
            }));

        return self::SUCCESS;
    }
}