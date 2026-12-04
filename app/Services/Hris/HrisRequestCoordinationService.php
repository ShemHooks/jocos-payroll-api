<?php

namespace App\Services\Hris;

use App\Models\HrisSyncRequest;
use Illuminate\Support\Facades\DB;
use LogicException;

class HrisRequestCoordinationService
{
    private const SUPERSEDABLE_STATUSES = [
        'pending',
        'under_review',
        'returned',
    ];

    private const PROTECTED_STATUSES = [
        'approved',
        'synchronizing',
        'sync_failed',
    ];

    public function __construct(
        private readonly HrisStaleRequestService $staleRequestService,
    ) {
    }

    /**
     * Coordinate unresolved synchronization requests
     * within the same local database transaction.
     */
    public function coordinate(
        HrisSyncRequest $replacement
    ): array {
        if (
            DB::connection('mariadb')
                ->transactionLevel() < 1
        ) {
            throw new LogicException(
                'Request coordination requires an active transaction.'
            );
        }

        if (!$replacement->exists) {
            throw new LogicException(
                'Replacement request must be persisted.'
            );
        }

        if ($replacement->status !== 'pending') {
            return [
                'superseded' => 0,
                'request_ids' => [],
            ];
        }

        $requests = HrisSyncRequest::query()
            ->where(
                'hris_employee_id',
                $replacement->hris_employee_id
            )
            ->where('id', '!=', $replacement->id)
            ->whereIn(
                'status',
                array_merge(
                    self::SUPERSEDABLE_STATUSES,
                    self::PROTECTED_STATUSES
                )
            )
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $supersededIds = [];

        foreach ($requests as $request) {
            if (
                in_array(
                    $request->status,
                    self::PROTECTED_STATUSES,
                    true
                )
            ) {
                throw new LogicException(
                    'An approved or protected synchronization '
                    . 'request already exists for this employee.'
                );
            }

            $inspection = $this->staleRequestService
                ->inspect($request);

            if ($inspection['action'] !== 'supersede') {
                throw new LogicException(
                    'An unresolved synchronization request '
                    . 'requires Accounting investigation.'
                );
            }

            $request->status = 'superseded';

            $request->failure_reason =
                'STALE_SOURCE: '
                . $inspection['reason']
                . '; REPLACED_BY: '
                . $replacement->id;

            $request->save();

            $supersededIds[] = (int) $request->id;
        }

        return [
            'superseded' => count($supersededIds),
            'request_ids' => $supersededIds,
        ];
    }
}