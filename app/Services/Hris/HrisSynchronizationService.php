<?php

namespace App\Services\Hris;

use App\Models\Appointment;
use App\Models\Employee;
use App\Models\HrisSyncRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Throwable;

class HrisSynchronizationService
{
    public function __construct(
        private readonly HrisSynchronizationValidationService $validationService,
        private readonly HrisEmployeeSynchronizationService $employeeService,
        private readonly HrisAppointmentSynchronizationService $appointmentService,
        private readonly HrisSourceValidationService $sourceValidationService,
    ) {
    }

    /**
     * Execute an approved synchronization request.
     */
    public function synchronize(
        int $requestId,
        User $actor
    ): array {
        return $this->process(
            $requestId,
            $actor,
            false
        );
    }

    /**
     * Retry a previously failed synchronization request.
     */
    public function retry(
        int $requestId,
        User $actor
    ): array {
        return $this->process(
            $requestId,
            $actor,
            true
        );
    }

    /**
     * Shared synchronization workflow.
     */
    private function process(
        int $requestId,
        User $actor,
        bool $retry
    ): array {
        if ($requestId < 1) {
            throw new InvalidArgumentException(
                'Invalid synchronization request identifier.'
            );
        }

        $this->authorizeActor($actor, $retry);

        $connection = DB::connection('mariadb');

        /*
         * This service owns the transaction boundary.
         * Failure recording requires the original
         * transaction to be fully rolled back.
         */
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException(
                'Synchronization cannot run inside '
                . 'an existing database transaction.'
            );
        }

        $attemptContext = null;

