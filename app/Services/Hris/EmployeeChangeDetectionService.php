<?php

namespace App\Services\Hris;

use App\Models\Employee as PayrollEmployee;
use App\Models\Hris\Employee as HrisEmployee;
use Generator;
use InvalidArgumentException;

class EmployeeChangeDetectionService
{
    public const RESULT_NEW = 'new_employee';

    public const RESULT_CHANGED = 'employee_changed';

    public const RESULT_UNCHANGED = 'unchanged';

    public const RESULT_MISSING_SOURCE = 'missing_source';

    public function __construct(
        private readonly HrisSnapshotService $snapshotService,
        private readonly HrisSourceHashService $hashService,
    ) {
    }

    /**
     * Detect changes for a single HRIS employee.
     */
    public function detect(
        HrisEmployee $employee
    ): array {
        $localEmployee = PayrollEmployee::query()
            ->where('hris_employee_id', $employee->id)
            ->first();

        return $this->compare(
            $employee,
            $localEmployee
        );
    }

    /**
     * Compare an HRIS employee against the approved
     * local employee registry.
     */
    public function compare(
        HrisEmployee $employee,
        ?PayrollEmployee $localEmployee
    ): array {
        if (
            $localEmployee !== null &&
            (int) $localEmployee->hris_employee_id !==
            (int) $employee->id
        ) {
            throw new InvalidArgumentException(
                'Employee identifiers do not match.'
            );
        }

        $snapshot = $this->snapshotService
            ->buildEmployee($employee);

        $currentHash = $this->hashService
            ->hashEmployee($snapshot);

        $previousHash = $localEmployee?->hris_source_hash;

        $result = self::RESULT_NEW;

        if ($localEmployee !== null) {
            $result = $this->hashService->matches(
                (string) $previousHash,
                $currentHash
            )
                ? self::RESULT_UNCHANGED
                : self::RESULT_CHANGED;
        }

        return [
            'result' => $result,

            'hris_employee_id' => (int) $employee->id,

            'employee_id' => $localEmployee !== null
                ? (int) $localEmployee->id
                : null,

            'previous_hash' => $previousHash,

            'current_hash' => $currentHash,

            'source_snapshot' => $snapshot,

            'source_updated_at' =>
                $employee->updated_at?->toIso8601String(),

            'is_separated' =>
                (bool) $snapshot['status']['is_separated'],

            'requires_review' =>
                $result !== self::RESULT_UNCHANGED,
        ];
    }

    /**
     * Scan employees in batches.
     *
     * Include:
     * - HRIS employees with current appointments.
     * - All employees already registered in Payroll.
     *
     * This avoids automatically treating every historical
     * HRIS employee as a new payroll candidate.
     */
    public function scan(
        int $chunkSize = 200
    ): Generator {
        $this->validateChunkSize($chunkSize);

        // First pass:
        // Employees with current HRIS appointments.

        $query = HrisEmployee::query()
            ->with('status')
            ->whereHas('currentAppointment');

        foreach (
            $query->lazyById($chunkSize)->chunk($chunkSize)
            as $employees
        ) {
            $localEmployees = PayrollEmployee::query()
                ->whereIn(
                    'hris_employee_id',
                    $employees->pluck('id')->all()
                )
                ->get()
                ->keyBy('hris_employee_id');

            foreach ($employees as $employee) {
                yield $this->compare(
                    $employee,
                    $localEmployees->get($employee->id)
                );
            }
        }

        // Second pass:
        // Registered employees who may no longer
        // have a current appointment or HRIS record.

        foreach (
            PayrollEmployee::query()
                ->lazyById($chunkSize)
                ->chunk($chunkSize)
            as $localEmployees
        ) {
            $hrisEmployees = HrisEmployee::query()
                ->with([
                    'status',
                    'currentAppointment',
                ])
                ->whereIn(
                    'id',
                    $localEmployees
                        ->pluck('hris_employee_id')
                        ->all()
                )
                ->get()
                ->keyBy('id');

            foreach ($localEmployees as $localEmployee) {
                $employee = $hrisEmployees->get(
                    $localEmployee->hris_employee_id
                );

                if ($employee === null) {
                    yield $this->missingSource(
                        $localEmployee
                    );

                    continue;
                }

                // Employees with current appointments
                // are handled by the first pass.

                if ($employee->currentAppointment !== null) {
                    continue;
                }

                yield $this->compare(
                    $employee,
                    $localEmployee
                );
            }
        }
    }

    /**
     * Return aggregate detection statistics.
     *
     * No employee names, salary information, or
     * source snapshots are returned.
     */
    public function summarize(
        int $chunkSize = 200
    ): array {
        $summary = [
            'scanned' => 0,
            'new_employees' => 0,
            'changed_employees' => 0,
            'unchanged_employees' => 0,
            'missing_source' => 0,
            'separated_employees' => 0,
            'requires_review' => 0,
        ];

        foreach ($this->scan($chunkSize) as $result) {
            $summary['scanned']++;

            match ($result['result']) {
                self::RESULT_NEW =>
                    $summary['new_employees']++,

                self::RESULT_CHANGED =>
                    $summary['changed_employees']++,

                self::RESULT_UNCHANGED =>
                    $summary['unchanged_employees']++,

                self::RESULT_MISSING_SOURCE =>
                    $summary['missing_source']++,
            };

            if ($result['is_separated'] === true) {
                $summary['separated_employees']++;
            }

            if ($result['requires_review']) {
                $summary['requires_review']++;
            }
        }

        return $summary;
    }

    /**
     * Report a registered employee whose HRIS
     * source record can no longer be found.
     */
    private function missingSource(
        PayrollEmployee $employee
    ): array {
        return [
            'result' => self::RESULT_MISSING_SOURCE,

            'hris_employee_id' =>
                (int) $employee->hris_employee_id,

            'employee_id' => (int) $employee->id,

            'previous_hash' => $employee->hris_source_hash,

            'current_hash' => null,

            'source_snapshot' => null,

            'source_updated_at' => null,

            'is_separated' => null,

            'requires_review' => true,
        ];
    }

    private function validateChunkSize(
        int $chunkSize
    ): void {
        if ($chunkSize < 1 || $chunkSize > 1000) {
            throw new InvalidArgumentException(
                'Chunk size must be between 1 and 1000.'
            );
        }
    }
}