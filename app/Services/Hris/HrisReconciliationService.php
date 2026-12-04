<?php

namespace App\Services\Hris;

use Generator;
use LogicException;

class HrisReconciliationService
{
    public function __construct(
        private readonly EmployeeChangeDetectionService $employeeDetection,
        private readonly AppointmentChangeDetectionService $appointmentDetection,
        private readonly HrisChangeClassificationService $classificationService,
        private readonly HrisPreviousSnapshotService $previousSnapshotService,
        private readonly HrisSourceHashService $hashService,
    ) {
    }

    /**
     * Scan and reconcile employee and appointment changes.
     *
     * This operation does not perform database writes.
     */
    public function scan(
        int $chunkSize = 200
    ): Generator {
        $employees = [];

        foreach (
            $this->employeeDetection->scan($chunkSize)
            as $detection
        ) {
            $id = $detection['hris_employee_id'];

            if (isset($employees[$id])) {
                throw new LogicException(
                    'Duplicate employee detection result. '
                    . 'Run detection again.'
                );
            }

            $employees[$id] = $detection;
        }

        $appointments = [];

        foreach (
            $this->appointmentDetection->scan($chunkSize)
            as $detection
        ) {
            $appointments[
                $detection['hris_employee_id']
            ][] = $detection;
        }

        $employeeIds = array_unique(array_merge(
            array_keys($employees),
            array_keys($appointments)
        ));

        sort($employeeIds, SORT_NUMERIC);

        foreach ($employeeIds as $hrisEmployeeId) {
            $employee = $employees[$hrisEmployeeId] ?? null;

            $employeeAppointments =
                $appointments[$hrisEmployeeId] ?? [];

            if ($employee === null) {
                yield $this->investigation(
                    hrisEmployeeId: $hrisEmployeeId,
                    employee: null,
                    appointments: $employeeAppointments,
                    issues: [
                        'EMPLOYEE_DETECTION_UNAVAILABLE',
                    ]
                );

                continue;
            }

            yield from $this->reconcile(
                $employee,
                $employeeAppointments
            );
        }
    }

