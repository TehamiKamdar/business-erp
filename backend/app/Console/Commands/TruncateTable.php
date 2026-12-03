<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TruncateTable extends Command
{
    protected $signature = 'db:truncate-table {table}';

    protected $description = 'Truncate a database table by name';

    public function handle(): int
    {
        $table = $this->argument('table');

        if (!Schema::hasTable($table)) {
            $this->error("Table '{$table}' does not exist.");

            return self::FAILURE;
        }

        if (!$this->confirm("Are you sure you want to truncate '{$table}'?")) {
            $this->info('Operation cancelled.');

            return self::SUCCESS;
        }

        try {
            Schema::disableForeignKeyConstraints();

            DB::table($table)->truncate();

            Schema::enableForeignKeyConstraints();

            $this->info("Table '{$table}' truncated successfully.");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Schema::enableForeignKeyConstraints();

            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}