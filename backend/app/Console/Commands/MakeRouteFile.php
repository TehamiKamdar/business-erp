<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class MakeRouteFile extends Command
{
    protected $signature = 'make:route {name}';
    protected $description = 'Create a new route file';

    public function handle(): int
    {
        $name = Str::kebab($this->argument('name'));
        $path = base_path("routes/{$name}.php");

        if (File::exists($path)) {
            $this->error("routes/{$name}.php already exists.");
            return self::FAILURE;
        }

        $stub = <<<PHP
        <?php

        use Illuminate\Support\Facades\Route;

        // Write your routes here

        PHP;

        File::put($path, $stub);

        $this->info("Created routes/{$name}.php");
        $this->line("Make sure to add this file in your web.php or api.php: require __DIR__ . '/{$name}.php';");

        return self::SUCCESS;
    }
}