        try {
            return $connection->transaction(
                function () use ($requestId, $actor, $retry, &$attemptContext) {
                    $attemptContext = null;

                    $context = HrisSyncRequest::query()
                        ->findOrFail($requestId);

                    Employee::query()
                        ->where(
                            'hris_employee_id',
                            $context->hris_employee_id
                        )
                        ->lockForUpdate()
                        ->first();

                    $request = HrisSyncRequest::query()
                        ->whereKey($requestId)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if (
                        (int) $request->hris_employee_id !==
                        (int) $context->hris_employee_id
                    ) {
                        throw new LogicException(
                            'Synchronization employee context changed.'
                        );
                    }

                    $currentActor = User::query()
                        ->findOrFail($actor->id);

                    $this->authorizeActor(
                        $currentActor,
                        $retry
                    );

                    if ($retry) {
                        if (!$request->canBeRetried()) {
                            throw new LogicException(
                                'The request is not eligible for retry.'
                            );
                        }
                    } else {
                        if ($request->status === 'synced') {
                            return $this->resolveCompletedRequest(
                                $request
                            );
                        }

                        if (!$request->canBeSynchronized()) {
                            throw new LogicException(
                                'The request is not eligible '
                                . 'for synchronization.'
                            );
                        }
                    }

                    $this->ensureNoConflictingRequests(
                        $request
                    );

                    /*
                     * Capture the original state before
                     * attempting synchronization.
                     */
                    $attemptContext = [
                        'request_id' => $request->id,

                        'hris_employee_id' =>
                            $request->hris_employee_id,

                        'status' => $request->status,

                        'sync_attempts' =>
                            (int) $request->sync_attempts,

                        'source_hash' =>
                            $request->source_hash,

                        'approved_by' =>
                            $request->approved_by,

                        'approved_at' =>
                            $request->approved_at
                                    ?->toIso8601String(),

                        'updated_at' =>
                            $request->updated_at
                                    ?->toIso8601String(),
                    ];

                    /*
                     * Retry uses the same approved snapshot.
                     * Temporarily restore approved status
                     * inside the transaction for validation.
                     */
                    if ($retry) {
                        $request->status = 'approved';
                    }

                    $validation = $this->validationService
                        ->validateForSynchronization(
                            $request
                        );

                    if (!$validation['valid']) {
                        $request->status = 'sync_failed';

                        $request->sync_attempts =
                            $attemptContext['sync_attempts'] + 1;

                        $request->last_sync_attempt_at = now();

                        $request->failure_reason =
                            'SYNCHRONIZATION_VALIDATION_FAILED';

                        $request->save();

                        return [
                            'success' => false,

                            'action' => 'validation_failed',

                            'request_id' => $request->id,

                            'status' => $request->status,

                            'employee_id' =>
                                $request->employee_id,

                            'appointment_id' => null,

                            'sync_attempts' =>
                                $request->sync_attempts,

                            'issues' => $validation['issues'],
                        ];
                    }

                    /*
                     * Start synchronization.
                     */
                    $request->status = 'synchronizing';

                    $request->sync_attempts =
                        $attemptContext['sync_attempts'] + 1;

                    $request->last_sync_attempt_at = now();

                    $request->failure_reason = null;

                    $request->save();

                    /*
                     * Synchronize employee.
                     */
                    $employee = $this->employeeService
                        ->synchronize($request);

                    /*
                     * Synchronize approved appointment.
                     * Appointment activation remains separate.
                     */
                    $appointment = $this->appointmentService
                        ->synchronize(
                            $request,
                            $employee
                        );

                    /*
                     * Revalidate the HRIS source immediately
                     * before completing synchronization.
                     */
                    $sourceValidation =
                        $this->sourceValidationService
                            ->validate($request);

                    if (!$sourceValidation['valid']) {
                        throw new LogicException(
                            'HRIS source changed during synchronization.'
                        );
                    }

                    /*
                     * Complete synchronization.
                     */
                    $request->employee_id = $employee->id;

                    $request->status = 'synced';

                    $request->synced_at = now();

                    $request->failure_reason = null;

                    $request->save();

                    return $this->buildSuccessResponse(
                        $request,
                        $employee,
                        $appointment,
                        $retry
                        ? 'retry_synchronized'
                        : 'synchronized'
                    );
                },
                3
            );
        } catch (Throwable $exception) {
            /*
             * Never record authorization failures,
             * invalid request states, or request conflicts
             * as synchronization attempts.
             */
            if ($attemptContext === null) {
                throw $exception;
            }

            report($exception);

            /*
             * Failure recording must occur only after
             * the original transaction has rolled back.
             */
            if ($connection->transactionLevel() !== 0) {
                throw $exception;
            }

            try {
                $failure = $this->recordFailure(
                    $attemptContext
                );
            } catch (Throwable $recordingException) {
                report($recordingException);

                /*
                 * The database may be unavailable.
                 * Do not claim that failure was recorded.
                 */
                throw $exception;
            }

            if ($failure === null) {
                /*
                 * Another process changed the request.
                 * Never overwrite its newer state.
                 */
                throw $exception;
            }

            return $failure;
        }
    }

    /**
     * Persist failure metadata after rollback.
     */
    private function recordFailure(
        array $context
    ): ?array {
        return DB::connection('mariadb')->transaction(
            function () use ($context) {
                Employee::query()
                    ->where(
                        'hris_employee_id',
                        $context['hris_employee_id']
                    )
                    ->lockForUpdate()
                    ->first();

                $request = HrisSyncRequest::query()
                    ->whereKey($context['request_id'])
                    ->lockForUpdate()
                    ->first();

                if ($request === null) {
                    return null;
                }

                /*
                 * Compare the original state before
                 * recording failure metadata.
                 */
                if (
                    (int) $request->hris_employee_id !==
                    (int) $context['hris_employee_id'] ||

                    $request->status !==
                    $context['status'] ||

                    (int) $request->sync_attempts !==
                    $context['sync_attempts'] ||

                    $request->source_hash !==
                    $context['source_hash'] ||

                    (int) $request->approved_by !==
                    (int) $context['approved_by'] ||

                    $request->approved_at
                            ?->toIso8601String() !==
                    $context['approved_at'] ||

                    $request->updated_at
                            ?->toIso8601String() !==
                    $context['updated_at']
                ) {
                    return null;
                }

                $request->status = 'sync_failed';

                $request->sync_attempts =
                    $context['sync_attempts'] + 1;

                $request->last_sync_attempt_at = now();

                /*
                 * Do not store raw SQL errors, credentials,
                 * employee information, or stack traces.
                 */
                $request->failure_reason =
                    'SYNCHRONIZATION_EXECUTION_FAILED';

                $request->save();

                return [
                    'success' => false,

                    'action' => 'synchronization_failed',

                    'request_id' => $request->id,

                    'status' => $request->status,

                    'employee_id' =>
                        $request->employee_id,

                    'appointment_id' => null,

                    'sync_attempts' =>
                        $request->sync_attempts,

                    'retry_available' =>
                        $request->canBeRetried(),

                    'message' =>
                        'Synchronization failed. '
                        . 'Employee and appointment changes '
                        . 'were rolled back.',
                ];
            },
            3
        );
    }

    /**
     * Enforce Accounting permissions.
     */
    private function authorizeActor(
        User $actor,
        bool $retry
    ): void {
        $permission = $retry
            ? 'hris.sync.retry'
            : 'hris.sync.execute';

        if (
            !$actor->exists ||
            !$actor->isAccounting() ||
            !$actor->canAccessSystem() ||
            !$actor->hasPermission($permission)
        ) {
            throw new AuthorizationException(
                'You are not authorized to perform '
                . 'this synchronization operation.'
            );
        }
    }

    /**
     * Prevent conflicting unresolved requests.
     */
    private function ensureNoConflictingRequests(
        HrisSyncRequest $request
    ): void {
        $conflicts = HrisSyncRequest::query()
            ->where(
                'hris_employee_id',
                $request->hris_employee_id
            )
            ->where('id', '!=', $request->id)
            ->whereIn('status', [
                'pending',
                'under_review',
                'returned',
                'approved',
                'synchronizing',
                'sync_failed',
            ])
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'status']);

        if ($conflicts->isNotEmpty()) {
            throw new LogicException(
                'Conflicting synchronization requests exist. '
                . 'Accounting investigation is required.'
            );
        }
    }

    /**
     * Resolve an already synchronized request.
     */
    private function resolveCompletedRequest(
        HrisSyncRequest $request
    ): array {
        if (
            $request->employee_id === null ||
            $request->synced_at === null
        ) {
            throw new LogicException(
                'Completed synchronization metadata is inconsistent.'
            );
        }

        $employee = Employee::query()
            ->whereKey($request->employee_id)
            ->firstOrFail();

        if (
            (int) $employee->hris_employee_id !==
            (int) $request->hris_employee_id
        ) {
            throw new LogicException(
                'Completed synchronization employee mismatch.'
            );
        }

        $appointment = Appointment::query()
            ->where(
                'hris_sync_request_id',
                $request->id
            )
            ->first();

        if (
            $appointment !== null &&
            (int) $appointment->employee_id !==
            (int) $employee->id
        ) {
            throw new LogicException(
                'Completed synchronization appointment mismatch.'
            );
        }

        return $this->buildSuccessResponse(
            $request,
            $employee,
            $appointment,
            'already_synchronized'
        );
    }

    /**
     * Build a consistent successful response.
     */
    private function buildSuccessResponse(
        HrisSyncRequest $request,
        Employee $employee,
        ?Appointment $appointment,
        string $action
    ): array {
        return [
            'success' => true,

            'action' => $action,

            'request_id' => $request->id,

            'request_type' => $request->request_type,

            'status' => $request->status,

            'employee_id' => $employee->id,

            'appointment_id' => $appointment?->id,

            'appointment_version' =>
                $appointment?->version,

            'appointment_activation_status' =>
                $appointment?->activation_status,

            'appointment_created' =>
                $action !== 'already_synchronized' &&
                ($appointment?->wasRecentlyCreated ?? false),

            'payroll_status' =>
                $employee->payroll_status,

            'sync_attempts' =>
                $request->sync_attempts,

            'synced_at' =>
                $request->synced_at
                        ?->toIso8601String(),
        ];
    }
}