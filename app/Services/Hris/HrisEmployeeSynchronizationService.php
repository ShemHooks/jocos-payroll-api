<?php

namespace App\Services\Hris;

use App\Models\Employee;
use App\Models\HrisSyncRequest;
use Illuminate\Support\Facades\DB;
use LogicException;

class HrisEmployeeSynchronizationService
{
    public function __construct(
        private readonly HrisSourceHashService $hashService,
    ) {
    }

    /**
     * Synchronize an employee using an approved
     * HRIS synchronization request.
     */
    public function synchronize(
        HrisSyncRequest $request
    ): Employee {
        $this->ensureTransaction();

        $this->ensureApprovedRequest($request);

        $snapshot = $request->source_snapshot;

        if (!is_array($snapshot)) {
            throw new LogicException(
                'Invalid synchronization source snapshot.'
            );
        }

        $sourceHash = $this->hashService
            ->hashCombined($snapshot);

        if (
            !$this->hashService->matches(
                $request->source_hash,
                $sourceHash
            )
        ) {
            throw new LogicException(
                'Synchronization source hash mismatch.'
            );
        }

        $employeeSnapshot =
            $snapshot['employee'] ?? null;

        if (!is_array($employeeSnapshot)) {
            throw new LogicException(
                'Employee source snapshot is unavailable.'
            );
        }

        $hrisEmployeeId =
            $employeeSnapshot['hris_employee_id'] ?? null;

        if (
            !is_int($hrisEmployeeId) ||
            $hrisEmployeeId < 1 ||
            $hrisEmployeeId !==
            (int) $request->hris_employee_id
        ) {
            throw new LogicException(
                'HRIS employee identifier mismatch.'
            );
        }

        $employeeHash = $this->hashService
            ->hashEmployee($employeeSnapshot);

        $employee = Employee::query()
            ->where(
                'hris_employee_id',
                $hrisEmployeeId
            )
            ->lockForUpdate()
            ->first();

        $this->validateEmployeeContext(
            $request,
            $employee
        );

        $this->ensureUniqueEmployeeNumber(
            $employeeSnapshot['employee_no'],
            $employee
        );

        if ($employee === null) {
            return $this->registerEmployee(
                $employeeSnapshot,
                $employeeHash
            );
        }

        $this->validatePreviousBaseline(
            $request,
            $employee
        );

        return $this->updateEmployee(
            $employee,
            $employeeSnapshot,
            $employeeHash
        );
    }

    /**
     * Register a new local payroll employee.
     */
    private function registerEmployee(
        array $snapshot,
        string $sourceHash
    ): Employee {
        $employee = new Employee();

        $employee->forceFill(
            $this->mapEmployeeFields($snapshot)
        );

        /*
         * Registration does not automatically
         * establish payroll eligibility.
         */
        $employee->payroll_status = 'on_hold';

        $employee->sync_status = 'synced';

        $employee->hris_source_hash = $sourceHash;

        $employee->hris_updated_at = null;

        $employee->hris_synced_at = now();

        $employee->hris_last_checked_at = now();

        $employee->save();

        return $employee;
    }

    /**
     * Update an existing local payroll employee.
     *
     * Preserve payroll-controlled status.
     */
    private function updateEmployee(
        Employee $employee,
        array $snapshot,
        string $sourceHash
    ): Employee {
        $employee->forceFill(
            $this->mapEmployeeFields($snapshot)
        );

        $employee->sync_status = 'synced';

        $employee->hris_source_hash = $sourceHash;

        $employee->hris_updated_at = null;

        $employee->hris_synced_at = now();

        $employee->hris_last_checked_at = now();

        /*
         * Do not modify payroll_status.
         *
         * Payroll eligibility and appointment
         * activation are separate responsibilities.
         */

        $employee->save();

        return $employee;
    }

