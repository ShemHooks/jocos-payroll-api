<?php

namespace App\Services\Hris;

use App\Models\Hris\Employee;
use App\Models\Hris\Appointment;
use Illuminate\Support\Str;
use LogicException;

class HrisSnapshotService
{
    public const SCHEMA_VERSION = 1;

    /**
     * Build a normalized employee snapshot.
     */
    public function buildEmployee(
        Employee $employee
    ): array {
        $employee->loadMissing([
            'status',
        ]);

        $status = $employee->status;

        if ($status === null) {
            throw new LogicException(
                'Employee status reference is missing.'
            );
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,

            'hris_employee_id' => (int) $employee->id,

            'employee_no' => $this->normalizeString(
                $employee->employee_no
            ),

            'first_name' => $this->normalizeString(
                $employee->first_name
            ),

            'middle_name' => $this->normalizeString(
                $employee->middle_name
            ),

            'last_name' => $this->normalizeString(
                $employee->surname
            ),

            'name_extension' => $this->normalizeString(
                $employee->extension
            ),

            'hris_status_id' => (int) $employee->status_id,

            'status' => [
                'id' => (int) $status->id,

                'code' => $this->normalizeString(
                    $status->code
                ),

                'is_separated' => (bool) $status->is_separated,
            ],

            'original_hire_date' =>
                $employee->original_hire_date?->format('Y-m-d'),

            'separation_date' =>
                $employee->separation_date?->format('Y-m-d'),
        ];
    }

    /**
     * Build a normalized appointment snapshot.
     */
    public function buildAppointment(
        Appointment $appointment
    ): array {
        $appointment->loadMissing([
            'nature',
            'type',
            'department',
            'assignedDepartment',
            'division',
            'position',
            'plantillaItem',
            'departmentFundSource.fundSource',
        ]);

        $this->validateRequiredReferences(
            $appointment
        );

        return [
            'schema_version' => self::SCHEMA_VERSION,

            'hris_appointment_id' => (int) $appointment->id,

            'hris_employee_id' => (int) $appointment->employee_id,

            // Employment classification.

            'nature_id' => (int) $appointment->nature_id,

            'employment_nature' => [
                'id' => (int) $appointment->nature->id,

                'code' => $this->normalizeString(
                    $appointment->nature->code
                ),
            ],

            'type_id' => (int) $appointment->type_id,

            'appointment_type' => [
                'id' => (int) $appointment->type->id,

                'code' => $this->normalizeString(
                    $appointment->type->code
                ),

                'category' => $this->normalizeString(
                    $appointment->type->category
                ),
            ],

            // Organizational assignment.

            'department_id' => (int) $appointment->department_id,

            'department' => $this->buildDepartment(
                $appointment->department
            ),

            'assigned_department_id' => $this->nullableInteger(
                $appointment->assigned_department_id
            ),

            'assigned_department' => $this->buildDepartment(
                $appointment->assignedDepartment
            ),

            'assigned_office_text' => $this->normalizeString(
                $appointment->assigned_office_text
            ),

            'division_id' => $this->nullableInteger(
                $appointment->division_id
            ),

            // Position and plantilla.

            'position_id' => (int) $appointment->position_id,

            'position' => [
                'id' => (int) $appointment->position->id,

                'code' => $this->normalizeString(
                    $appointment->position->code
                ),

                'title' => $this->normalizeString(
                    $appointment->position->title
                ),
            ],

            'plantilla_item_id' => $this->nullableInteger(
                $appointment->plantilla_item_id
            ),

            // Funding.

            'department_fund_source_id' => $this->nullableInteger(
                $appointment->department_fund_source_id
            ),

            'fund_source' => $this->buildFundSource(
                $appointment
            ),

            // Salary information.

            'salary_grade' => $this->nullableInteger(
                $appointment->salary_grade
            ),

            'step' => $this->nullableInteger(
                $appointment->step
            ),

            'step_date' =>
                $appointment->step_date?->format('Y-m-d'),

            'salary_rate' => $appointment->rate === null
                ? null
                : (string) $appointment->rate,

            'salary_period' => $this->normalizeString(
                $appointment->rate_period
            ),

            'pay_schedule' => $this->normalizeString(
                $appointment->pay_schedule
            ),

            // Appointment dates.

            'effective_date' =>
                $appointment->effective_date?->format('Y-m-d'),

            'assumption_date' =>
                $appointment->assumption_date?->format('Y-m-d'),

            'csc_approval_date' =>
                $appointment->csc_approval_date?->format('Y-m-d'),

            'end_date' =>
                $appointment->end_date?->format('Y-m-d'),

            // Additional employment information.

            'nature_of_work' => $this->normalizeString(
                $appointment->nature_of_work
            ),

            'nature_of_work_specify' => $this->normalizeString(
                $appointment->nature_of_work_specify
            ),

            'is_current' => (bool) $appointment->is_current,
        ];
    }

    /**
     * Build a combined employee and appointment snapshot.
     */
    public function buildCombined(
        Employee $employee,
        ?Appointment $appointment = null
    ): array {
        if (
            $appointment !== null &&
            (int) $appointment->employee_id !== (int) $employee->id
        ) {
            throw new LogicException(
                'The appointment does not belong to the employee.'
            );
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,

            'employee' => $this->buildEmployee(
                $employee
            ),

            'appointment' => $appointment !== null
                ? $this->buildAppointment($appointment)
                : null,
        ];
    }

    /**
     * Normalize department references.
     */
    private function buildDepartment(
        ?\App\Models\Hris\Department $department
    ): ?array {
        if ($department === null) {
            return null;
        }

        return [
            'id' => (int) $department->id,

            'code' => $this->normalizeString(
                $department->code
            ),

            'name' => $this->normalizeString(
                $department->name
            ),
        ];
    }

    /**
     * Normalize the appointment funding reference.
     */
    private function buildFundSource(
        Appointment $appointment
    ): ?array {
        $mapping = $appointment->departmentFundSource;

        if ($mapping === null) {
            return null;
        }

        $fundSource = $mapping->fundSource;

        return [
            'department_fund_source_id' => (int) $mapping->id,

            'department_id' => (int) $mapping->department_id,

            'nature_id' => (int) $mapping->nature_id,

            'fund_source_id' => (int) $mapping->fund_source_id,

            'code' => $this->normalizeString(
                $fundSource?->code
            ),

            'name' => $this->normalizeString(
                $fundSource?->name
            ),
        ];
    }

    /**
     * Ensure mandatory HRIS references exist.
     */
    private function validateRequiredReferences(
        Appointment $appointment
    ): void {
        $required = [
            'nature',
            'type',
            'department',
            'position',
        ];

        foreach ($required as $relation) {
            if ($appointment->{$relation} === null) {
                throw new LogicException(
                    "Appointment {$appointment->id} has a missing "
                    . "{$relation} reference."
                );
            }
        }
    }

    /**
     * Normalize nullable text values.
     */
    private function normalizeString(
        ?string $value
    ): ?string {
        if ($value === null) {
            return null;
        }

        $value = Str::squish($value);

        return $value === ''
            ? null
            : $value;
    }

    /**
     * Normalize nullable integer values.
     */
    private function nullableInteger(
        mixed $value
    ): ?int {
        return $value === null
            ? null
            : (int) $value;
    }
}