<?php

namespace App\Services\Hris;

use InvalidArgumentException;

class HrisChangeClassificationService
{
    public const TYPE_NEW_EMPLOYEE = 'new_employee';

    public const TYPE_EMPLOYEE_UPDATE = 'employee_update';

    public const TYPE_NEW_APPOINTMENT = 'new_appointment';

    public const TYPE_CONTRACT_RENEWAL = 'contract_renewal';

    public const TYPE_SALARY_ADJUSTMENT = 'salary_adjustment';

    public const TYPE_PROMOTION = 'promotion';

    public const TYPE_TRANSFER = 'transfer';

    public const TYPE_APPOINTMENT_UPDATE = 'appointment_update';

    public const TYPE_SEPARATION = 'separation';

    public const TYPE_STATUS_CHANGE = 'status_change';

    /**
     * Classify an employee detection result.
     */
    public function classifyEmployee(
        array $detection,
        ?array $previousSnapshot = null
    ): ?array {
        $result = $detection['result'] ?? null;

        if (
            $result ===
            EmployeeChangeDetectionService::RESULT_UNCHANGED
        ) {
            return null;
        }

        if (
            $result ===
            EmployeeChangeDetectionService::RESULT_MISSING_SOURCE
        ) {
            return $this->classification(
                type: self::TYPE_STATUS_CHANGE,
                changes: [],
                issues: ['MISSING_HRIS_EMPLOYEE'],
                requiresInvestigation: true
            );
        }

        $current = $detection['source_snapshot'] ?? null;

        if (!is_array($current)) {
            throw new InvalidArgumentException(
                'Employee source snapshot is missing.'
            );
        }

        $changes = $previousSnapshot !== null
            ? $this->diff($previousSnapshot, $current)
            : [];

        // Separation takes precedence over other changes.

        if (
            ($current['status']['is_separated'] ?? false)
            === true
        ) {
            return $this->classification(
                type: self::TYPE_SEPARATION,
                changes: $changes
            );
        }

        if (
            $result ===
            EmployeeChangeDetectionService::RESULT_NEW
        ) {
            return $this->classification(
                type: self::TYPE_NEW_EMPLOYEE,
                changes: []
            );
        }

        if (
            $result !==
            EmployeeChangeDetectionService::RESULT_CHANGED
        ) {
            throw new InvalidArgumentException(
                'Unsupported employee detection result.'
            );
        }

        if ($previousSnapshot === null) {
            return $this->classification(
                type: self::TYPE_EMPLOYEE_UPDATE,
                changes: [],
                issues: ['PREVIOUS_SNAPSHOT_UNAVAILABLE'],
                requiresInvestigation: true
            );
        }

        if (
            $this->hasAnyChange($changes, [
                'hris_status_id',
                'status.id',
                'status.code',
                'status.is_separated',
                'separation_date',
            ])
        ) {
            return $this->classification(
                type: self::TYPE_STATUS_CHANGE,
                changes: $changes
            );
        }

        return $this->classification(
            type: self::TYPE_EMPLOYEE_UPDATE,
            changes: $changes
        );
    }

    /**
     * Classify an appointment detection result.
     */
    public function classifyAppointment(
        array $detection
    ): ?array {
        $result = $detection['result'] ?? null;

        if (
            $result ===
            AppointmentChangeDetectionService::RESULT_UNCHANGED
        ) {
            return null;
        }

        $issues = $detection['data_issues'] ?? [];

        if (
            $result ===
            AppointmentChangeDetectionService::RESULT_MISSING_SOURCE
        ) {
            return $this->classification(
                type: self::TYPE_APPOINTMENT_UPDATE,
                changes: [],
                issues: array_merge(
                    $issues,
                    ['MISSING_HRIS_APPOINTMENT']
                ),
                requiresInvestigation: true
            );
        }

        $current = $detection['source_snapshot'] ?? null;

        $previous = $detection['previous_snapshot'] ?? null;

        if (!is_array($current)) {
            throw new InvalidArgumentException(
                'Appointment source snapshot is missing.'
            );
        }

        $changes = is_array($previous)
            ? $this->diff($previous, $current)
            : [];

        // An explicit separation action.

        if (
            ($current['appointment_type']['category'] ?? null)
            === 'SEPARATION'
        ) {
            return $this->classification(
                type: self::TYPE_SEPARATION,
                changes: $changes,
                issues: $issues
            );
        }

        if (
            $result ===
            AppointmentChangeDetectionService::RESULT_NO_LONGER_CURRENT
        ) {
            return $this->classification(
                type: self::TYPE_APPOINTMENT_UPDATE,
                changes: $changes,
                issues: array_merge(
                    $issues,
                    ['APPOINTMENT_NO_LONGER_CURRENT']
                ),
                requiresInvestigation: true
            );
        }

        if (
            $result ===
            AppointmentChangeDetectionService::RESULT_NEW
        ) {
            return $this->classification(
                type: self::TYPE_NEW_APPOINTMENT,
                changes: [],
                issues: $issues
            );
        }

        if (
            !in_array($result, [
                AppointmentChangeDetectionService::RESULT_CHANGED,
                AppointmentChangeDetectionService::RESULT_REPLACEMENT,
            ], true)
        ) {
            throw new InvalidArgumentException(
                'Unsupported appointment detection result.'
            );
        }

        if (!is_array($previous)) {
            return $this->classification(
                type: self::TYPE_APPOINTMENT_UPDATE,
                changes: [],
                issues: array_merge(
                    $issues,
                    ['PREVIOUS_SNAPSHOT_UNAVAILABLE']
                ),
                requiresInvestigation: true
            );
        }

        $types = [];

        if ($this->isPromotion($previous, $current)) {
            $types[] = self::TYPE_PROMOTION;
        }

        if (
            $this->hasAnyChange($changes, [
                'department_id',
                'assigned_department_id',
                'division_id',
                'assigned_office_text',
            ])
        ) {
            $types[] = self::TYPE_TRANSFER;
        }

        if ($this->isContractRenewal($previous, $current)) {
            $types[] = self::TYPE_CONTRACT_RENEWAL;
        }

        if (
            $this->hasAnyChange($changes, [
                'salary_rate',
                'salary_period',
                'salary_grade',
                'step',
            ])
        ) {
            $types[] = self::TYPE_SALARY_ADJUSTMENT;
        }

        if (empty($types)) {
            $types[] = self::TYPE_APPOINTMENT_UPDATE;
        }

        return $this->classification(
            type: $types[0],
            changes: $changes,
            issues: $issues,
            relatedTypes: array_slice($types, 1)
        );
    }

