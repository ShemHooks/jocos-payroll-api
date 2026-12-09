<?php

namespace App\Services\Hris;

use App\Models\HrisSyncRequest;
use Illuminate\Support\Facades\DB;
use LogicException;

class HrisRequestCoordinationService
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

    private const REPLACEMENT_ELIGIBLE_REASONS = [
        'HRIS_SOURCE_CHANGED',
        'MISSING_HRIS_APPOINTMENT',
        'APPOINTMENT_NO_LONGER_CURRENT',
    ];

    private const APPOINTMENT_REPLACEMENT_REASONS = [
        'MISSING_HRIS_APPOINTMENT',
        'APPOINTMENT_NO_LONGER_CURRENT',
    ];

    public function __construct(
        private readonly HrisStaleRequestService $staleRequestService,
        private readonly HrisSourceValidationService $validationService,
        private readonly HrisSourceHashService $hashService,
    ) {
    }

    /**
     * Coordinate unresolved requests and compatible
     * manually resolved approvals.
     *
     * All writes must belong to the same transaction
     * as replacement request persistence.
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

        $replacement = HrisSyncRequest::query()
            ->lockForUpdate()
            ->findOrFail($replacement->getKey());

        /*
        |--------------------------------------------------------------------------
        | Existing Non-Pending Requests
        |--------------------------------------------------------------------------
        */

        if (!$replacement->isPending()) {
            return $this->buildResult([], []);
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Replacement State
        |--------------------------------------------------------------------------
        */

        $this->ensureValidReplacement($replacement);

        /*
        |--------------------------------------------------------------------------
        | Lock Unresolved Requests
        |--------------------------------------------------------------------------
        */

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

            /*
             * Protected approvals must first be
             * resolved explicitly by Accounting.
             */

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

            $reason = $inspection['reason'] ?? null;

            if (
                !is_string($reason) ||
                !$this->isCompatibleReplacement(
                    $request,
                    $replacement,
                    $reason
                )
            ) {
                throw new LogicException(
                    'The pending request is not a compatible '
                    . 'replacement for the stale request.'
                );
            }

            $this->ensureAutomaticSupersessionAllowed(
                $request
            );

            /*
             * Preserve the original snapshots,
             * review history and failure information.
             */

            $request->forceFill([
                'status' =>
                    HrisSyncRequest::STATUS_SUPERSEDED,

                'resolution_reason' =>
                    $reason,

                'replacement_request_id' =>
                    $replacement->id,
            ]);

            if (!$request->saveOrFail()) {
                throw new LogicException(
                    'The stale request could not be superseded.'
                );
            }

            $supersededIds[] = (int) $request->id;
        }

        /*
        |--------------------------------------------------------------------------
        | Link Manually Resolved Approvals
        |--------------------------------------------------------------------------
        */

        $linkedResolutionIds =
            $this->linkResolvedRequests($replacement);

        return $this->buildResult(
            $supersededIds,
            $linkedResolutionIds
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Replacement Validation
    |--------------------------------------------------------------------------
    */

    private function ensureValidReplacement(
        HrisSyncRequest $replacement
    ): void {
        if (
            !$replacement->isPending() ||
            $replacement->reviewed_by !== null ||
            $replacement->reviewed_at !== null ||
            $replacement->approved_by !== null ||
            $replacement->approved_at !== null ||
            $replacement->synced_at !== null ||
            $replacement->last_sync_attempt_at !== null ||
            $replacement->sync_attempts !== 0 ||
            $replacement->hasResolutionMetadata() ||
            $replacement->hasReplacementRequest()
        ) {
            throw new LogicException(
                'The replacement contains unexpected workflow metadata.'
            );
        }

        $validation = $this->validationService
            ->validate($replacement);

        if (($validation['valid'] ?? false) !== true) {
            throw new LogicException(
                'The replacement HRIS source is no longer valid.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Automatic Supersession Validation
    |--------------------------------------------------------------------------
    */

    private function ensureAutomaticSupersessionAllowed(
        HrisSyncRequest $request
    ): void {
        if (
            !in_array(
                $request->status,
                self::SUPERSEDABLE_STATUSES,
                true
            ) ||
            $request->approved_by !== null ||
            $request->approved_at !== null ||
            $request->synced_at !== null ||
            $request->last_sync_attempt_at !== null ||
            $request->sync_attempts !== 0 ||
            $request->hasResolutionMetadata() ||
            $request->hasReplacementRequest()
        ) {
            throw new LogicException(
                'The request contains protected or inconsistent '
                . 'workflow metadata.'
            );
        }

        if ($request->appointment()->exists()) {
            throw new LogicException(
                'The request already has a local appointment.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Replacement Compatibility
    |--------------------------------------------------------------------------
    */

    private function isCompatibleReplacement(
        HrisSyncRequest $original,
        HrisSyncRequest $replacement,
        string $reason
    ): bool {
        /*
         * Only recognized replacement-related
         * source changes are eligible.
         */

        if (
            !in_array(
                $reason,
                self::REPLACEMENT_ELIGIBLE_REASONS,
                true
            )
        ) {
            return false;
        }

        /*
         * Enforce request identity and ownership.
         */

        if (
            $original->id === $replacement->id ||
            $original->hris_employee_id !==
            $replacement->hris_employee_id ||
            $original->employee_id !==
            $replacement->employee_id
        ) {
            return false;
        }

        /*
         * Registration requests cannot be replaced
         * by existing employee update requests.
         */

        if (
            $original->isNewEmployee() !==
            $replacement->isNewEmployee()
        ) {
            return false;
        }

        /*
         * A replacement must represent a genuinely
         * different source event.
         */

        if (
            $this->hashService->matches(
                $original->source_hash,
                $replacement->source_hash
            )
        ) {
            return false;
        }

        /*
         * Employee-only requests must never replace
         * appointment-bearing requests.
         */

        if (
            $original->isAppointmentRelated() &&
            !$replacement->isAppointmentRelated()
        ) {
            return false;
        }

        /*
         * Both requests must originate from
         * compatible local approved baselines.
         */

        if (
            !$this->hasCompatibleBaseline(
                $original,
                $replacement
            )
        ) {
            return false;
        }

        /*
         * A different HRIS appointment is permitted
         * only when the original appointment has
         * disappeared or is no longer current.
         */

        if (
            $original->isAppointmentRelated() &&
            $replacement->isAppointmentRelated() &&
            $original->hris_appointment_id !==
            $replacement->hris_appointment_id
        ) {
            return in_array(
                $reason,
                self::APPOINTMENT_REPLACEMENT_REASONS,
                true
            );
        }

        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | Previous Snapshot Compatibility
    |--------------------------------------------------------------------------
    */

    private function hasCompatibleBaseline(
        HrisSyncRequest $original,
        HrisSyncRequest $replacement
    ): bool {
        $originalPrevious =
            $original->previous_snapshot;

        $replacementPrevious =
            $replacement->previous_snapshot;

        /*
         * New employee registrations must both
         * originate without a local baseline.
         */

        if ($original->isNewEmployee()) {
            return $originalPrevious === null
                && $replacementPrevious === null;
        }

        if (
            !is_array($originalPrevious) ||
            !is_array($replacementPrevious) ||
            !is_array($originalPrevious['employee'] ?? null) ||
            !is_array($replacementPrevious['employee'] ?? null)
        ) {
            return false;
        }

        if (
            ($originalPrevious['schema_version'] ?? null) !==
            ($replacementPrevious['schema_version'] ?? null)
        ) {
            return false;
        }

        $originalEmployee =
            $originalPrevious['employee'];

        $replacementEmployee =
            $replacementPrevious['employee'];

        if (
            ($originalEmployee['hris_employee_id'] ?? null)
            !== $original->hris_employee_id ||
            ($replacementEmployee['hris_employee_id'] ?? null)
            !== $replacement->hris_employee_id
        ) {
            return false;
        }

        $originalEmployeeHash =
            $this->hashService->hashEmployee(
                $originalEmployee
            );

        $replacementEmployeeHash =
            $this->hashService->hashEmployee(
                $replacementEmployee
            );

        if (
            !$this->hashService->matches(
                $originalEmployeeHash,
                $replacementEmployeeHash
            )
        ) {
            return false;
        }

        /*
         * Employee-only requests do not require
         * an appointment baseline comparison.
         */

        if (!$original->isAppointmentRelated()) {
            return true;
        }

        $originalAppointment =
            $originalPrevious['appointment'] ?? null;

        $replacementAppointment =
            $replacementPrevious['appointment'] ?? null;

        if (
            $originalAppointment === null ||
            $replacementAppointment === null
        ) {
            return $originalAppointment === null
                && $replacementAppointment === null;
        }

        if (
            !is_array($originalAppointment) ||
            !is_array($replacementAppointment)
        ) {
            return false;
        }

        if (
            ($originalAppointment['hris_employee_id'] ?? null)
            !== $original->hris_employee_id ||
            ($replacementAppointment['hris_employee_id'] ?? null)
            !== $replacement->hris_employee_id
        ) {
            return false;
        }

        $originalAppointmentHash =
            $this->hashService->hashAppointment(
                $originalAppointment
            );

        $replacementAppointmentHash =
            $this->hashService->hashAppointment(
                $replacementAppointment
            );

        return $this->hashService->matches(
            $originalAppointmentHash,
            $replacementAppointmentHash
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Manually Resolved Approval Linking
    |--------------------------------------------------------------------------
    */

    private function linkResolvedRequests(
        HrisSyncRequest $replacement
    ): array {
        $resolvedRequests = HrisSyncRequest::query()
            ->resolved()
            ->where(
                'hris_employee_id',
                $replacement->hris_employee_id
            )
            ->where('id', '!=', $replacement->id)
            ->where('id', '<', $replacement->id)
            ->whereNull('replacement_request_id')
            ->whereNotNull('approved_by')
            ->whereNotNull('approved_at')
            ->whereNull('synced_at')
            ->whereIn(
                'resolution_reason',
                self::REPLACEMENT_ELIGIBLE_REASONS
            )
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $linkedIds = [];

        foreach ($resolvedRequests as $request) {
            if (!$request->isResolved()) {
                continue;
            }

            /*
             * Revalidate the original request because
             * HRIS may have changed again since its
             * manual resolution.
             */

            $validation = $this->validationService
                ->validate($request);

            if (
                ($validation['valid'] ?? false) === true ||
                ($validation['stale'] ?? false) !== true
            ) {
                continue;
            }

            $currentReason =
                $validation['reason'] ?? null;

            if (!is_string($currentReason)) {
                continue;
            }

            if (
                !$this->isCompatibleReplacement(
                    $request,
                    $replacement,
                    $currentReason
                )
            ) {
                continue;
            }

            if ($request->appointment()->exists()) {
                throw new LogicException(
                    'A resolved request contains a local appointment.'
                );
            }

            /*
             * Link the replacement without modifying
             * the original Accounting resolution.
             */

            $request->forceFill([
                'replacement_request_id' =>
                    $replacement->id,
            ]);

            if (!$request->saveOrFail()) {
                throw new LogicException(
                    'The resolved approval could not be linked.'
                );
            }

            $linkedIds[] = (int) $request->id;
        }

        return $linkedIds;
    }

    /*
    |--------------------------------------------------------------------------
    | Coordination Result
    |--------------------------------------------------------------------------
    */

    private function buildResult(
        array $supersededIds,
        array $linkedResolutionIds
    ): array {
        return [
            'superseded' =>
                count($supersededIds),

            'request_ids' =>
                $supersededIds,

            'linked_resolutions' =>
                count($linkedResolutionIds),

            'linked_resolution_ids' =>
                $linkedResolutionIds,
        ];
    }
}