<?php

namespace App\Services\Hris;

use App\Models\Appointment;
use App\Models\Employee;
use App\Models\HrisSyncRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class HrisStaleApprovalResolutionService
{
    /*
    |--------------------------------------------------------------------------
    | Supported Resolution Reasons
    |--------------------------------------------------------------------------
    */

    private const RESOLVABLE_REASONS = [
        'HRIS_SOURCE_CHANGED',
        'MISSING_HRIS_EMPLOYEE',
        'MISSING_HRIS_APPOINTMENT',
        'APPOINTMENT_NO_LONGER_CURRENT',
        'EMPLOYEE_SEPARATED',
        'SEPARATION_APPOINTMENT',
    ];

    public function __construct(
        private readonly HrisSourceValidationService $sourceValidationService,
    ) {
    }

    /**
     * Resolve a stale approved or failed
     * synchronization request.
     *
     * Original approval and synchronization
     * history must remain unchanged.
     */
    public function resolve(
        int $requestId,
        User $actor,
        string $remarks
    ): array {
        if ($requestId < 1) {
            throw new LogicException(
                'Invalid synchronization request identifier.'
            );
        }

        $this->authorizeActor($actor);

        $remarks = $this->validateRemarks($remarks);

        $connection = DB::connection('mariadb');

        if ($connection->transactionLevel() !== 0) {
            throw new LogicException(
                'Resolution must begin outside an existing transaction.'
            );
        }

        return $connection->transaction(
            function () use ($requestId, $actor, $remarks): array {

                /*
                |--------------------------------------------------------------------------
                | Retrieve Request Context
                |--------------------------------------------------------------------------
                */

                $context = HrisSyncRequest::query()
                    ->findOrFail($requestId);

                /*
                |--------------------------------------------------------------------------
                | Lock Local Employee
                |--------------------------------------------------------------------------
                |
                | Maintain the employee-first locking
                | order used by synchronization.
                |
                */

                $employee = Employee::query()
                    ->where(
                        'hris_employee_id',
                        $context->hris_employee_id
                    )
                    ->lockForUpdate()
                    ->first();

                /*
                |--------------------------------------------------------------------------
                | Lock Synchronization Request
                |--------------------------------------------------------------------------
                */

                $syncRequest = HrisSyncRequest::query()
                    ->lockForUpdate()
                    ->findOrFail($requestId);

                if (
                    $syncRequest->hris_employee_id !==
                    $context->hris_employee_id
                ) {
                    throw new LogicException(
                        'The synchronization request context has changed.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Revalidate Accounting Authorization
                |--------------------------------------------------------------------------
                */

                $resolver = User::query()
                    ->findOrFail($actor->getKey());

                $this->authorizeActor($resolver);

                /*
                |--------------------------------------------------------------------------
                | Idempotent Resolution
                |--------------------------------------------------------------------------
                */

                if ($syncRequest->isResolved()) {
                    return $this->resolveExistingResolution(
                        $syncRequest,
                        $resolver,
                        $remarks
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Validate Resolution State
                |--------------------------------------------------------------------------
                */

                if (!$syncRequest->canBeResolved()) {
                    throw new LogicException(
                        'The synchronization request cannot be resolved in its current state.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Validate Local Synchronization Integrity
                |--------------------------------------------------------------------------
                */

                $this->ensureNotSynchronized(
                    $syncRequest,
                    $employee
                );

                /*
                |--------------------------------------------------------------------------
                | Confirm HRIS Source Staleness
                |--------------------------------------------------------------------------
                */

                $validation = $this->sourceValidationService
                    ->validate($syncRequest);

                if (($validation['valid'] ?? false) === true) {
                    return [
                        'success' => false,

                        'action' =>
                            'resolution_not_required',

                        'request_id' =>
                            $syncRequest->id,

                        'status' =>
                            $syncRequest->status,

                        'code' =>
                            'HRIS_SOURCE_STILL_VALID',

                        'message' =>
                            'The HRIS source remains valid. Resolution is not required.',
                    ];
                }

                $reason = $validation['reason'] ?? null;

                if (
                    ($validation['stale'] ?? false) !== true ||
                    !in_array(
                        $reason,
                        self::RESOLVABLE_REASONS,
                        true
                    )
                ) {
                    return [
                        'success' => false,

                        'action' =>
                            'resolution_blocked',

                        'request_id' =>
                            $syncRequest->id,

                        'status' =>
                            $syncRequest->status,

                        'code' =>
                            'HRIS_RESOLUTION_REQUIRES_INVESTIGATION',

                        'message' =>
                            'The request requires further investigation before resolution.',
                    ];
                }

                /*
                |--------------------------------------------------------------------------
                | Record Accounting Resolution
                |--------------------------------------------------------------------------
                |
                | Do not overwrite:
                |
                | - Original snapshots
                | - Source hash
                | - Review metadata
                | - Approval metadata
                | - Synchronization attempts
                | - Original remarks
                | - Original failure reason
                |
                */

                $syncRequest->forceFill([
                    'status' =>
                        HrisSyncRequest::STATUS_SUPERSEDED,

                    'resolved_by' =>
                        $resolver->getKey(),

                    'resolved_at' =>
                        now(),

                    'resolution_reason' =>
                        $reason,

                    'resolution_remarks' =>
                        $remarks,
                ]);

                if (!$syncRequest->saveOrFail()) {
                    throw new LogicException(
                        'The stale synchronization request could not be resolved.'
                    );
                }

                return $this->buildResponse(
                    $syncRequest,
                    'stale_approval_resolved'
                );
            },
            3
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Authorization
    |--------------------------------------------------------------------------
    */

    private function authorizeActor(
        User $actor
    ): void {
        if (
            !$actor->exists ||
            !$actor->isAccounting() ||
            !$actor->canAccessSystem() ||
            !$actor->hasPermission('hris.sync.view') ||
            !$actor->hasPermission('hris.sync.review') ||
            !$actor->hasPermission('hris.sync.approve')
        ) {
            throw new AuthorizationException(
                'You are not authorized to resolve stale HRIS approvals.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Remarks Validation
    |--------------------------------------------------------------------------
    */

    private function validateRemarks(
        string $remarks
    ): string {
        $remarks = trim($remarks);

        if (
            mb_strlen($remarks) < 5 ||
            mb_strlen($remarks) > 500
        ) {
            throw ValidationException::withMessages([
                'remarks' => [
                    'Resolution remarks must contain between 5 and 500 characters.',
                ],
            ]);
        }

        return $remarks;
    }

    /*
    |--------------------------------------------------------------------------
    | Synchronization Integrity
    |--------------------------------------------------------------------------
    */

    private function ensureNotSynchronized(
        HrisSyncRequest $syncRequest,
        ?Employee $employee
    ): void {
        if ($syncRequest->synced_at !== null) {
            throw new LogicException(
                'A synchronized request cannot be resolved.'
            );
        }

        /*
         * Validate synchronization attempt metadata.
         */

        if ($syncRequest->isApproved()) {
            if (
                (int) $syncRequest->sync_attempts !== 0 ||
                $syncRequest->last_sync_attempt_at !== null
            ) {
                throw new LogicException(
                    'The approved request contains unexpected synchronization attempts.'
                );
            }
        }

        if ($syncRequest->hasSyncFailed()) {
            if (
                (int) $syncRequest->sync_attempts < 1 ||
                $syncRequest->last_sync_attempt_at === null
            ) {
                throw new LogicException(
                    'The failed request contains inconsistent synchronization attempt metadata.'
                );
            }
        }

        /*
         * A committed appointment linked to this
         * request requires investigation.
         */

        $appointment = Appointment::query()
            ->where(
                'hris_sync_request_id',
                $syncRequest->id
            )
            ->lockForUpdate()
            ->first();

        if ($appointment !== null) {
            throw new LogicException(
                'A local appointment already exists for this synchronization request.'
            );
        }

        /*
         * New employee synchronization must not
         * have produced a committed employee.
         */

        if ($syncRequest->isNewEmployee()) {
            if (
                $employee !== null ||
                $syncRequest->employee_id !== null ||
                $syncRequest->previous_snapshot !== null
            ) {
                throw new LogicException(
                    'The new employee request contains unexpected local employee data.'
                );
            }

            return;
        }

        /*
         * Existing employee requests must retain
         * their original local employee ownership.
         */

        if (
            $employee === null ||
            $syncRequest->employee_id === null ||
            (int) $employee->id !==
            (int) $syncRequest->employee_id
        ) {
            throw new LogicException(
                'The local employee context is inconsistent.'
            );
        }

        /*
         * Verify that the local employee still
         * matches the previous approved snapshot.
         */

        $previousSnapshot = $syncRequest->previous_snapshot;

        if (
            !is_array($previousSnapshot) ||
            !is_array($previousSnapshot['employee'] ?? null)
        ) {
            throw new LogicException(
                'The previous employee snapshot is missing or invalid.'
            );
        }

        $previousEmployee = $previousSnapshot['employee'];

        if (
            ($previousEmployee['hris_employee_id'] ?? null)
            !== $syncRequest->hris_employee_id
        ) {
            throw new LogicException(
                'The previous employee snapshot ownership is inconsistent.'
            );
        }

        $hashService = app(HrisSourceHashService::class);

        $previousHash = $hashService->hashEmployee(
            $previousEmployee
        );

        if (
            !is_string($employee->hris_source_hash) ||
            !hash_equals(
                $employee->hris_source_hash,
                $previousHash
            )
        ) {
            throw new LogicException(
                'The local employee no longer matches the previous approved snapshot.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Idempotent Resolution
    |--------------------------------------------------------------------------
    */

    private function resolveExistingResolution(
        HrisSyncRequest $syncRequest,
        User $actor,
        string $remarks
    ): array {
        if (
            (int) $syncRequest->resolved_by !==
            (int) $actor->getKey()
        ) {
            throw new AuthorizationException(
                'The request was resolved by another Accounting user.'
            );
        }

        if ($syncRequest->resolution_remarks !== $remarks) {
            throw new LogicException(
                'The request has already been resolved with different remarks.'
            );
        }

        return $this->buildResponse(
            $syncRequest,
            'already_resolved'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Response Builder
    |--------------------------------------------------------------------------
    */

    private function buildResponse(
        HrisSyncRequest $syncRequest,
        string $action
    ): array {
        return [
            'success' => true,

            'action' => $action,

            'request_id' =>
                $syncRequest->id,

            'hris_employee_id' =>
                $syncRequest->hris_employee_id,

            'hris_appointment_id' =>
                $syncRequest->hris_appointment_id,

            'request_type' =>
                $syncRequest->request_type,

            'status' =>
                $syncRequest->status,

            'reviewed_by' =>
                $syncRequest->reviewed_by,

            'reviewed_at' =>
                $syncRequest->reviewed_at
                        ?->toIso8601String(),

            'approved_by' =>
                $syncRequest->approved_by,

            'approved_at' =>
                $syncRequest->approved_at
                        ?->toIso8601String(),

            'resolved_by' =>
                $syncRequest->resolved_by,

            'resolved_at' =>
                $syncRequest->resolved_at
                        ?->toIso8601String(),

            'resolution_reason' =>
                $syncRequest->resolution_reason,

            'resolution_remarks' =>
                $syncRequest->resolution_remarks,

            'replacement_request_id' =>
                $syncRequest->replacement_request_id,

            'sync_attempts' =>
                $syncRequest->sync_attempts,

            'requires_investigation' =>
                true,

            'message' => $action === 'already_resolved'
                ? 'The stale approval has already been resolved.'
                : 'The stale approval was resolved successfully.',
        ];
    }
}