    /**
     * Map approved HRIS snapshot fields into
     * local employee database columns.
     */
    private function mapEmployeeFields(
        array $snapshot
    ): array {
        return [
            'hris_employee_id' =>
                $snapshot['hris_employee_id'],

            'employee_no' =>
                $snapshot['employee_no'],

            'first_name' =>
                $snapshot['first_name'],

            'middle_name' =>
                $snapshot['middle_name'] ?? null,

            'last_name' =>
                $snapshot['last_name'],

            'name_extension' =>
                $snapshot['name_extension'] ?? null,

            'hris_status_id' =>
                $snapshot['hris_status_id'],

            'original_hire_date' =>
                $snapshot['original_hire_date'] ?? null,

            'separation_date' =>
                $snapshot['separation_date'] ?? null,
        ];
    }

    /**
     * Validate the local employee context.
     */
    private function validateEmployeeContext(
        HrisSyncRequest $request,
        ?Employee $employee
    ): void {
        if ($request->request_type === 'new_employee') {
            if ($employee !== null) {
                throw new LogicException(
                    'The employee is already registered in Payroll.'
                );
            }

            if ($request->employee_id !== null) {
                throw new LogicException(
                    'A new employee request cannot reference '
                    . 'an existing local employee.'
                );
            }

            if ($request->previous_snapshot !== null) {
                throw new LogicException(
                    'A new employee request cannot have '
                    . 'a previous approved snapshot.'
                );
            }

            return;
        }

        if ($employee === null) {
            throw new LogicException(
                'The employee must be registered '
                . 'before processing updates.'
            );
        }

        if (
            $request->employee_id === null ||
            (int) $request->employee_id !==
            (int) $employee->id
        ) {
            throw new LogicException(
                'The local employee context has changed.'
            );
        }
    }

    /**
     * Validate the previous approved employee baseline.
     */
    private function validatePreviousBaseline(
        HrisSyncRequest $request,
        Employee $employee
    ): void {
        $previousSnapshot =
            $request->previous_snapshot;

        if (!is_array($previousSnapshot)) {
            throw new LogicException(
                'Previous approved snapshot is unavailable.'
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

        $previousEmployee =
            $previousSnapshot['employee'] ?? null;

        if (!is_array($previousEmployee)) {
            throw new LogicException(
                'Previous employee snapshot is unavailable.'
            );
        }

        if (
            ($previousEmployee['hris_employee_id'] ?? null)
            !== (int) $employee->hris_employee_id
        ) {
            throw new LogicException(
                'Previous employee identifier mismatch.'
            );
        }

        $previousHash = $this->hashService
            ->hashEmployee($previousEmployee);

        if (
            !is_string($employee->hris_source_hash) ||
            !$this->hashService->matches(
                $employee->hris_source_hash,
                $previousHash
            )
        ) {
            throw new LogicException(
                'The approved employee baseline has changed. '
                . 'A new synchronization request is required.'
            );
        }
    }

    /**
     * Prevent conflicting employee numbers.
     */
    private function ensureUniqueEmployeeNumber(
        string $employeeNumber,
        ?Employee $employee
    ): void {
        if (trim($employeeNumber) === '') {
            throw new LogicException(
                'Employee number cannot be empty.'
            );
        }

        $query = Employee::query()
            ->where(
                'employee_no',
                $employeeNumber
            );

        if ($employee !== null) {
            $query->where(
                'id',
                '!=',
                $employee->id
            );
        }

        $conflict = $query
            ->lockForUpdate()
            ->first();

        if ($conflict !== null) {
            throw new LogicException(
                'The employee number is already assigned '
                . 'to another payroll employee.'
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
                'Accounting approval is required '
                . 'before employee synchronization.'
            );
        }
    }

    /**
     * Require an active local database transaction.
     */
    private function ensureTransaction(): void
    {
        if (
            DB::connection('mariadb')
                ->transactionLevel() < 1
        ) {
            throw new LogicException(
                'Employee synchronization requires '
                . 'an active payroll database transaction.'
            );
        }
    }
}