    /**
     * Determine whether an appointment change
     * is a potential promotion.
     */
    private function isPromotion(
        array $previous,
        array $current
    ): bool {
        $previousGrade = $previous['salary_grade'] ?? null;

        $currentGrade = $current['salary_grade'] ?? null;

        if (
            !is_int($previousGrade) ||
            !is_int($currentGrade)
        ) {
            return false;
        }

        return
            ($previous['position_id'] ?? null) !==
            ($current['position_id'] ?? null) &&
            $currentGrade > $previousGrade;
    }

    /**
     * Determine whether a contractual appointment
     * appears to have been renewed or extended.
     */
    private function isContractRenewal(
        array $previous,
        array $current
    ): bool {
        $previousNature =
            $previous['employment_nature']['code'] ?? null;

        $currentNature =
            $current['employment_nature']['code'] ?? null;

        if (
            !in_array($currentNature, [
                'JO',
                'COS',
                'CASUAL',
            ], true)
        ) {
            return false;
        }

        if ($previousNature !== $currentNature) {
            return false;
        }

        if (
            ($previous['position_id'] ?? null) !==
            ($current['position_id'] ?? null)
        ) {
            return false;
        }

        $previousEnd = $previous['end_date'] ?? null;

        $currentEnd = $current['end_date'] ?? null;

        if (
            !is_string($previousEnd) ||
            !is_string($currentEnd)
        ) {
            return false;
        }

        return $currentEnd > $previousEnd;
    }

    /**
     * Recursively compare two normalized snapshots.
     */
    public function diff(
        array $previous,
        array $current,
        string $prefix = ''
    ): array {
        $changes = [];

        $keys = array_unique(array_merge(
            array_keys($previous),
            array_keys($current)
        ));

        sort($keys, SORT_STRING);

        foreach ($keys as $key) {
            $path = $prefix === ''
                ? (string) $key
                : "{$prefix}.{$key}";

            $beforeExists = array_key_exists(
                $key,
                $previous
            );

            $afterExists = array_key_exists(
                $key,
                $current
            );

            $before = $previous[$key] ?? null;

            $after = $current[$key] ?? null;

            if (
                $beforeExists &&
                $afterExists &&
                is_array($before) &&
                is_array($after)
            ) {
                $changes = array_merge(
                    $changes,
                    $this->diff(
                        $before,
                        $after,
                        $path
                    )
                );

                continue;
            }

            if (
                $beforeExists !== $afterExists ||
                $before !== $after
            ) {
                $changes[$path] = [
                    'previous' => $before,
                    'current' => $after,
                    'previous_exists' => $beforeExists,
                    'current_exists' => $afterExists,
                ];
            }
        }

        return $changes;
    }

    /**
     * Check whether any specified fields changed.
     */
    private function hasAnyChange(
        array $changes,
        array $fields
    ): bool {
        foreach ($fields as $field) {
            if (array_key_exists($field, $changes)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build the standardized classification result.
     */
    private function classification(
        string $type,
        array $changes,
        array $issues = [],
        array $relatedTypes = [],
        bool $requiresInvestigation = false
    ): array {
        return [
            'request_type' => $type,

            'related_types' => array_values(
                array_unique($relatedTypes)
            ),

            'changes' => $changes,

            'changed_fields' => array_keys($changes),

            'change_count' => count($changes),

            'data_issues' => array_values(
                array_unique($issues)
            ),

            'requires_investigation' =>
                $requiresInvestigation || !empty($issues),

            'requires_review' => true,
        ];
    }
}