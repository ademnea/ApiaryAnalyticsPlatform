<?php

namespace App\Console\Commands;

use App\Services\AudioClassification\HiveAudioClassificationService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Runs every five minutes from the scheduler. Collecting first means a
 * recording whose job just failed can go out again in the same run.
 */
class ClassifyHiveAudioCommand extends Command
{
    protected $signature = 'hive-audio:classify
        {--force : Send whatever is waiting now, ignoring the minimum batch size and wait time}
        {--collect-only : Only collect finished jobs; send nothing}';

    protected $description = 'Collects finished hive sound classifications from RunPod and sends the next batch of recordings when one is due.';

    public function handle(HiveAudioClassificationService $classifier): int
    {
        if ($missing = $classifier->missingSettings()) {
            $this->warn('Hive audio classification is off. Set: '.implode(', ', $missing));

            return self::SUCCESS;
        }

        $collected = $classifier->collect();
        $this->line(sprintf(
            'Collected: %d completed, %d failed, %d still with RunPod.',
            $collected['completed'], $collected['failed'], $collected['waiting'],
        ));

        if ($this->option('collect-only')) {
            return self::SUCCESS;
        }

        try {
            $batch = $classifier->submitIfDue((bool) $this->option('force'));
        } catch (Throwable $e) {
            report($e);
            $this->error('RunPod did not accept the batch: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line($batch === null
            ? 'No batch due.'
            : sprintf('Sent %d of %d waiting recordings as RunPod job %s.', $batch['recordings'], $batch['waiting'], $batch['job_id']));

        return self::SUCCESS;
    }
}
