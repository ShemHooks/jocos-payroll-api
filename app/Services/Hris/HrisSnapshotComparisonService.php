<?php

namespace App\Services\Hris;

use App\Models\HrisSyncRequest;
use LogicException;

class HrisSnapshotComparisonService
{
    public function __construct(
        private readonly HrisSourceHashService $hashService,
    ) {
    }

    /**
     * Compare the stored snapshots of a synchronization request.
     *
     * This service performs no database writes and does not
     * modify the original approved or detected snapshots.
     */
    public function compare(
        HrisSyncRequest $request
    ): array {
        $source = $request->source_snapshot;

        $previous = $request->previous_snapshot;

        $this->validateSnapshot(
            $source,
            'source',
            (int) $request->hris_employee_id
        );

        $sourceHash = $this->hashService
            ->hashCombined($source);

        if (
            !is_string($request->source_hash) ||
            !$this->hashService->matches(
                $request->source_hash,
                $sourceHash
            )
        ) {
            throw new LogicException(
                'Synchronization source snapshot hash mismatch.'
            );
        }

        if ($previous !== null) {
            $this->validateSnapshot(
                $previous,
                'previous',
                (int) $request->hris_employee_id
            );
        }

        $sourceAppointment =
            $source['appointment'] ?? null;

        if (
            ($sourceAppointment['hris_appointment_id'] ?? null)
            !== $request->hris_appointment_id
        ) {
            throw new LogicException(
                'Source appointment identifier mismatch.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Employee Changes
        |--------------------------------------------------------------------------
        */

        $employeeChanges = $this->compareSection(
            $previous['employee'] ?? null,
            $source['employee'],
            'employee'
        );

        /*
        |--------------------------------------------------------------------------
        | Appointment Changes
        |--------------------------------------------------------------------------
        |
        | An employee-only synchronization request may
        | intentionally omit appointment information.
        |
        | An omitted appointment must not be interpreted
        | as a deleted or revoked appointment.
        |
        */

        $appointmentIncluded =
            $sourceAppointment !== null;

        $appointmentChanges = $appointmentIncluded
            ? $this->compareSection(
                $previous['appointment'] ?? null,
                $sourceAppointment,
                'appointment'
            )
            : [];

        $changes = array_merge(
            $employeeChanges,
            $appointmentChanges
        );

        return [
            'comparison_type' => $previous === null
                ? 'initial_registration'
                : 'record_update',

            'has_previous_snapshot' =>
                $previous !== null,

            'appointment_included' =>
                $appointmentIncluded,

            'has_changes' =>
                count($changes) > 0,

            'summary' => [
                'total_changes' =>
                    count($changes),

                'employee_changes' =>
                    count($employeeChanges),

                'appointment_changes' =>
                    count($appointmentChanges),

                'added_fields' =>
                    $this->countChanges(
                        $changes,
                        'added'
                    ),

                'modified_fields' =>
                    $this->countChanges(
                        $changes,
                        'modified'
                    ),

                'removed_fields' =>
                    $this->countChanges(
                        $changes,
                        'removed'
                    ),
            ],

            'employee_changes' =>
                $employeeChanges,

            'appointment_changes' =>
                $appointmentChanges,

            'salary_comparison' =>
                $this->compareSalary(
                    $previous['appointment'] ?? null,
                    $sourceAppointment
                ),
        ];
    }

    /**
     * Validate snapshot structure and ownership.
     */
    private function validateSnapshot(
        mixed $snapshot,
        string $name,
        int $hrisEmployeeId
    ): void {
        if (!is_array($snapshot)) {
            throw new LogicException(
                "Invalid {$name} snapshot."
            );
        }

        if (
            ($snapshot['schema_version'] ?? null)
            !== HrisSnapshotService::SCHEMA_VERSION
        ) {
            throw new LogicException(
                "Invalid {$name} snapshot schema version."
            );
        }

        $employee = $snapshot['employee'] ?? null;

        if (!is_array($employee)) {
            throw new LogicException(
                "Missing {$name} employee snapshot."
            );
        }

        if (
            $hrisEmployeeId < 1 ||
            ($employee['hris_employee_id'] ?? null)
            !== $hrisEmployeeId
        ) {
            throw new LogicException(
                "Invalid {$name} employee identifier."
            );
        }

        $appointment =
            $snapshot['appointment'] ?? null;

        if ($appointment !== null) {
            if (!is_array($appointment)) {
                throw new LogicException(
                    "Invalid {$name} appointment snapshot."
                );
            }

            if (
                ($appointment['hris_employee_id'] ?? null)
                !== $hrisEmployeeId
            ) {
                throw new LogicException(
                    "Invalid {$name} appointment ownership."
                );
            }
        }

        /*
         * Validate canonical snapshot compatibility.
         */
        $this->hashService->hashCombined(
            $snapshot
        );
    }

    /**
     * Compare an employee or appointment section.
     */
    private function compareSection(
        ?array $previous,
        ?array $source,
        string $section
    ): array {
        $previous = $previous ?? [];

        $source = $source ?? [];

        /*
         * Schema versions are technical metadata,
         * not Accounting business changes.
         */
        unset(
            $previous['schema_version'],
            $source['schema_version']
        );

        return $this->compareValues(
            $previous,
            $source,
            $section
        );
    }

    /**
     * Recursively compare snapshot fields.
     */
    private function compareValues(
        array $previous,
        array $source,
        string $prefix
    ): array {
        $changes = [];

        $keys = array_unique(
            array_merge(
                array_keys($previous),
                array_keys($source)
            )
        );

        sort($keys, SORT_STRING);

        foreach ($keys as $key) {
            $path = "{$prefix}.{$key}";

            $previousExists = array_key_exists(
                $key,
                $previous
            );

            $sourceExists = array_key_exists(
                $key,
                $source
            );

            $oldValue = $previousExists
                ? $previous[$key]
                : null;

            $newValue = $sourceExists
                ? $source[$key]
                : null;

            /*
             * Recursively compare nested reference objects.
             */
            if (
                is_array($oldValue) &&
                is_array($newValue) &&
                !array_is_list($oldValue) &&
                !array_is_list($newValue)
            ) {
                $changes = array_merge(
                    $changes,
                    $this->compareValues(
                        $oldValue,
                        $newValue,
                        $path
                    )
                );

                continue;
            }

            /*
             * Expand newly added nested objects.
             */
            if (
                !$previousExists &&
                is_array($newValue) &&
                !array_is_list($newValue)
            ) {
                $changes = array_merge(
                    $changes,
                    $this->compareValues(
                        [],
                        $newValue,
                        $path
                    )
                );

                continue;
            }

            /*
             * Expand removed nested objects.
             */
            if (
                !$sourceExists &&
                is_array($oldValue) &&
                !array_is_list($oldValue)
            ) {
                $changes = array_merge(
                    $changes,
                    $this->compareValues(
                        $oldValue,
                        [],
                        $path
                    )
                );

                continue;
            }

            if (
                $previousExists &&
                $sourceExists &&
                $oldValue === $newValue
            ) {
                continue;
            }

            $changeType = match (true) {
                !$previousExists => 'added',
                !$sourceExists => 'removed',
                default => 'modified',
            };

            $changes[] = [
                'field' => $path,

                'label' =>
                    $this->resolveFieldLabel($path),

                'change_type' =>
                    $changeType,

                'previous_exists' =>
                    $previousExists,

                'source_exists' =>
                    $sourceExists,

                'previous_value' =>
                    $oldValue,

                'new_value' =>
                    $newValue,
            ];
        }

        return $changes;
    }

    /**
     * Compare salary information without floating-point
     * conversion or payroll computation.
     */
    private function compareSalary(
        ?array $previous,
        ?array $source
    ): ?array {
        if ($source === null) {
            return null;
        }

        $previousRate =
            $previous['salary_rate'] ?? null;

        $newRate =
            $source['salary_rate'] ?? null;

        $previousPeriod =
            $previous['salary_period'] ?? null;

        $newPeriod =
            $source['salary_period'] ?? null;

        $previousGrade =
            $previous['salary_grade'] ?? null;

        $newGrade =
            $source['salary_grade'] ?? null;

        $previousStep =
            $previous['step'] ?? null;

        $newStep =
            $source['step'] ?? null;

        $comparable =
            $this->isValidDecimalRate($previousRate) &&
            $this->isValidDecimalRate($newRate) &&
            in_array(
                $previousPeriod,
                ['daily', 'monthly'],
                true
            ) &&
            $previousPeriod === $newPeriod;

        $direction = null;

        if ($comparable) {
            $direction = $this->compareDecimalRates(
                $previousRate,
                $newRate
            );
        }

        return [
            'has_previous_salary' =>
                $previousRate !== null,

            'has_salary_changes' =>
                $previousRate !== $newRate ||
                $previousPeriod !== $newPeriod ||
                $previousGrade !== $newGrade ||
                $previousStep !== $newStep,

            'previous_rate' =>
                $previousRate,

            'new_rate' =>
                $newRate,

            'previous_rate_period' =>
                $previousPeriod,

            'new_rate_period' =>
                $newPeriod,

            'previous_salary_grade' =>
                $previousGrade,

            'new_salary_grade' =>
                $newGrade,

            'previous_step' =>
                $previousStep,

            'new_step' =>
                $newStep,

            'rate_period_changed' =>
                $previousPeriod !== null &&
                $previousPeriod !== $newPeriod,

            'directly_comparable' =>
                $comparable,

            'direction' =>
                $direction,
        ];
    }

    /**
     * Validate the canonical decimal salary format.
     */
    private function isValidDecimalRate(
        mixed $rate
    ): bool {
        return is_string($rate)
            && preg_match(
                '/\A\d{1,10}\.\d{2}\z/',
                $rate
            ) === 1;
    }

    /**
     * Compare decimal strings without floats or BCMath.
     */
    private function compareDecimalRates(
        string $previous,
        string $source
    ): string {
        $old = str_pad(
            str_replace('.', '', $previous),
            12,
            '0',
            STR_PAD_LEFT
        );

        $new = str_pad(
            str_replace('.', '', $source),
            12,
            '0',
            STR_PAD_LEFT
        );

        $comparison = strcmp(
            $new,
            $old
        );

        return match (true) {
            $comparison > 0 => 'increase',
            $comparison < 0 => 'decrease',
            default => 'unchanged',
        };
    }

    /**
     * Count changes by classification.
     */
    private function countChanges(
        array $changes,
        string $type
    ): int {
        return count(
            array_filter(
                $changes,
                static fn(array $change): bool =>
                    $change['change_type'] === $type
            )
        );
    }

    /**
     * Resolve Accounting-friendly field labels.
     */
    private function resolveFieldLabel(
        string $path
    ): string {
        return match ($path) {
            'employee.hris_employee_id' =>
                'HRIS Employee ID',

            'employee.employee_no' =>
                'Employee Number',

            'employee.first_name' =>
                'First Name',

            'employee.middle_name' =>
                'Middle Name',

            'employee.last_name' =>
                'Last Name',

            'employee.name_extension' =>
                'Name Extension',

            'employee.hris_status_id' =>
                'Employment Status ID',

            'employee.status.code' =>
                'Employment Status',

            'employee.status.is_separated' =>
                'Separation Status',

            'employee.original_hire_date' =>
                'Original Hire Date',

            'employee.separation_date' =>
                'Separation Date',

            'appointment.hris_appointment_id' =>
                'HRIS Appointment ID',

            'appointment.employment_nature.code' =>
                'Employment Nature',

            'appointment.appointment_type.code' =>
                'Appointment Type',

            'appointment.appointment_type.category' =>
                'Appointment Category',

            'appointment.department.name' =>
                'Department',

            'appointment.assigned_department.name' =>
                'Assigned Department',

            'appointment.assigned_office_text' =>
                'Assigned Office',

            'appointment.position.title' =>
                'Position',

            'appointment.salary_rate' =>
                'Salary Rate',

            'appointment.salary_period' =>
                'Salary Rate Period',

            'appointment.salary_grade' =>
                'Salary Grade',

            'appointment.step' =>
                'Salary Step',

            'appointment.step_date' =>
                'Salary Step Date',

            'appointment.pay_schedule' =>
                'Payroll Schedule',

            'appointment.effective_date' =>
                'Appointment Effective Date',

            'appointment.assumption_date' =>
                'Assumption Date',

            'appointment.csc_approval_date' =>
                'CSC Approval Date',

            'appointment.end_date' =>
                'Contract End Date',

            'appointment.fund_source.name' =>
                'Fund Source',

            'appointment.is_current' =>
                'Current HRIS Appointment',

            default => ucwords(
                str_replace(
                    ['.', '_'],
                    ' ',
                    $path
                )
            ),
        };
    }
}