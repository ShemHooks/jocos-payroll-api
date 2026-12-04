<?php

namespace App\Services\Hris;

use App\Models\Appointment;
use App\Models\Employee;
use App\Models\HrisSyncRequest;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class HrisSyncRequestService
{
    private const ALLOWED_REQUEST_TYPES = [
        'new_employee',
        'employee_update',
        'new_appointment',
        'contract_renewal',
        'salary_adjustment',
        'promotion',
        'transfer',
        'appointment_update',
        'separation',
        'status_change',
    ];

    public function __construct(
        private readonly HrisSourceHashService $hashService,
        private readonly HrisDeduplicationService $deduplicationService,
    ) {
    }

    /**
     * Create or retrieve a synchronization request.
     *
     * This method does not register employees,
     * approve appointments, activate appointments,
     * or modify HRIS records.
     */
    public function createPending(
        string $requestType,
        array $sourceSnapshot,
        ?array $previousSnapshot = null,
        ?int $employeeId = null,
        ?int $previousApprovalId = null,
    ): HrisSyncRequest {
        $this->validateRequestType($requestType);

        $sourceHash = $this->hashService
            ->hashCombined($sourceSnapshot);

        $hrisEmployeeId = $sourceSnapshot['employee']
        ['hris_employee_id'] ?? null;

        $hrisAppointmentId = $sourceSnapshot['appointment']
        ['hris_appointment_id'] ?? null;

        if (!is_int($hrisEmployeeId) || $hrisEmployeeId < 1) {
            throw new InvalidArgumentException(
                'Invalid HRIS employee identifier.'
            );
        }

        if (
            $sourceSnapshot['appointment'] !== null &&
            (
                !is_int($hrisAppointmentId) ||
                $hrisAppointmentId < 1
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid HRIS appointment identifier.'
            );
        }

        return DB::connection('mariadb')->transaction(
            function () use ($requestType, $sourceSnapshot, $previousSnapshot, $employeeId, $previousApprovalId, $sourceHash, $hrisEmployeeId, $hrisAppointmentId) {
                $employee = Employee::query()
                    ->where(
                        'hris_employee_id',
                        $hrisEmployeeId
                    )
                    ->lockForUpdate()
                    ->first();

                $this->validateEmployee(
                    $employee,
                    $employeeId,
                    $requestType
                );

                $previousApproval = $this->resolveApproval(
                    $employee,
                    $previousApprovalId,
                    $hrisAppointmentId !== null
                );

                $this->validatePreviousSnapshot(
                    $previousSnapshot,
                    $employee,
                    $previousApproval
                );

                $previousSyncRequestId =
                    $this->resolvePreviousSyncRequestId(
                        $hrisEmployeeId
                    );

                while (true) {
                    $deduplicationKey =
                        $this->deduplicationService->generate(
                            hrisEmployeeId: $hrisEmployeeId,

                            hrisAppointmentId: $hrisAppointmentId,

                            sourceHash: $sourceHash,

                            previousEmployeeHash:
                            $employee?->hris_source_hash,

                            previousApprovalId:
                            $previousApproval?->id,

                            previousAppointmentHash:
                            $previousApproval?->source_hash,

                            previousSyncRequestId:
                            $previousSyncRequestId,
                        );

                    $request = $this->persist(
                        requestType: $requestType,

                        hrisEmployeeId: $hrisEmployeeId,

                        hrisAppointmentId: $hrisAppointmentId,

                        employeeId: $employee?->id,

                        sourceSnapshot: $sourceSnapshot,

                        previousSnapshot: $previousSnapshot,

                        sourceHash: $sourceHash,

                        deduplicationKey: $deduplicationKey,
                    );

                    // Preserve the creation indicator before
                    // retrieving the locked database record.
    
                    $wasRecentlyCreated =
                        $request->wasRecentlyCreated;

                    $request = HrisSyncRequest::query()
                        ->whereKey($request->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $request->wasRecentlyCreated =
                        $wasRecentlyCreated;

                    if ($request->status !== 'superseded') {
                        return $request;
                    }

                    // Advance the event identity without
                    // modifying the superseded request.
    
                    $previousSyncRequestId = (int) $request->id;
                }
            },
            3
        );
    }

    /**
     * Persist a request using its unique event identity.
     *
     * createOrFirst handles competing inserts through
     * the database unique constraint.
     */
    private function persist(
        string $requestType,
        int $hrisEmployeeId,
        ?int $hrisAppointmentId,
        ?int $employeeId,
        array $sourceSnapshot,
        ?array $previousSnapshot,
        string $sourceHash,
        string $deduplicationKey,
    ): HrisSyncRequest {
        $request = HrisSyncRequest::unguarded(
            fn() => HrisSyncRequest::query()->createOrFirst(
                [
                    'deduplication_key' => $deduplicationKey,
                ],
                [
                    'hris_employee_id' => $hrisEmployeeId,

                    'hris_appointment_id' =>
                        $hrisAppointmentId,

                    'employee_id' => $employeeId,

                    'request_type' => $requestType,

                    'status' => 'pending',

                    'previous_snapshot' =>
                        $previousSnapshot,

                    'source_snapshot' =>
                        $sourceSnapshot,

                    'source_hash' => $sourceHash,

                    'detected_at' => now(),

                    'sync_attempts' => 0,
                ]
            )
        );

        if (
            (int) $request->hris_employee_id !==
            $hrisEmployeeId ||

            $request->hris_appointment_id !==
            $hrisAppointmentId ||

            $request->employee_id !==
            $employeeId ||

            !$this->hashService->matches(
                $request->source_hash,
                $sourceHash
            )
        ) {
            throw new LogicException(
                'Synchronization event identity mismatch.'
            );
        }

        return $request;
    }

    /**
     * Resolve the last successfully synchronized event.
     *
     * Pending requests must not become event baselines.
     */
    private function resolvePreviousSyncRequestId(
        int $hrisEmployeeId
    ): ?int {
        $id = HrisSyncRequest::query()
            ->where('hris_employee_id', $hrisEmployeeId)
            ->where('status', 'synced')
            ->orderByDesc('synced_at')
            ->orderByDesc('id')
            ->value('id');

        return $id !== null
            ? (int) $id
            : null;
    }

    /**
     * Resolve and validate the latest approved
     * local appointment baseline.
     *
     * An approved baseline may be scheduled or active.
     * Payroll activation is not required.
     */
    private function resolveApproval(
        ?Employee $employee,
        ?int $previousApprovalId,
        bool $appointmentContext
    ): ?Appointment {
        if (
            $previousApprovalId !== null &&
            $previousApprovalId < 1
        ) {
            throw new InvalidArgumentException(
                'Invalid previous appointment identifier.'
            );
        }

        if ($employee === null) {
            if ($previousApprovalId !== null) {
                throw new InvalidArgumentException(
                    'An appointment approval requires '
                    . 'a registered payroll employee.'
                );
            }

            return null;
        }

        /*
         * Employee-only requests do not require
         * an appointment baseline.
         */
        if (
            !$appointmentContext &&
            $previousApprovalId === null
        ) {
            return null;
        }

        $baselines = Appointment::query()
            ->where('employee_id', $employee->id)
            ->approvedBaseline()
            ->lockForUpdate()
            ->get();

        if ($baselines->count() > 1) {
            throw new LogicException(
                'Multiple approved appointment baselines '
                . 'exist for the employee.'
            );
        }

        $approval = $baselines->first();

        /*
         * No previous appointment was detected.
         * Reject the request if an appointment baseline
         * has subsequently been approved.
         */
        if ($previousApprovalId === null) {
            if ($approval !== null) {
                throw new LogicException(
                    'An appointment baseline was approved '
                    . 'after detection. Run detection again.'
                );
            }

            return null;
        }

        if (
            $approval === null ||
            (int) $approval->id !== $previousApprovalId
        ) {
            throw new LogicException(
                'The previous appointment is no longer '
                . 'the approved detection baseline. '
                . 'Run detection again.'
            );
        }

        if (!$approval->isApprovedBaseline()) {
            throw new LogicException(
                'Invalid approved appointment baseline.'
            );
        }

        if (
            !is_string($approval->source_hash) ||
            !$this->hashService->isValidHash(
                $approval->source_hash
            )
        ) {
            throw new LogicException(
                'The approved appointment has '
                . 'an invalid source hash.'
            );
        }

        return $approval;
    }

    /**
     * Ensure that the historical snapshot still matches
     * the approved local employee and appointment.
     *
     * This prevents stale detection results from being
     * persisted using a newer local baseline.
     */
    private function validatePreviousSnapshot(
        ?array $previousSnapshot,
        ?Employee $employee,
        ?Appointment $approval
    ): void {
        if ($employee === null) {
            if ($previousSnapshot !== null) {
                throw new LogicException(
                    'An unregistered employee cannot have '
                    . 'a previous approved snapshot.'
                );
            }

            return;
        }

        if ($previousSnapshot === null) {
            throw new LogicException(
                'A registered employee requires '
                . 'a previous approved snapshot.'
            );
        }

        if (
            ($previousSnapshot['schema_version'] ?? null)
            !== HrisSnapshotService::SCHEMA_VERSION
        ) {
            throw new LogicException(
                'Invalid previous snapshot schema version.'
            );
        }

        $employeeSnapshot =
            $previousSnapshot['employee'] ?? null;

        if (!is_array($employeeSnapshot)) {
            throw new LogicException(
                'Previous employee snapshot is unavailable.'
            );
        }

        if (
            ($employeeSnapshot['hris_employee_id'] ?? null)
            !== (int) $employee->hris_employee_id
        ) {
            throw new LogicException(
                'Previous employee snapshot identifier mismatch.'
            );
        }

        $employeeHash = $this->hashService
            ->hashEmployee($employeeSnapshot);

        if (
            !is_string($employee->hris_source_hash) ||
            !$this->hashService->matches(
                $employee->hris_source_hash,
                $employeeHash
            )
        ) {
            throw new LogicException(
                'The approved employee baseline has changed. '
                . 'Run detection again.'
            );
        }

        $appointmentSnapshot =
            $previousSnapshot['appointment'] ?? null;

        if ($approval === null) {
            if ($appointmentSnapshot !== null) {
                throw new LogicException(
                    'Previous appointment snapshot has '
                    . 'no approved local baseline.'
                );
            }

            return;
        }

        if (!is_array($appointmentSnapshot)) {
            throw new LogicException(
                'Previous appointment snapshot is unavailable.'
            );
        }

        if (
            ($appointmentSnapshot['hris_appointment_id'] ?? null)
            !== (int) $approval->hris_appointment_id
        ) {
            throw new LogicException(
                'Previous appointment identifier mismatch.'
            );
        }

        if (
            ($appointmentSnapshot['hris_employee_id'] ?? null)
            !== (int) $employee->hris_employee_id
        ) {
            throw new LogicException(
                'Previous appointment employee mismatch.'
            );
        }

        $appointmentHash = $this->hashService
            ->hashAppointment($appointmentSnapshot);

        if (
            !$this->hashService->matches(
                $approval->source_hash,
                $appointmentHash
            )
        ) {
            throw new LogicException(
                'The approved appointment baseline has changed. '
                . 'Run detection again.'
            );
        }
    }

    /**
     * Validate the local employee context.
     */
    private function validateEmployee(
        ?Employee $employee,
        ?int $expectedEmployeeId,
        string $requestType
    ): void {
        if (
            $expectedEmployeeId !== null &&
            $expectedEmployeeId < 1
        ) {
            throw new InvalidArgumentException(
                'Invalid local employee identifier.'
            );
        }

        if (
            $expectedEmployeeId !== null &&
            (
                $employee === null ||
                (int) $employee->id !== $expectedEmployeeId
            )
        ) {
            throw new LogicException(
                'The local employee context has changed.'
            );
        }

        if (
            $requestType === 'new_employee' &&
            $employee !== null
        ) {
            throw new LogicException(
                'Employee is already registered in Payroll.'
            );
        }

        if (
            $requestType !== 'new_employee' &&
            $employee === null
        ) {
            throw new LogicException(
                'Unregistered employees require '
                . 'an onboarding request first.'
            );
        }

        if (
            $requestType !== 'new_employee' &&
            $expectedEmployeeId === null
        ) {
            throw new LogicException(
                'An existing employee request requires '
                . 'the detected local employee identifier.'
            );
        }
    }

    /**
     * Validate the synchronization request type.
     */
    private function validateRequestType(
        string $requestType
    ): void {
        if (
            !in_array(
                $requestType,
                self::ALLOWED_REQUEST_TYPES,
                true
            )
        ) {
            throw new InvalidArgumentException(
                'Unsupported synchronization request type.'
            );
        }
    }
}