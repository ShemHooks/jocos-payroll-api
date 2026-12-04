<?php

namespace App\Services\Hris;

use App\Models\Appointment;
use App\Models\Employee;
use App\Models\HrisSyncRequest;
use InvalidArgumentException;
use LogicException;

class HrisPreviousSnapshotService
{
    public function __construct(
        private readonly HrisSourceHashService $hashService,
    ) {
    }

    /**
     * Resolve the previously synchronized employee
     * snapshot matching the approved local hash.
     */
    public function resolveEmployee(
        Employee $employee
    ): ?array {
        $this->validateEmployee($employee);

        $approvedHash = $employee->hris_source_hash;

        if (
            !is_string($approvedHash) ||
            !$this->hashService->isValidHash($approvedHash)
        ) {
            throw new LogicException(
                'The local employee has an invalid source hash.'
            );
        }

        $requests = HrisSyncRequest::query()
            ->where(
                'hris_employee_id',
                $employee->hris_employee_id
            )
            ->where('employee_id', $employee->id)
            ->where('status', 'synced')
            ->orderByDesc('synced_at')
            ->orderByDesc('id')
            ->cursor();

        foreach ($requests as $request) {
            $combined = $request->source_snapshot;

            if (!is_array($combined)) {
                throw new LogicException(
                    'Invalid synchronized source snapshot.'
                );
            }

            $this->validateCombinedSnapshot(
                $combined,
                $request
            );

            $snapshot = $combined['employee'];

            $snapshotHash = $this->hashService
                ->hashEmployee($snapshot);

            if (
                !$this->hashService->matches(
                    $approvedHash,
                    $snapshotHash
                )
            ) {
                continue;
            }

            return $snapshot;
        }

        return null;
    }

    /**
     * Resolve a specific approved or historical
     * local appointment snapshot.
     */
    public function resolveAppointment(
        Appointment $approval
    ): array {
        if (
            !in_array($approval->status, [
                Appointment::STATUS_APPROVED,
                Appointment::STATUS_SUPERSEDED,
            ], true)
        ) {
            throw new LogicException(
                'The appointment is not a valid '
                . 'approved historical baseline.'
            );
        }

        $snapshot = $approval->approved_snapshot;

        if (!is_array($snapshot)) {
            throw new LogicException(
                'Approved appointment snapshot is invalid.'
            );
        }

        if (
            ($snapshot['hris_appointment_id'] ?? null)
            !== (int) $approval->hris_appointment_id
        ) {
            throw new LogicException(
                'Approved appointment identifier mismatch.'
            );
        }

        $employee = $approval->employee;

        if ($employee === null) {
            throw new LogicException(
                'Approved appointment has no local employee.'
            );
        }

        if (
            (int) $employee->id !==
            (int) $approval->employee_id
        ) {
            throw new LogicException(
                'Local appointment ownership mismatch.'
            );
        }

        if (
            ($snapshot['hris_employee_id'] ?? null)
            !== (int) $employee->hris_employee_id
        ) {
            throw new LogicException(
                'Approved appointment employee mismatch.'
            );
        }

        $snapshotHash = $this->hashService
            ->hashAppointment($snapshot);

        if (
            !$this->hashService->matches(
                (string) $approval->source_hash,
                $snapshotHash
            )
        ) {
            throw new LogicException(
                'Approved appointment snapshot hash mismatch.'
            );
        }

        return $snapshot;
    }

    /**
     * Resolve an appointment using its local version ID.
     *
     * Historical superseded appointments remain
     * available for snapshot resolution.
     */
    public function resolveAppointmentById(
        Employee $employee,
        int $approvalId
    ): array {
        $this->validateEmployee($employee);

        if ($approvalId < 1) {
            throw new InvalidArgumentException(
                'Invalid appointment approval identifier.'
            );
        }

        $approval = Appointment::query()
            ->whereKey($approvalId)
            ->where('employee_id', $employee->id)
            ->with('employee')
            ->first();

        if ($approval === null) {
            throw new LogicException(
                'Appointment version was not found '
                . 'for the specified employee.'
            );
        }

        return $this->resolveAppointment($approval);
    }

    /**
     * Resolve the previous employee and appointment
     * snapshots for a synchronization request.
     */
    public function resolveCombined(
        ?Employee $employee,
        ?int $approvalId = null
    ): ?array {
        if ($employee === null) {
            if ($approvalId !== null) {
                throw new InvalidArgumentException(
                    'An appointment approval requires '
                    . 'a registered employee.'
                );
            }

            return null;
        }

        $employeeSnapshot = $this->resolveEmployee(
            $employee
        );

        $appointmentSnapshot = $approvalId !== null
            ? $this->resolveAppointmentById(
                $employee,
                $approvalId
            )
            : null;

        return [
            'schema_version' =>
                HrisSnapshotService::SCHEMA_VERSION,

            'employee' => $employeeSnapshot,

            'appointment' => $appointmentSnapshot,
        ];
    }