    /**
     * Reconcile detection results for one employee.
     */
    public function reconcile(
        array $employee,
        array $appointments
    ): Generator {
        $hrisEmployeeId = $employee['hris_employee_id'];

        foreach ($appointments as $appointment) {
            if (
                $appointment['hris_employee_id']
                !== $hrisEmployeeId
            ) {
                throw new LogicException(
                    'Appointment belongs to a different employee.'
                );
            }

            if (
                $appointment['employee_id']
                !== $employee['employee_id']
            ) {
                yield $this->investigation(
                    $hrisEmployeeId,
                    $employee,
                    $appointments,
                    ['LOCAL_EMPLOYEE_CONTEXT_CHANGED']
                );

                return;
            }
        }

        // Missing source records require investigation.

        if (
            $employee['result'] ===
            EmployeeChangeDetectionService::RESULT_MISSING_SOURCE
        ) {
            yield $this->investigation(
                $hrisEmployeeId,
                $employee,
                $appointments,
                ['MISSING_HRIS_EMPLOYEE']
            );

            return;
        }

        $currentAppointments = array_values(
            array_filter(
                $appointments,
                fn(array $appointment) =>
                    $appointment['is_current'] === true
            )
        );

        if (count($currentAppointments) > 1) {
            yield $this->investigation(
                $hrisEmployeeId,
                $employee,
                $appointments,
                ['MULTIPLE_CURRENT_APPOINTMENTS']
            );

            return;
        }

        $currentAppointment =
            $currentAppointments[0] ?? null;

        // Separation takes priority over normal onboarding
        // or appointment updates.

        if ($employee['is_separated'] === true) {
            if (
                $employee['result'] !==
                EmployeeChangeDetectionService::RESULT_UNCHANGED
                || $currentAppointment !== null
            ) {
                yield $this->investigation(
                    $hrisEmployeeId,
                    $employee,
                    $appointments,
                    ['EMPLOYEE_SEPARATED'],
                    'separation'
                );
            }

            return;
        }

        // Initial employee onboarding.

        if (
            $employee['result'] ===
            EmployeeChangeDetectionService::RESULT_NEW
        ) {
            if ($currentAppointment === null) {
                yield $this->investigation(
                    $hrisEmployeeId,
                    $employee,
                    $appointments,
                    ['NEW_EMPLOYEE_WITHOUT_CURRENT_APPOINTMENT']
                );

                return;
            }

            $classification = $this->classificationService
                ->classifyAppointment($currentAppointment);

            if (
                ($classification['request_type'] ?? null)
                === 'separation'
            ) {
                yield $this->investigation(
                    $hrisEmployeeId,
                    $employee,
                    $appointments,
                    ['SEPARATION_APPOINTMENT'],
                    'separation'
                );

                return;
            }

            yield $this->candidate(
                requestType: 'new_employee',
                employee: $employee,
                appointment: $currentAppointment,
                previousSnapshot: null,
                classifications: [
                    'employee' => 'new_employee',
                    'appointment' => 'new_appointment',
                ]
            );

            return;
        }

        // Resolve the previously approved employee snapshot.

        $previousEmployee =
            $this->previousSnapshotService
                ->resolveForEmployeeDetection($employee);

        if ($previousEmployee === null) {
            yield $this->investigation(
                $hrisEmployeeId,
                $employee,
                $appointments,
                ['PREVIOUS_EMPLOYEE_SNAPSHOT_UNAVAILABLE']
            );

            return;
        }

        $employeeClassification =
            $this->classificationService->classifyEmployee(
                $employee,
                $previousEmployee
            );

        $appointmentClassification = null;

        if ($currentAppointment !== null) {
            $previousCombined =
                $this->previousSnapshotService
                    ->resolveForAppointmentDetection(
                        $currentAppointment
                    );

            if (
                ($previousCombined['employee'] ?? null)
                !== $previousEmployee
            ) {
                // Compare hashes rather than relying on
                // associative array ordering.

                $resolvedEmployee =
                    $previousCombined['employee'] ?? null;

                if (
                    !is_array($resolvedEmployee) ||
                    !$this->hashService->matches(
                        $this->hashService->hashEmployee(
                            $previousEmployee
                        ),
                        $this->hashService->hashEmployee(
                            $resolvedEmployee
                        )
                    )
                ) {
                    yield $this->investigation(
                        $hrisEmployeeId,
                        $employee,
                        $appointments,
                        ['APPROVED_BASELINE_CHANGED']
                    );

                    return;
                }
            }

            $currentAppointment['previous_snapshot'] =
                $previousCombined['appointment'] ?? null;

            $appointmentClassification =
                $this->classificationService
                    ->classifyAppointment(
                        $currentAppointment
                    );
        }

        // Explicit separation appointments require
        // special handling.

        if (
            ($appointmentClassification['request_type'] ?? null)
            === 'separation'
        ) {
            yield $this->investigation(
                $hrisEmployeeId,
                $employee,
                $appointments,
                ['SEPARATION_APPOINTMENT'],
                'separation'
            );

            return;
        }

        // Consolidate simultaneous employee and
        // appointment changes.

        if ($appointmentClassification !== null) {
            $requestType =
                $appointmentClassification['request_type'];

            if (
                ($employeeClassification['request_type'] ?? null)
                === 'status_change'
            ) {
                $requestType = 'status_change';
            }

            yield $this->candidate(
                requestType: $requestType,
                employee: $employee,
                appointment: $currentAppointment,
                previousSnapshot: $previousCombined,
                classifications: [
                    'employee' =>
                        $employeeClassification['request_type']
                        ?? null,

                    'appointment' =>
                        $appointmentClassification['request_type'],
                ],
                issues: array_merge(
                    $employeeClassification['data_issues'] ?? [],
                    $appointmentClassification['data_issues'] ?? []
                )
            );
        } elseif ($employeeClassification !== null) {
            // Employee-only change.
            // Do not include an unchanged appointment
            // in the synchronization scope.

            yield $this->candidate(
                requestType:
                $employeeClassification['request_type'],

                employee: $employee,

                appointment: null,

                previousSnapshot: [
                    'schema_version' =>
                        HrisSnapshotService::SCHEMA_VERSION,

                    'employee' => $previousEmployee,

                    'appointment' => null,
                ],

                classifications: [
                    'employee' =>
                        $employeeClassification['request_type'],

                    'appointment' => null,
                ],

                issues:
                $employeeClassification['data_issues']
            );
        }

        // Handle historical or missing appointments
        // that are not covered by a replacement.

        foreach ($appointments as $appointment) {
            if ($appointment['is_current'] === true) {
                continue;
            }

            $coveredByReplacement =
                $currentAppointment !== null &&
                $currentAppointment['result'] ===
                AppointmentChangeDetectionService::RESULT_REPLACEMENT &&
                $appointment['approval_id'] !== null &&
                $appointment['approval_id'] ===
                $currentAppointment['approval_id'] &&
                $appointment['hris_appointment_id'] ===
                $currentAppointment['previous_hris_appointment_id'];

            if (
                $coveredByReplacement &&
                $appointment['result'] ===
                AppointmentChangeDetectionService::RESULT_NO_LONGER_CURRENT
            ) {
                continue;
            }

            yield $this->investigation(
                $hrisEmployeeId,
                $employee,
                [$appointment],
                array_merge(
                    $appointment['data_issues'] ?? [],
                    [
                        $appointment['result'] ===
                        AppointmentChangeDetectionService::RESULT_MISSING_SOURCE
                        ? 'MISSING_HRIS_APPOINTMENT'
                        : 'APPOINTMENT_NO_LONGER_CURRENT',
                    ]
                )
            );
        }
    }

