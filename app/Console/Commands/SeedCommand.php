<?php

namespace App\Console\Commands;

use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Database\Console\Seeds\SeedCommand as BaseSeedCommand;

class SeedCommand extends BaseSeedCommand
{
    /**
     * Refuse DemoSeeder before the parent command asks for the production
     * confirmation prompt. Other seeders keep the normal Laravel behaviour.
     */
    public function handle()
    {
        if ($this->refusesDemoSeeder()) {
            return Command::FAILURE;
        }

        return parent::handle();
    }

    protected function refusesDemoSeeder(): bool
    {
        $class = ltrim((string) ($this->input->getArgument('class') ?? $this->input->getOption('class')), '\\');

        if ($class === '') {
            return false;
        }

        if (! str_contains($class, '\\')) {
            $class = 'Database\\Seeders\\'.$class;
        }

        if (! is_a($class, DemoSeeder::class, true)) {
            return false;
        }

        $error = DemoSeeder::environmentError((string) $this->laravel->environment());

        if ($error === null) {
            return false;
        }

        $this->components->error($error);

        return true;
    }
}
