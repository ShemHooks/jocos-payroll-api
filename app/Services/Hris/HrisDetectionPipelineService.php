<?php

namespace App\Services\Hris;

use App\Models\HrisSyncRequest;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class HrisDetectionPipelineService
{
    public function __construct(
        private readonly HrisReconciliationService $reconciliationService,
        private readonly HrisSyncRequestService $syncRequestService,
        private readonly HrisSourceValidationService $validationService,
        private readonly HrisStaleRequestService $staleRequestService,
        private readonly HrisSourceHashService $hashService,
        private readonly HrisRequestCoordinationService $coordinationService,
    ) {
    }

    /**
     * Run the HRIS detection pipeline.
     *
     * Dry-run mode does not modify the Payroll database.
     */
    public function run(
        bool $dryRun = true,
        int $chunkSize = 200
    ): array {
        if ($chunkSize < 1 || $chunkSize > 1000) {
            throw new InvalidArgumentException(
                'Chunk size must be between 1 and 1000.'
            );
        }

        $startedAt = now();

        $summary = [
            'dry_run' => $dryRun,
            'started_at' => $startedAt->toIso8601String(),
            'finished_at' => null,
            'scanned' => 0,
            'candidates' => 0,
            'validated' => 0,
            'created' => 0,
            'existing' => 0,

            /*
             * Request coordination statistics.
             */
            'superseded_requests' => 0,
            'linked_resolutions' => 0,

            'investigations' => 0,
            'source_rejected' => 0,
            'candidates_with_data_issues' => 0,
            'request_types' => [],
            'issue_counts' => [],
            'stale_requests' => [],
        ];

        foreach (
            $this->reconciliationService->scan($chunkSize)
            as $candidate
        ) {
            $summary['scanned']++;

            foreach (
                $candidate['data_issues'] ?? []
                as $issue
            ) {
                $summary['issue_counts'][$issue] =
                    ($summary['issue_counts'][$issue] ?? 0) + 1;
            }

            if ($candidate['kind'] === 'investigation') {
                $summary['investigations']++;

                continue;
            }

            if ($candidate['kind'] !== 'sync_candidate') {
                throw new LogicException(
                    'Unsupported reconciliation result.'
                );
            }

            $summary['candidates']++;

            if (!empty($candidate['data_issues'])) {
                $summary['candidates_with_data_issues']++;
            }

            $result = $this->processCandidate(
                $candidate,
                $dryRun
            );

            if ($result['action'] === 'source_rejected') {
                $summary['source_rejected']++;

                $reason = $result['reason'];

                $summary['issue_counts'][$reason] =
                    ($summary['issue_counts'][$reason] ?? 0) + 1;

                continue;
            }

            $summary['validated']++;

            $type = $candidate['request_type'];

            $summary['request_types'][$type] =
                ($summary['request_types'][$type] ?? 0) + 1;

            if ($result['action'] === 'created') {
                $summary['created']++;
            }

            if ($result['action'] === 'existing') {
                $summary['existing']++;
            }

            /*
             * Aggregate automatic supersession results.
             */

            $summary['superseded_requests'] +=
                $result['superseded_requests'] ?? 0;

            /*
             * Aggregate manually resolved approvals
             * linked to compatible replacement requests.
             */

            $summary['linked_resolutions'] +=
                $result['linked_resolutions'] ?? 0;
        }

        /*
         * Inspect remaining unresolved requests.
         *
         * Requests with valid replacements are coordinated
         * during candidate persistence.
         *
         * Requests without replacements remain available
         * for Accounting investigation.
         *
         * Standalone stale inspection must remain read-only.
         */

        $summary['stale_requests'] =
            $this->staleRequestService->scan(
                dryRun: true,
                chunkSize: $chunkSize
            );

        ksort($summary['request_types']);
        ksort($summary['issue_counts']);

        $summary['finished_at'] =
            now()->toIso8601String();

        return $summary;
    }

    /**
     * Validate and process one reconciled candidate.
     */
    public function processCandidate(
        array $candidate,
        bool $dryRun = true
    ): array {
        if (
            ($candidate['kind'] ?? null)
            !== 'sync_candidate'
        ) {
            throw new InvalidArgumentException(
                'Only synchronization candidates are supported.'
            );
        }

        if ($dryRun) {
            return $this->validateCandidate($candidate);
        }

        return DB::connection('mariadb')->transaction(
            function () use ($candidate) {

                /*
                |--------------------------------------------------------------------------
                | Validate Candidate Source
                |--------------------------------------------------------------------------
                */

                $validation = $this->validateCandidate(
                    $candidate
                );

                if (
                    $validation['action']
                    === 'source_rejected'
                ) {
                    return $validation;
                }

                /*
                |--------------------------------------------------------------------------
                | Create or Retrieve Synchronization Request
                |--------------------------------------------------------------------------
                */

                $request =
                    $this->syncRequestService->createPending(
                        requestType:
                        $candidate['request_type'],

                        sourceSnapshot:
                        $candidate['source_snapshot'],

                        previousSnapshot:
                        $candidate['previous_snapshot'],

                        employeeId:
                        $candidate['employee_id'],

                        previousApprovalId:
                        $candidate['previous_approval_id'],
                    );

                $wasRecentlyCreated =
                    $request->wasRecentlyCreated;

                /*
                |--------------------------------------------------------------------------
                | Coordinate Replacement Requests
                |--------------------------------------------------------------------------
                |
                | Automatic supersession and manual
                | resolution linking must belong to
                | the same local database transaction.
                |
                */

                $coordination =
                    $this->coordinationService->coordinate(
                        $request
                    );

                /*
                |--------------------------------------------------------------------------
                | Final HRIS Source Revalidation
                |--------------------------------------------------------------------------
                |
                | If validation fails, request creation,
                | automatic supersession and replacement
                | linking must all roll back.
                |
                */

                $validation = $this->validationService
                    ->validate($request);

                if (!$validation['valid']) {
                    throw new LogicException(
                        'HRIS source changed during persistence. '
                        . 'Transaction rolled back.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Candidate Processing Result
                |--------------------------------------------------------------------------
                */

                return [
                    'action' => $wasRecentlyCreated
                        ? 'created'
                        : 'existing',

                    'request_id' => $request->id,

                    'status' => $request->status,

                    'superseded_requests' =>
                        $coordination['superseded'],

                    'superseded_request_ids' =>
                        $coordination['request_ids'],

                    'linked_resolutions' =>
                        $coordination['linked_resolutions'],

                    'linked_resolution_ids' =>
                        $coordination['linked_resolution_ids'],

                    'reason' => null,
                ];
            },
            3
        );
    }

    /**
     * Validate a candidate using an unsaved request model.
     */
    private function validateCandidate(
        array $candidate
    ): array {
        $sourceSnapshot =
            $candidate['source_snapshot'] ?? null;

        if (!is_array($sourceSnapshot)) {
            throw new InvalidArgumentException(
                'Candidate source snapshot is invalid.'
            );
        }

        $sourceHash = $this->hashService
            ->hashCombined($sourceSnapshot);

        if (
            !$this->hashService->matches(
                $candidate['source_hash'],
                $sourceHash
            )
        ) {
            throw new LogicException(
                'Candidate source hash mismatch.'
            );
        }

        /*
         * This model is intentionally never saved.
         */

        $request = new HrisSyncRequest();

        $request->hris_employee_id =
            $candidate['hris_employee_id'];

        $request->hris_appointment_id =
            $candidate['hris_appointment_id'];

        $request->source_snapshot =
            $sourceSnapshot;

        $request->source_hash =
            $sourceHash;

        $validation = $this->validationService
            ->validate($request);

        if (!$validation['valid']) {
            return [
                'action' => 'source_rejected',

                'request_id' => null,

                'superseded_requests' => 0,

                'superseded_request_ids' => [],

                'linked_resolutions' => 0,

                'linked_resolution_ids' => [],

                'reason' => $validation['reason'],
            ];
        }

        return [
            'action' => 'validated',

            'request_id' => null,

            'superseded_requests' => 0,

            'superseded_request_ids' => [],

            'linked_resolutions' => 0,

            'linked_resolution_ids' => [],

            'reason' => null,
        ];
    }
}