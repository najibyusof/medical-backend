<?php

namespace App\Console\Commands;

use App\Models\Patient;
use App\Services\TimelineService;
use Illuminate\Console\Command;

class RebuildTimeline extends Command
{
    protected $signature = 'timeline:rebuild {--patient= : Public patient ID (ULID) to rebuild}';

    protected $description = 'Rebuild medical timeline entries from source records';

    public function handle(TimelineService $timeline): int
    {
        $query = Patient::query();

        if ($patient = $this->option('patient')) {
            $query->where('ulid', $patient);
        }

        $patients = $query->get();
        $total = 0;

        foreach ($patients as $model) {
            $total += $timeline->rebuild($model);
        }

        $this->info("Rebuilt {$total} timeline entries for {$patients->count()} patient(s).");

        return self::SUCCESS;
    }
}