    /**
     * Resolve historical context for employee detection.
     */
    public function resolveForEmployeeDetection(
        array $detection
    ): ?array {
        $employee = $this->findDetectionEmployee(
            $detection
        );

        if ($employee === null) {
            return null;
        }

        $this->validateDetectionHash(
            $detection['previous_hash'] ?? null,
            $employee->hris_source_hash
        );

        return $this->resolveEmployee($employee);
    }

    /**
     * Resolve historical context for appointment detection.
     *
     * The approved baseline may be scheduled or active.
     * Payroll activation is not required.
     */
    public function resolveForAppointmentDetection(
        array $detection
    ): ?array {
        $employee = $this->findDetectionEmployee(
            $detection
        );

        $approvalId = $detection['approval_id'] ?? null;

        if ($approvalId !== null) {
            if (!is_int($approvalId) || $approvalId < 1) {
                throw new InvalidArgumentException(
                    'Invalid detection approval identifier.'
                );
            }

            if ($employee === null) {
                throw new LogicException(
                    'Detection approval has no local employee.'
                );
            }

            $baselines = Appointment::query()
                ->where('employee_id', $employee->id)
                ->approvedBaseline()
                ->with('employee')
                ->get();

            if ($baselines->count() > 1) {
                throw new LogicException(
                    'Multiple approved appointment baselines '
                    . 'exist for the employee.'
                );
            }

            $approval = $baselines->first();

            if (
                $approval === null ||
                (int) $approval->id !== $approvalId
            ) {
                throw new LogicException(
                    'The previous appointment is no longer '
                    . 'the approved detection baseline. '
                    . 'Run detection again.'
                );
            }

            $this->validateDetectionHash(
                $detection['previous_hash'] ?? null,
                $approval->source_hash
            );

            return [
                'schema_version' =>
                    HrisSnapshotService::SCHEMA_VERSION,

                'employee' =>
                    $this->resolveEmployee($employee),

                'appointment' =>
                    $this->resolveAppointment($approval),
            ];
        }

        /*
         * A baseline may have been approved after
         * the original detection result was generated.
         */
        if (
            $employee !== null &&
            $employee->approvedBaselineAppointments()->exists()
        ) {
            throw new LogicException(
                'An appointment baseline was approved '
                . 'after detection. Run detection again.'
            );
        }

        return $this->resolveCombined($employee);
    }

    /**
     * Retrieve and validate the local employee
     * referenced by a detection result.
     */
    private function findDetectionEmployee(
        array $detection
    ): ?Employee {
        $employeeId = $detection['employee_id'] ?? null;

        $hrisEmployeeId =
            $detection['hris_employee_id'] ?? null;

        if (
            !is_int($hrisEmployeeId) ||
            $hrisEmployeeId < 1
        ) {
            throw new InvalidArgumentException(
                'Invalid detection HRIS employee identifier.'
            );
        }

        if (
            $employeeId !== null &&
            (!is_int($employeeId) || $employeeId < 1)
        ) {
            throw new InvalidArgumentException(
                'Invalid detection employee identifier.'
            );
        }

        $employee = Employee::query()
            ->where('hris_employee_id', $hrisEmployeeId)
            ->first();

        if ($employeeId === null) {
            if ($employee !== null) {
                throw new LogicException(
                    'The employee was registered after detection.'
                );
            }

            return null;
        }

        if (
            $employee === null ||
            (int) $employee->id !== $employeeId
        ) {
            throw new LogicException(
                'The detected employee context has changed.'
            );
        }

        return $employee;
    }

    /**
     * Validate a successfully synchronized source snapshot.
     */
    private function validateCombinedSnapshot(
        array $snapshot,
        HrisSyncRequest $request
    ): void {
        $sourceHash = $this->hashService
            ->hashCombined($snapshot);

        if (
            !$this->hashService->matches(
                (string) $request->source_hash,
                $sourceHash
            )
        ) {
            throw new LogicException(
                'Synchronized source snapshot hash mismatch.'
            );
        }

        if (
            $snapshot['employee']['hris_employee_id']
            !== (int) $request->hris_employee_id
        ) {
            throw new LogicException(
                'Synchronized employee identifier mismatch.'
            );
        }

        $appointmentId =
            $snapshot['appointment']['hris_appointment_id']
            ?? null;

        if (
            $appointmentId !==
            $request->hris_appointment_id
        ) {
            throw new LogicException(
                'Synchronized appointment identifier mismatch.'
            );
        }
    }

    /**
     * Ensure detection still references the same
     * approved source baseline.
     */
    private function validateDetectionHash(
        mixed $detectedHash,
        mixed $approvedHash
    ): void {
        if (
            !is_string($detectedHash) ||
            !is_string($approvedHash) ||
            !$this->hashService->matches(
                $detectedHash,
                $approvedHash
            )
        ) {
            throw new LogicException(
                'The approved baseline has changed. '
                . 'Run detection again.'
            );
        }
    }

    /**
     * Validate a registered local employee.
     */
    private function validateEmployee(
        Employee $employee
    ): void {
        if (
            !$employee->exists ||
            (int) $employee->id < 1 ||
            (int) $employee->hris_employee_id < 1
        ) {
            throw new InvalidArgumentException(
                'A registered payroll employee is required.'
            );
        }
    }
}