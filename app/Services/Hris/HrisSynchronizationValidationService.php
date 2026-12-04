<?php

namespace App\Services\Hris;

use App\Models\HrisSyncRequest;
use DateTimeImmutable;

class HrisSynchronizationValidationService
{
    private const ALLOWED_RATE_PERIODS = [
        'daily',
        'monthly',
    ];

    private const ALLOWED_PAY_SCHEDULES = [
        '10/25',
        '15/30',
    ];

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
        private readonly HrisSourceValidationService $sourceValidationService,
    ) {
    }

    /**
     * Validate a request before Accounting approval.
     *
     * This method does not modify any database records.
     */
    public function validateForApproval(
        HrisSyncRequest $request
    ): array {
        $issues = [];

        if (!$request->canBeApproved()) {
            $this->addIssue(
                $issues,
                'REQUEST_NOT_APPROVABLE',
                'The request is not ready for approval.'
            );
        }

        return $this->validateRequest(
            $request,
            $issues
        );
    }

    /**
     * Validate an approved request before synchronization.
     */
    public function validateForSynchronization(
        HrisSyncRequest $request
    ): array {
        $issues = [];

        if (!$request->canBeSynchronized()) {
            $this->addIssue(
                $issues,
                'REQUEST_NOT_APPROVED',
                'The request must be approved before synchronization.'
            );
        }

        return $this->validateRequest(
            $request,
            $issues
        );
    }

    /**
     * Validate the source and payroll requirements.
     */
    private function validateRequest(
        HrisSyncRequest $request,
        array $issues
    ): array {
        $sourceValidation =
            $this->sourceValidationService
                ->validate($request);

        if (!$sourceValidation['valid']) {
            $this->addIssue(
                $issues,
                $sourceValidation['reason']
                ?? 'INVALID_HRIS_SOURCE',
                'The HRIS source could not be validated.'
            );

            return $this->result($issues);
        }

        $snapshot = $request->source_snapshot;

        if (!is_array($snapshot)) {
            $this->addIssue(
                $issues,
                'INVALID_SOURCE_SNAPSHOT',
                'The source snapshot is invalid.'
            );

            return $this->result($issues);
        }

        $employee = $snapshot['employee'] ?? null;
        $appointment = $snapshot['appointment'] ?? null;

        if (!is_array($employee)) {
            $this->addIssue(
                $issues,
                'MISSING_EMPLOYEE_SNAPSHOT',
                'Employee information is unavailable.'
            );

            return $this->result($issues);
        }

        $this->validateEmployee(
            $employee,
            $issues
        );

        if (
            in_array(
                $request->request_type,
                self::APPOINTMENT_REQUIRED_TYPES,
                true
            ) &&
            !is_array($appointment)
        ) {
            $this->addIssue(
                $issues,
                'MISSING_APPOINTMENT_SNAPSHOT',
                'An appointment is required for this request.'
            );
        }

        if ($appointment !== null) {
            if (!is_array($appointment)) {
                $this->addIssue(
                    $issues,
                    'INVALID_APPOINTMENT_SNAPSHOT',
                    'The appointment snapshot is invalid.'
                );
            } else {
                $this->validateAppointment(
                    $appointment,
                    $employee,
                    $issues
                );
            }
        }

        return $this->result($issues);
    }

    /**
     * Validate required employee information.
     */
    private function validateEmployee(
        array $employee,
        array &$issues
    ): void {
        $requiredFields = [
            'employee_no',
            'first_name',
            'last_name',
        ];

        foreach ($requiredFields as $field) {
            $value = $employee[$field] ?? null;

            if (
                !is_string($value) ||
                trim($value) === ''
            ) {
                $this->addIssue(
                    $issues,
                    'MISSING_EMPLOYEE_FIELD',
                    "Required employee field: {$field}."
                );
            }
        }

        if (
            !$this->isPositiveInteger(
                $employee['hris_employee_id'] ?? null
            )
        ) {
            $this->addIssue(
                $issues,
                'INVALID_HRIS_EMPLOYEE_ID',
                'The HRIS employee identifier is invalid.'
            );
        }

        if (
            !$this->isPositiveInteger(
                $employee['hris_status_id'] ?? null
            )
        ) {
            $this->addIssue(
                $issues,
                'INVALID_EMPLOYEE_STATUS',
                'The employee status is invalid.'
            );
        }

        if (
            ($employee['status']['is_separated'] ?? null)
            !== false
        ) {
            $this->addIssue(
                $issues,
                'EMPLOYEE_STATUS_NOT_ELIGIBLE',
                'The employee must have a verified non-separated status.'
            );
        }

        foreach (
            ['original_hire_date', 'separation_date']
            as $field
        ) {
            $value = $employee[$field] ?? null;

            if (
                $value !== null &&
                !$this->isValidDate($value)
            ) {
                $this->addIssue(
                    $issues,
                    'INVALID_EMPLOYEE_DATE',
                    "Invalid employee date: {$field}."
                );
            }
        }
    }

    /**
     * Validate appointment payroll requirements.
     */
    private function validateAppointment(
        array $appointment,
        array $employee,
        array &$issues
    ): void {
        if (
            ($appointment['hris_employee_id'] ?? null)
            !==
            ($employee['hris_employee_id'] ?? null)
        ) {
            $this->addIssue(
                $issues,
                'APPOINTMENT_EMPLOYEE_MISMATCH',
                'The appointment belongs to another employee.'
            );
        }

        $requiredIdentifiers = [
            'hris_appointment_id',
            'nature_id',
            'type_id',
            'department_id',
            'position_id',
        ];

        foreach ($requiredIdentifiers as $field) {
            if (
                !$this->isPositiveInteger(
                    $appointment[$field] ?? null
                )
            ) {
                $this->addIssue(
                    $issues,
                    'INVALID_APPOINTMENT_REFERENCE',
                    "Invalid appointment reference: {$field}."
                );
            }
        }

        $references = [
            'employment_nature' => 'nature_id',
            'appointment_type' => 'type_id',
            'department' => 'department_id',
            'position' => 'position_id',
        ];

        foreach ($references as $reference => $field) {
            $data = $appointment[$reference] ?? null;

            if (
                !is_array($data) ||
                !$this->isPositiveInteger(
                    $data['id'] ?? null
                ) ||
                ($data['id'] ?? null) !==
                ($appointment[$field] ?? null)
            ) {
                $this->addIssue(
                    $issues,
                    'INVALID_APPOINTMENT_REFERENCE_DATA',
                    "Invalid reference data: {$reference}."
                );
            }
        }

        if (
            ($appointment['is_current'] ?? null)
            !== true
        ) {
            $this->addIssue(
                $issues,
                'APPOINTMENT_NOT_CURRENT',
                'The HRIS appointment is no longer current.'
            );
        }

        if (
            !$this->isValidSalaryRate(
                $appointment['salary_rate'] ?? null
            )
        ) {
            $this->addIssue(
                $issues,
                'INVALID_SALARY_RATE',
                'The salary rate must be a positive decimal amount.'
            );
        }

        if (
            !in_array(
                $appointment['salary_period'] ?? null,
                self::ALLOWED_RATE_PERIODS,
                true
            )
        ) {
            $this->addIssue(
                $issues,
                'INVALID_RATE_PERIOD',
                'The salary rate period must be daily or monthly.'
            );
        }

        if (
            !in_array(
                $appointment['pay_schedule'] ?? null,
                self::ALLOWED_PAY_SCHEDULES,
                true
            )
        ) {
            $this->addIssue(
                $issues,
                'INVALID_PAY_SCHEDULE',
                'The payroll schedule is invalid.'
            );
        }

        $this->validateAppointmentDates(
            $appointment,
            $issues
        );
    }

    /**
     * Validate official appointment dates.
     */
    private function validateAppointmentDates(
        array $appointment,
        array &$issues
    ): void {
        $effectiveDate =
            $appointment['effective_date'] ?? null;

        $endDate =
            $appointment['end_date'] ?? null;

        if (!$this->isValidDate($effectiveDate)) {
            $this->addIssue(
                $issues,
                'INVALID_EFFECTIVE_DATE',
                'A valid appointment effective date is required.'
            );
        }

        $optionalDates = [
            'assumption_date',
            'csc_approval_date',
            'end_date',
            'step_date',
        ];

        foreach ($optionalDates as $field) {
            $value = $appointment[$field] ?? null;

            if (
                $value !== null &&
                !$this->isValidDate($value)
            ) {
                $this->addIssue(
                    $issues,
                    'INVALID_APPOINTMENT_DATE',
                    "Invalid appointment date: {$field}."
                );
            }
        }

        if (
            $this->isValidDate($effectiveDate) &&
            $this->isValidDate($endDate) &&
            $endDate < $effectiveDate
        ) {
            $this->addIssue(
                $issues,
                'INVALID_APPOINTMENT_DATE_RANGE',
                'The appointment end date precedes its effective date.'
            );
        }
    }

    /**
     * Validate a positive identifier.
     */
    private function isPositiveInteger(
        mixed $value
    ): bool {
        return is_int($value) && $value > 0;
    }

    /**
     * Validate a DECIMAL(12,2) salary rate
     * without floating-point arithmetic.
     */
    private function isValidSalaryRate(
        mixed $value
    ): bool {
        if (!is_string($value)) {
            return false;
        }

        if (
            !preg_match(
                '/\A\d{1,10}\.\d{2}\z/',
                $value
            )
        ) {
            return false;
        }

        return preg_match(
            '/[1-9]/',
            $value
        ) === 1;
    }

    /**
     * Validate a strict YYYY-MM-DD date.
     */
    private function isValidDate(
        mixed $value
    ): bool {
        if (
            !is_string($value) ||
            !preg_match(
                '/\A\d{4}-\d{2}-\d{2}\z/',
                $value
            )
        ) {
            return false;
        }

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $value
        );

        return $date !== false &&
            $date->format('Y-m-d') === $value;
    }

    /**
     * Append a structured validation issue.
     */
    private function addIssue(
        array &$issues,
        string $code,
        string $message
    ): void {
        $issues[] = [
            'code' => $code,
            'message' => $message,
        ];
    }

    /**
     * Build a standardized validation result.
     */
    private function result(
        array $issues
    ): array {
        return [
            'valid' => empty($issues),
            'issue_count' => count($issues),
            'issues' => $issues,
            'checked_at' => now()->toIso8601String(),
        ];
    }
}