    /**
     * Build a reconciled synchronization candidate.
     */
    private function candidate(
        string $requestType,
        array $employee,
        ?array $appointment,
        ?array $previousSnapshot,
        array $classifications,
        array $issues = []
    ): array {
        $snapshot = [
            'schema_version' =>
                HrisSnapshotService::SCHEMA_VERSION,

            'employee' => $employee['source_snapshot'],

            'appointment' =>
                $appointment['source_snapshot'] ?? null,
        ];

        $issues = array_values(array_unique(array_merge(
            $issues,
            $appointment['data_issues'] ?? []
        )));

        return [
            'kind' => 'sync_candidate',

            'request_type' => $requestType,

            'hris_employee_id' =>
                $employee['hris_employee_id'],

            'hris_appointment_id' =>
                $appointment['hris_appointment_id'] ?? null,

            'employee_id' => $employee['employee_id'],

            'previous_approval_id' =>
                $appointment['approval_id'] ?? null,

            'previous_employee_hash' =>
                $employee['previous_hash'],

            'previous_appointment_hash' =>
                $appointment['previous_hash'] ?? null,

            'previous_snapshot' => $previousSnapshot,

            'source_snapshot' => $snapshot,

            'source_hash' =>
                $this->hashService->hashCombined($snapshot),

            'classifications' => $classifications,

            'data_issues' => $issues,

            'requires_investigation' => !empty($issues),

            'requires_review' => true,
        ];
    }

    /**
     * Build an investigation result.
     *
     * Investigation results must not be automatically
     * passed to normal synchronization persistence.
     */
    private function investigation(
        int $hrisEmployeeId,
        ?array $employee,
        array $appointments,
        array $issues,
        string $requestType = 'appointment_update'
    ): array {
        return [
            'kind' => 'investigation',

            'request_type' => $requestType,

            'hris_employee_id' => $hrisEmployeeId,

            'employee_id' =>
                $employee['employee_id'] ?? null,

            'employee_detection' => $employee,

            'appointment_detections' => $appointments,

            'data_issues' => array_values(
                array_unique($issues)
            ),

            'requires_investigation' => true,

            'requires_review' => true,
        ];
    }

    /**
     * Return aggregate reconciliation statistics.
     */
    public function summarize(
        int $chunkSize = 200
    ): array {
        $summary = [
            'total_results' => 0,
            'sync_candidates' => 0,
            'investigations' => 0,
            'candidates_with_data_issues' => 0,
            'request_types' => [],
        ];

        foreach ($this->scan($chunkSize) as $result) {
            $summary['total_results']++;

            if ($result['kind'] === 'investigation') {
                $summary['investigations']++;

                continue;
            }

            $summary['sync_candidates']++;

            if (!empty($result['data_issues'])) {
                $summary['candidates_with_data_issues']++;
            }

            $type = $result['request_type'];

            $summary['request_types'][$type] =
                ($summary['request_types'][$type] ?? 0) + 1;
        }

        ksort($summary['request_types']);

        return $summary;
    }
}