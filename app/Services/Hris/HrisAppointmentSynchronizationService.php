<?php

namespace App\Services\Hris;

use App\Models\Appointment;
use App\Models\Employee;
use App\Models\HrisSyncRequest;
use Illuminate\Support\Facades\DB;
use LogicException;

class HrisAppointmentSynchronizationService
{
    private const APPOINTMENT_REQUIRED_TYPES = [
        'new_employee',
        'new_appointment',
        'contract_renewal',
        'salary_adjustment',
        'promotion',
        'transfer',
        'appointment_update',
    ];

    public function __construct(
        private readonly HrisSourceHashService $hashService,
    ) {
    }

    /**
     * Synchronize an approved HRIS appointment.
     *
     * This service creates approved appointment versions
     * but does not activate them for payroll.
     */
    public function synchronize(
        HrisSyncRequest $request,
        Employee $employee
    ): ?Appointment {
        $this->ensureTransaction();

        $this->ensureApprovedRequest($request);

        $employee = $this->resolveEmployee(
            $request,
            $employee
        );

        $snapshot = $request->source_snapshot;

        if (!is_array($snapshot)) {
            throw new LogicException(
                'Invalid synchronization source snapshot.'
            );
        }

        $combinedHash = $this->hashService
            ->hashCombined($snapshot);

        if (
            !$this->hashService->matches(
                $request->source_hash,
                $combinedHash
            )
        ) {
            throw new LogicException(
                'Synchronization source hash mismatch.'
            );
        }

        $employeeSnapshot =
            $snapshot['employee'] ?? null;

        if (
            !is_array($employeeSnapshot) ||
            ($employeeSnapshot['hris_employee_id'] ?? null)
            !== (int) $employee->hris_employee_id
        ) {
            throw new LogicException(
                'Employee snapshot identifier mismatch.'
            );
        }

        /*
         * Employee synchronization must have completed
         * successfully within the current transaction.
         */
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
                'The employee must be synchronized first.'
            );
        }

        $appointmentSnapshot =
            $snapshot['appointment'] ?? null;

        if ($appointmentSnapshot === null) {
            $this->validateEmployeeOnlyRequest(
                $request
            );

            return null;
        }

        if (!is_array($appointmentSnapshot)) {
            throw new LogicException(
                'Invalid appointment source snapshot.'
            );
        }

        $this->validateAppointmentContext(
            $request,
            $employee,
            $appointmentSnapshot
        );

        $appointmentHash = $this->hashService
            ->hashAppointment($appointmentSnapshot);

        /*
         * Prevent the same synchronization request
         * from creating multiple appointment versions.
         */
        $existing = Appointment::query()
            ->where(
                'hris_sync_request_id',
                $request->id
            )
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            $this->validateExistingAppointment(
                $existing,
                $employee,
                $appointmentSnapshot,
                $appointmentHash
            );

            return $existing;
        }

        /*
         * Resolve the latest approved appointment,
         * regardless of its payroll activation state.
         */
        $previousAppointment =
            $this->resolveApprovedBaseline(
                $employee
            );

        $this->validatePreviousBaseline(
            $request,
            $previousAppointment
        );

        /*
         * Do not create unnecessary appointment versions
         * when the approved appointment has not changed.
         */
        if (
            $previousAppointment !== null &&
            (int) $previousAppointment->hris_appointment_id
            === $appointmentSnapshot['hris_appointment_id'] &&
            $previousAppointment->matchesSourceHash(
                $appointmentHash
            )
        ) {
            return $previousAppointment;
        }

        $version = $this->resolveNextVersion(
            $employee,
            $appointmentSnapshot['hris_appointment_id']
        );

        /*
         * Supersede the previous approval without
         * automatically ending an active payroll appointment.
         */
        if ($previousAppointment !== null) {
            $this->supersedePreviousAppointment(
                $previousAppointment
            );
        }

        return $this->createAppointment(
            $request,
            $employee,
            $appointmentSnapshot,
            $appointmentHash,
            $version,
            $previousAppointment
        );
    }

    /**
     * Create a structured local appointment version.
     */
    private function createAppointment(
        HrisSyncRequest $request,
        Employee $employee,
        array $snapshot,
        string $sourceHash,
        int $version,
        ?Appointment $previousAppointment
    ): Appointment {
        $appointment = new Appointment();

        $appointment->forceFill(
            $this->mapAppointmentFields($snapshot)
        );

        $appointment->employee_id = $employee->id;

        $appointment->hris_sync_request_id =
            $request->id;

        $appointment->version = $version;

        /*
         * Store the appointment-only canonical snapshot.
         *
         * The combined employee and appointment snapshot
         * remains stored in the synchronization request.
         */
        $appointment->approved_snapshot = $snapshot;

        $appointment->source_hash = $sourceHash;

        $appointment->status =
            Appointment::STATUS_APPROVED;

        $appointment->approved_by =
            $request->approved_by;

        $appointment->approved_at =
            $request->approved_at;

        $appointment->supersedes_id =
            $previousAppointment?->id;

        $appointment->superseded_at = null;

        /*
         * Approval and payroll activation are separate.
         */
        $appointment->activation_status =
            Appointment::ACTIVATION_SCHEDULED;

        $appointment->is_current = false;

        $appointment->payroll_effective_date = null;

        $appointment->payroll_end_date = null;

        $appointment->activated_by = null;

        $appointment->activated_at = null;

        $appointment->revoked_by = null;

        $appointment->revoked_at = null;

        $appointment->revocation_reason = null;

        $appointment->remarks = null;

        $appointment->save();

        return $appointment;
    }

    /**
     * Map canonical HRIS snapshot fields into
     * structured local appointment columns.
     */
    private function mapAppointmentFields(
        array $snapshot
    ): array {
        return [
            'hris_appointment_id' =>
                $snapshot['hris_appointment_id'],

            // Employment classification.

            'nature_id' =>
                $snapshot['nature_id'],

            'type_id' =>
                $snapshot['type_id'],

            // Organizational assignment.

            'department_id' =>
                $snapshot['department_id'],

            'division_id' =>
                $snapshot['division_id'] ?? null,

            'assigned_department_id' =>
                $snapshot['assigned_department_id'] ?? null,

            'assigned_office_text' =>
                $snapshot['assigned_office_text'] ?? null,

            // Position and funding.

            'position_id' =>
                $snapshot['position_id'],

            'plantilla_item_id' =>
                $snapshot['plantilla_item_id'] ?? null,

            'department_fund_source_id' =>
                $snapshot['department_fund_source_id'] ?? null,

            // Salary information.

            'salary_grade' =>
                $snapshot['salary_grade'] ?? null,

            'step' =>
                $snapshot['step'] ?? null,

            'step_date' =>
                $snapshot['step_date'] ?? null,

            'rate' =>
                $snapshot['salary_rate'],

            'rate_period' =>
                $snapshot['salary_period'],

            'pay_schedule' =>
                $snapshot['pay_schedule'],

            // Official appointment dates.

            'effective_date' =>
                $snapshot['effective_date'],

            'assumption_date' =>
                $snapshot['assumption_date'] ?? null,

            'csc_approval_date' =>
                $snapshot['csc_approval_date'] ?? null,

            'end_date' =>
                $snapshot['end_date'] ?? null,

            // Additional employment information.

            'nature_of_work' =>
                $snapshot['nature_of_work'] ?? null,

            'nature_of_work_specify' =>
                $snapshot['nature_of_work_specify'] ?? null,
        ];
    }

    /**
     * Resolve and lock the synchronized local employee.
     */
    private function resolveEmployee(
        HrisSyncRequest $request,
        Employee $employee
    ): Employee {
        if (!$employee->exists) {
            throw new LogicException(
                'A persisted payroll employee is required.'
            );
        }

        $lockedEmployee = Employee::query()
            ->whereKey($employee->id)
            ->lockForUpdate()
            ->firstOrFail();

        if (
            (int) $lockedEmployee->hris_employee_id !==
            (int) $request->hris_employee_id
        ) {
            throw new LogicException(
                'Synchronization employee identifier mismatch.'
            );
        }

        if (
            $request->employee_id !== null &&
            (int) $request->employee_id !==
            (int) $lockedEmployee->id
        ) {
            throw new LogicException(
                'The local employee context has changed.'
            );
        }

        if (
            $request->request_type !== 'new_employee' &&
            $request->employee_id === null
        ) {
            throw new LogicException(
                'The request has no registered employee context.'
            );
        }

        return $lockedEmployee;
    }

    /**
     * Resolve the employee's latest approved baseline.
     */
    private function resolveApprovedBaseline(
        Employee $employee
    ): ?Appointment {
        $appointments = Appointment::query()
            ->forEmployee((int) $employee->id)
            ->approvedBaseline()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($appointments->count() > 1) {
            throw new LogicException(
                'Multiple approved appointment baselines exist.'
            );
        }

        return $appointments->first();
    }

    /**
     * Validate the previous appointment snapshot
     * against the current approved local baseline.
     */
    private function validatePreviousBaseline(
        HrisSyncRequest $request,
        ?Appointment $previousAppointment
    ): void {
        $previousSnapshot =
            $request->previous_snapshot;

        if (
            $previousSnapshot !== null &&
            (
                !is_array($previousSnapshot) ||
                ($previousSnapshot['schema_version'] ?? null)
                !== HrisSnapshotService::SCHEMA_VERSION
            )
        ) {
            throw new LogicException(
                'Invalid previous snapshot schema.'
            );
        }

        $previousSource =
            $previousSnapshot['appointment'] ?? null;

        if ($previousAppointment === null) {
            if ($previousSource !== null) {
                throw new LogicException(
                    'The previous approved appointment '
                    . 'is no longer available.'
                );
            }

            return;
        }

        if (!is_array($previousSource)) {
            throw new LogicException(
                'Previous appointment snapshot is unavailable.'
            );
        }

        if (
            ($previousSource['hris_appointment_id'] ?? null)
            !== (int) $previousAppointment->hris_appointment_id
        ) {
            throw new LogicException(
                'The approved appointment baseline has changed.'
            );
        }

        if (
            ($previousSource['hris_employee_id'] ?? null)
            !== (int) $request->hris_employee_id
        ) {
            throw new LogicException(
                'Previous appointment ownership mismatch.'
            );
        }

        $previousHash = $this->hashService
            ->hashAppointment($previousSource);

        if (
            !$previousAppointment->matchesSourceHash(
                $previousHash
            )
        ) {
            throw new LogicException(
                'The approved appointment source has changed. '
                . 'A new synchronization request is required.'
            );
        }

        $storedSnapshot =
            $previousAppointment->approved_snapshot;

        if (
            !is_array($storedSnapshot) ||
            !$previousAppointment->matchesSourceHash(
                $this->hashService
                    ->hashAppointment($storedSnapshot)
            )
        ) {
            throw new LogicException(
                'The stored appointment baseline is corrupted.'
            );
        }
    }

    /**
     * Resolve the next version for an HRIS appointment.
     *
     * Version numbering is scoped to hris_appointment_id.
     */
    private function resolveNextVersion(
        Employee $employee,
        int $hrisAppointmentId
    ): int {
        $versions = Appointment::query()
            ->forHrisAppointment($hrisAppointmentId)
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->get([
                'id',
                'employee_id',
                'version',
            ]);

        foreach ($versions as $version) {
            if (
                (int) $version->employee_id !==
                (int) $employee->id
            ) {
                throw new LogicException(
                    'The HRIS appointment is already associated '
                    . 'with another payroll employee.'
                );
            }
        }

        $latest = $versions->first();

        return $latest === null
            ? 1
            : (int) $latest->version + 1;
    }

    /**
     * Supersede an approved appointment.
     *
     * Preserve any active payroll applicability.
     */
    private function supersedePreviousAppointment(
        Appointment $appointment
    ): void {
        if (!$appointment->isApprovedBaseline()) {
            throw new LogicException(
                'Only an approved baseline can be superseded.'
            );
        }

        if (
            $appointment->is_current &&
            !$appointment->isActive()
        ) {
            throw new LogicException(
                'The current appointment has an invalid '
                . 'activation state.'
            );
        }

        if (
            $appointment->activation_status
            === Appointment::ACTIVATION_ACTIVE &&
            !$appointment->is_current
        ) {
            throw new LogicException(
                'The active appointment is not marked current.'
            );
        }

        /*
         * A scheduled version that has never been activated
         * must not become active after being replaced.
         */
        if ($appointment->isScheduled()) {
            if (
                $appointment->is_current ||
                $appointment->activated_at !== null ||
                $appointment->activated_by !== null ||
                $appointment->payroll_effective_date !== null ||
                $appointment->payroll_end_date !== null
            ) {
                throw new LogicException(
                    'The scheduled appointment has inconsistent '
                    . 'payroll activation metadata.'
                );
            }

            $appointment->activation_status =
                Appointment::ACTIVATION_CANCELLED;
        }

        $appointment->status =
            Appointment::STATUS_SUPERSEDED;

        $appointment->superseded_at = now();

        /*
         * Do not modify:
         *
         * - rate
         * - approved_snapshot
         * - source_hash
         * - is_current
         * - payroll_effective_date
         * - payroll_end_date
         * - activated_by
         * - activated_at
         *
         * Existing active payroll appointments remain active.
         */

        $appointment->save();
    }

    /**
     * Validate appointment ownership and required data.
     */
    private function validateAppointmentContext(
        HrisSyncRequest $request,
        Employee $employee,
        array $snapshot
    ): void {
        $hrisAppointmentId =
            $snapshot['hris_appointment_id'] ?? null;

        if (
            !is_int($hrisAppointmentId) ||
            $hrisAppointmentId < 1 ||
            $request->hris_appointment_id === null ||
            $hrisAppointmentId !==
            (int) $request->hris_appointment_id
        ) {
            throw new LogicException(
                'HRIS appointment identifier mismatch.'
            );
        }

        if (
            ($snapshot['hris_employee_id'] ?? null)
            !== (int) $employee->hris_employee_id
        ) {
            throw new LogicException(
                'The appointment belongs to another employee.'
            );
        }

        if (($snapshot['is_current'] ?? null) !== true) {
            throw new LogicException(
                'The HRIS appointment is no longer current.'
            );
        }

        if (
            ($snapshot['appointment_type']['category'] ?? null)
            === 'SEPARATION'
        ) {
            throw new LogicException(
                'Separation appointments require '
                . 'a dedicated workflow.'
            );
        }

        foreach (
            [
                'nature_id',
                'type_id',
                'department_id',
                'position_id',
            ] as $field
        ) {
            if (
                !is_int($snapshot[$field] ?? null) ||
                $snapshot[$field] < 1
            ) {
                throw new LogicException(
                    "Invalid appointment reference: {$field}."
                );
            }
        }

        $rate = $snapshot['salary_rate'] ?? null;

        if (
            !is_string($rate) ||
            !preg_match('/\A\d{1,10}\.\d{2}\z/', $rate) ||
            !preg_match('/[1-9]/', $rate)
        ) {
            throw new LogicException(
                'The appointment salary rate is invalid.'
            );
        }

        if (
            !in_array(
                $snapshot['salary_period'] ?? null,
                [
                    Appointment::RATE_PERIOD_DAILY,
                    Appointment::RATE_PERIOD_MONTHLY,
                ],
                true
            )
        ) {
            throw new LogicException(
                'The appointment salary period is invalid.'
            );
        }

        if (
            !in_array(
                $snapshot['pay_schedule'] ?? null,
                [
                    Appointment::PAY_SCHEDULE_10_25,
                    Appointment::PAY_SCHEDULE_15_30,
                ],
                true
            )
        ) {
            throw new LogicException(
                'The appointment pay schedule is invalid.'
            );
        }

        if (empty($snapshot['effective_date'])) {
            throw new LogicException(
                'An official appointment effective date is required.'
            );
        }
    }

    /**
     * Ensure employee-only requests do not require
     * an appointment to be synchronized.
     */
    private function validateEmployeeOnlyRequest(
        HrisSyncRequest $request
    ): void {
        if ($request->hris_appointment_id !== null) {
            throw new LogicException(
                'The request references a missing appointment.'
            );
        }

        if (
            in_array(
                $request->request_type,
                self::APPOINTMENT_REQUIRED_TYPES,
                true
            )
        ) {
            throw new LogicException(
                'This request requires an appointment snapshot.'
            );
        }

        if (
            !in_array(
                $request->request_type,
                ['employee_update', 'status_change'],
                true
            )
        ) {
            throw new LogicException(
                'Unsupported employee-only request type.'
            );
        }
    }

    /**
     * Validate an appointment previously created
     * by the same synchronization request.
     */
    private function validateExistingAppointment(
        Appointment $appointment,
        Employee $employee,
        array $snapshot,
        string $sourceHash
    ): void {
        if (
            (int) $appointment->employee_id !==
            (int) $employee->id ||
            (int) $appointment->hris_appointment_id !==
            $snapshot['hris_appointment_id'] ||
            !$appointment->matchesSourceHash($sourceHash)
        ) {
            throw new LogicException(
                'Existing appointment synchronization '
                . 'identity mismatch.'
            );
        }

        if (!$appointment->isApprovedBaseline()) {
            throw new LogicException(
                'The existing appointment is no longer '
                . 'an approved baseline.'
            );
        }

        if (
            !is_array($appointment->approved_snapshot) ||
            !$appointment->matchesSourceHash(
                $this->hashService->hashAppointment(
                    $appointment->approved_snapshot
                )
            )
        ) {
            throw new LogicException(
                'The existing appointment snapshot is corrupted.'
            );
        }
    }

    /**
     * Require a persisted and approved request.
     */
    private function ensureApprovedRequest(
        HrisSyncRequest $request
    ): void {
        if (!$request->exists) {
            throw new LogicException(
                'The synchronization request must be persisted.'
            );
        }

        if (
            !in_array(
                $request->status,
                ['approved', 'synchronizing'],
                true
            ) ||
            $request->approved_by === null ||
            $request->approved_at === null
        ) {
            throw new LogicException(
                'Accounting approval is required before '
                . 'appointment synchronization.'
            );
        }

        if ($request->request_type === 'separation') {
            throw new LogicException(
                'Separation requires a dedicated workflow.'
            );
        }
    }

    /**
     * Require the orchestrator's local transaction.
     */
    private function ensureTransaction(): void
    {
        if (
            DB::connection('mariadb')
                ->transactionLevel() < 1
        ) {
            throw new LogicException(
                'Appointment synchronization requires '
                . 'an active payroll database transaction.'
            );
        }
    }
}