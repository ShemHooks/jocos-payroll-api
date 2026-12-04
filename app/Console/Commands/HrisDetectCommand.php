<?php

namespace App\Console\Commands;

use App\Services\Hris\HrisDetectionPipelineService;
use Illuminate\Console\Command;
use Throwable;

class HrisDetectCommand extends Command
{
    protected $signature = 'hris:detect
                            {--dry-run : Detect changes without database writes}
                            {--execute : Persist pending synchronization requests}
                            {--chunk=200 : Detection chunk size}';

    protected $description =
        'Detect and reconcile HRIS employee and appointment changes';

    public function handle(
        HrisDetectionPipelineService $pipeline
    ): int {
        if (
            $this->option('dry-run') &&
            $this->option('execute')
        ) {
            $this->error(
                'Use either --dry-run or --execute, not both.'
            );

            return self::FAILURE;
        }

        $chunkSize = filter_var(
            $this->option('chunk'),
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1,
                    'max_range' => 1000,
                ],
            ]
        );

        if ($chunkSize === false) {
            $this->error(
                'Chunk size must be between 1 and 1000.'
            );

            return self::FAILURE;
        }

        $dryRun = !$this->option('execute');

        // Execution is restricted to local development
        // until production safeguards are implemented.

        if (!$dryRun && !app()->environment('local')) {
            $this->error(
                'Execution is currently restricted '
                . 'to the local environment.'
            );

            return self::FAILURE;
        }

        $this->newLine();

        $this->info('PGNO Payroll - HRIS Detection');

        $this->line(str_repeat('=', 50));

        $this->line(
            'Mode: ' . ($dryRun ? 'DRY RUN' : 'EXECUTION')
        );

        $this->line('Chunk size: ' . $chunkSize);

        if ($dryRun) {
            $this->warn(
                'No synchronization requests will be created.'
            );
        } else {
            $this->warn(
                'Pending synchronization requests will be persisted.'
            );

            if (!$this->confirm('Continue?', false)) {
                $this->info('Detection cancelled.');

                return self::SUCCESS;
            }
        }

        $this->newLine();

        $this->info('Scanning HRIS records...');

        try {
            $summary = $pipeline->run(
                dryRun: $dryRun,
                chunkSize: $chunkSize
            );

            $this->displaySummary($summary);

            $requiresAttention =
                $summary['investigations'] > 0 ||
                $summary['source_rejected'] > 0 ||
                $summary['candidates_with_data_issues'] > 0 ||
                ($summary['stale_requests']['blocked'] ?? 0) > 0 ||
                ($summary['stale_requests']['would_supersede'] ?? 0) > 0;

            if ($requiresAttention) {
                $this->warn(
                    'Detection completed with issues requiring attention.'
                );
            } else {
                $this->info(
                    'HRIS detection completed successfully.'
                );
            }

            return self::SUCCESS;

        } catch (Throwable $exception) {
            report($exception);

            $this->error(
                'HRIS detection failed. Check the Laravel logs.'
            );

            if (!$dryRun) {
                $this->warn(
                    'Earlier requests may already have been persisted.'
                );
            }

            return self::FAILURE;
        }
    }

    private function displaySummary(array $summary): void
    {
        $this->newLine();

        $this->info('Detection Summary');

        $this->table(
            ['Metric', 'Result'],
            [
                ['Started at', $summary['started_at']],
                ['Finished at', $summary['finished_at']],
                ['Reconciled results', $summary['scanned']],
                ['Candidates', $summary['candidates']],
                ['Validated', $summary['validated']],
                ['Created requests', $summary['created']],
                ['Existing requests', $summary['existing']],
                ['Investigations', $summary['investigations']],
                ['Source rejected', $summary['source_rejected']],
                [
                    'Candidates with data issues',
                    $summary['candidates_with_data_issues'],
                ],
            ]
        );

        if (!empty($summary['request_types'])) {
            $this->newLine();

            $this->info('Request Types');

            $rows = [];

            foreach (
                $summary['request_types'] as $type => $count
            ) {
                $rows[] = [$type, $count];
            }

            $this->table(
                ['Request Type', 'Count'],
                $rows
            );
        }

        if (!empty($summary['issue_counts'])) {
            $this->newLine();

            $this->warn('Detected Data Issues');

            $rows = [];

            foreach (
                $summary['issue_counts'] as $issue => $count
            ) {
                $rows[] = [$issue, $count];
            }

            $this->table(
                ['Issue', 'Count'],
                $rows
            );
        }

        $stale = $summary['stale_requests'];

        $this->newLine();

        $this->info('Stale Request Inspection');

        $this->table(
            ['Metric', 'Count'],
            [
                ['Scanned', $stale['scanned'] ?? 0],
                ['Unchanged', $stale['unchanged'] ?? 0],
                [
                    'Would supersede',
                    $stale['would_supersede'] ?? 0,
                ],
                ['Superseded', $stale['superseded'] ?? 0],
                ['Blocked', $stale['blocked'] ?? 0],
                ['Skipped', $stale['skipped'] ?? 0],
            ]
        );

        $this->newLine();
    }
}