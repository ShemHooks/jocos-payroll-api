<?php

namespace App\Services\Hris;

use App\Models\HrisSyncRequest;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class HrisStaleRequestService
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

    private const TERMINAL_STATUSES = [
        'synced',
        'superseded',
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
     * Revalidate and supersede a stale request.
     *
     * Preserve the original snapshots, reviewer,
     * approver, timestamps, and remarks.
     */
    public function process(
        int $requestId
    ): array {
        if ($requestId < 1) {
            throw new InvalidArgumentException(
                'Invalid synchronization request ID.'
            );
        }

        return DB::connection('mariadb')->transaction(
            function () use ($requestId) {
                $request = HrisSyncRequest::query()
                    ->whereKey($requestId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $result = $this->inspect($request);

                if ($result['action'] !== 'supersede') {
                    return $result;
                }

                $request->status = 'superseded';

                $request->failure_reason =
                    'STALE_SOURCE: ' . $result['reason'];

                $request->save();

                return [
                    'request_id' => $request->id,

                    'status' => $request->status,

                    'action' => 'superseded',

                    'reason' => $result['reason'],

                    'requires_investigation' => true,
                ];
            },
            3
        );
    }

    /**
     * Inspect or process unresolved requests.
     *
     * Dry-run is enabled by default.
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

        $summary = [
            'dry_run' => $dryRun,
            'scanned' => 0,
            'unchanged' => 0,
            'would_supersede' => 0,
            'superseded' => 0,
            'blocked' => 0,
            'skipped' => 0,
        ];

        $query = HrisSyncRequest::query()
            ->whereIn('status', array_merge(
                self::SUPERSEDABLE_STATUSES,
                self::PROTECTED_STATUSES
            ));

        foreach (
            $query->lazyById($chunkSize)
            as $request
        ) {
            $result = $dryRun
                ? $this->inspect($request)
                : $this->process((int) $request->id);

            $summary['scanned']++;

            match ($result['action']) {
                'unchanged' =>
                    $summary['unchanged']++,

                'supersede' =>
                    $summary['would_supersede']++,

                'superseded' =>
                    $summary['superseded']++,

                'blocked' =>
                    $summary['blocked']++,

                'skipped' =>
                    $summary['skipped']++,
            };
        }

        return $summary;
    }
}