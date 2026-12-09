<?php

namespace App\Services\Hris;

use App\Models\HrisSyncRequest;
use InvalidArgumentException;
use LogicException;

class HrisStaleRequestService
{
    private const SUPERSEDABLE_STATUSES = [
        HrisSyncRequest::STATUS_PENDING,
        HrisSyncRequest::STATUS_UNDER_REVIEW,
        HrisSyncRequest::STATUS_RETURNED,
    ];

    private const PROTECTED_STATUSES = [
        HrisSyncRequest::STATUS_APPROVED,
        HrisSyncRequest::STATUS_SYNCHRONIZING,
        HrisSyncRequest::STATUS_SYNC_FAILED,
    ];

    private const TERMINAL_STATUSES = [
        HrisSyncRequest::STATUS_SYNCED,
        HrisSyncRequest::STATUS_SUPERSEDED,
    ];

    private const SOURCE_CHANGE_REASONS = [
        'HRIS_SOURCE_CHANGED',
        'MISSING_HRIS_EMPLOYEE',
        'MISSING_HRIS_APPOINTMENT',
        'APPOINTMENT_NO_LONGER_CURRENT',
        'EMPLOYEE_SEPARATED',
        'SEPARATION_APPOINTMENT',
    ];

    public function __construct(
        private readonly HrisSourceValidationService $validationService,
    ) {
    }

    /**
     * Inspect a synchronization request without writing.
     *
     * A supersede recommendation does not authorize
     * standalone supersession.
     */
    public function inspect(
        HrisSyncRequest $request
    ): array {
        if (
            in_array(
                $request->status,
                self::TERMINAL_STATUSES,
                true
            )
        ) {
            return [
                'request_id' => $request->id,

                'status' => $request->status,

                'action' => 'skipped',

                'reason' => 'TERMINAL_REQUEST',

                'requires_investigation' => false,
            ];
        }

        $validation = $this->validationService
            ->validate($request);

        if ($validation['valid']) {
            return [
                'request_id' => $request->id,

                'status' => $request->status,

                'action' => 'unchanged',

                'reason' => null,

                'requires_investigation' => false,
            ];
        }

        if (
            in_array(
                $request->status,
                self::SUPERSEDABLE_STATUSES,
                true
            ) &&
            in_array(
                $validation['reason'],
                self::SOURCE_CHANGE_REASONS,
                true
            )
        ) {
            return [
                'request_id' => $request->id,

                'status' => $request->status,

                'action' => 'supersede',

                'reason' => $validation['reason'],

                'requires_investigation' => true,
            ];
        }

        return [
            'request_id' => $request->id,

            'status' => $request->status,

            'action' => 'blocked',

            'reason' => $validation['reason'],

            'requires_investigation' => true,
        ];
    }

    /**
     * Standalone stale request mutation is disabled.
     *
     * Automatic supersession must be coordinated
     * with a compatible replacement request.
     *
     * Approved and failed requests require explicit
     * Accounting resolution.
     *
     * @deprecated Use HrisRequestCoordinationService
     *             or HrisStaleApprovalResolutionService.
     */
    public function process(
        int $requestId
    ): array {
        if ($requestId < 1) {
            throw new InvalidArgumentException(
                'Invalid synchronization request ID.'
            );
        }

        throw new LogicException(
            'Standalone stale request processing is disabled. '
            . 'Use replacement coordination or authorized '
            . 'Accounting resolution.'
        );
    }

    /**
     * Inspect unresolved synchronization requests.
     *
     * This operation is strictly read-only.
     */
    public function scan(
        bool $dryRun = true,
        int $chunkSize = 200
    ): array {
        if ($chunkSize < 1 || $chunkSize > 1000) {
            throw new InvalidArgumentException(
                'Chunk size must be between 1 and 1000.'
            );
        }

        if (!$dryRun) {
            throw new LogicException(
                'Standalone stale request execution is disabled. '
                . 'Stale request scanning is read-only.'
            );
        }

        $summary = [
            'dry_run' => true,
            'scanned' => 0,
            'unchanged' => 0,
            'would_supersede' => 0,
            'superseded' => 0,
            'blocked' => 0,
            'skipped' => 0,
        ];

        $query = HrisSyncRequest::query()
            ->whereIn(
                'status',
                array_merge(
                    self::SUPERSEDABLE_STATUSES,
                    self::PROTECTED_STATUSES
                )
            );

        foreach (
            $query->lazyById($chunkSize)
            as $request
        ) {
            $result = $this->inspect($request);

            $summary['scanned']++;

            match ($result['action']) {
                'unchanged' =>
                    $summary['unchanged']++,

                'supersede' =>
                    $summary['would_supersede']++,

                'blocked' =>
                    $summary['blocked']++,

                'skipped' =>
                    $summary['skipped']++,

                default =>
                    throw new LogicException(
                        'Unsupported stale inspection action.'
                    ),
            };
        }

        return $summary;
    }
}