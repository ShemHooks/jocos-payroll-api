<?php

namespace App\Services\Hris;

use App\Models\Appointment as PayrollAppointment;
use App\Models\Employee as PayrollEmployee;
use App\Models\Hris\Appointment as HrisAppointment;
use Generator;
use InvalidArgumentException;
use LogicException;

class AppointmentChangeDetectionService
{
    public const RESULT_NEW = 'new_appointment';

    public const RESULT_CHANGED = 'appointment_changed';

    public const RESULT_UNCHANGED = 'unchanged';

    public const RESULT_REPLACEMENT = 'replacement_appointment';

    public const RESULT_MISSING_SOURCE = 'missing_source';

    public const RESULT_NO_LONGER_CURRENT = 'no_longer_current';

    public function __construct(
        private readonly HrisSnapshotService $snapshotService,
        private readonly HrisSourceHashService $hashService,
    ) {
    }

    /**
     * Detect changes for a single HRIS appointment.
     */
    public function detect(
        HrisAppointment $appointment
    ): array {
        $employee = PayrollEmployee::query()
            ->where(
                'hris_employee_id',
                $appointment->employee_id
            )
            ->first();

        $approval = null;

        if ($employee !== null) {
            $approval = $this->findApproval(
                $employee,
                $appointment
            );
        }

        return $this->compare(
            $appointment,
            $employee,
            $approval
        );
    }

    /**
     * Compare a source appointment against its latest
     * Accounting-approved payroll appointment.
     *
     * The approved baseline may be scheduled or active.
     */
    public function compare(
        HrisAppointment $appointment,
        ?PayrollEmployee $employee,
        ?PayrollAppointment $approval
    ): array {
        $this->validateIdentifiers(
            $appointment,
            $employee,
            $approval
        );

        $snapshot = $this->snapshotService
            ->buildAppointment($appointment);

        $currentHash = $this->hashService
            ->hashAppointment($snapshot);

        $previousHash = $approval?->source_hash;

        if ($approval === null) {
            $result = self::RESULT_NEW;
        } elseif (
            (int) $approval->hris_appointment_id !==
            (int) $appointment->id
        ) {
            $result = self::RESULT_REPLACEMENT;
        } elseif (!$appointment->is_current) {
            $result = self::RESULT_NO_LONGER_CURRENT;
        } elseif (
            $this->hashService->matches(
                (string) $previousHash,
                $currentHash
            )
        ) {
            $result = self::RESULT_UNCHANGED;
        } else {
            $result = self::RESULT_CHANGED;
        }

        return [
            'result' => $result,

            'hris_employee_id' =>
                (int) $appointment->employee_id,

            'hris_appointment_id' =>
                (int) $appointment->id,

            'employee_id' => $employee !== null
                ? (int) $employee->id
                : null,

            'approval_id' => $approval?->id,

            'previous_hris_appointment_id' =>
                $approval?->hris_appointment_id,

            'previous_hash' => $previousHash,

            'current_hash' => $currentHash,

            'previous_snapshot' =>
                $approval?->approved_snapshot,

            'source_snapshot' => $snapshot,

            'is_current' =>
                (bool) $appointment->is_current,

            'data_issues' =>
                $appointment->getPayrollDataIssues(),

            'requires_review' =>
                $result !== self::RESULT_UNCHANGED,
        ];
    }

    /**
     * Scan current HRIS appointments and approved
     * local appointment baselines in batches.
     */
    public function scan(
        int $chunkSize = 200
    ): Generator {
        $this->validateChunkSize($chunkSize);

        /*
        |--------------------------------------------------------------------------
        | First pass: Current HRIS appointments
        |--------------------------------------------------------------------------
        */

        $query = HrisAppointment::query()
            ->current()
            ->withPayrollReferences();

        foreach (
            $query->lazyById($chunkSize)->chunk($chunkSize)
            as $appointments
        ) {
            $employees = PayrollEmployee::query()
                ->whereIn(
                    'hris_employee_id',
                    $appointments
                        ->pluck('employee_id')
                        ->unique()
                        ->all()
                )
                ->get()
                ->keyBy('hris_employee_id');

            $approvals = PayrollAppointment::query()
                ->approvedBaseline()
                ->whereIn(
                    'employee_id',
                    $employees->pluck('id')->all()
                )
                ->get()
                ->groupBy('employee_id');

            foreach ($appointments as $appointment) {
                $employee = $employees->get(
                    $appointment->employee_id
                );

                $approval = null;

                if ($employee !== null) {
                    $approval = $this->selectApproval(
                        $appointment,
                        $approvals->get(
                            $employee->id,
                            collect()
                        )
                    );
                }

                yield $this->compare(
                    $appointment,
                    $employee,
                    $approval
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Second pass: Missing or non-current HRIS appointments
        |--------------------------------------------------------------------------
        */

        $approvalQuery = PayrollAppointment::query()
            ->approvedBaseline()
            ->with('employee');

        foreach (
            $approvalQuery
                ->lazyById($chunkSize)
                ->chunk($chunkSize)
            as $approvals
        ) {
            $appointments = HrisAppointment::query()
                ->withPayrollReferences()
                ->whereIn(
                    'id',
                    $approvals
                        ->pluck('hris_appointment_id')
                        ->unique()
                        ->all()
                )
                ->get()
                ->keyBy('id');

            foreach ($approvals as $approval) {
                $appointment = $appointments->get(
                    $approval->hris_appointment_id
                );

                $employee = $approval->employee;

                if ($employee === null) {
                    throw new LogicException(
                        'Approved appointment has no local employee.'
                    );
                }

                if ($appointment === null) {
                    yield $this->missingSource(
                        $employee,
                        $approval
                    );

                    continue;
                }

                // Current appointments were already
                // evaluated during the first pass.

                if ($appointment->is_current) {
                    continue;
                }

                yield $this->compare(
                    $appointment,
                    $employee,
                    $approval
                );
            }
        }
    }

    /**
     * Return aggregate detection statistics.
     */
    public function summarize(
        int $chunkSize = 200
    ): array {
        $summary = [
            'scanned' => 0,
            'new_appointments' => 0,
            'changed_appointments' => 0,
            'unchanged_appointments' => 0,
            'replacement_appointments' => 0,
            'missing_source' => 0,
            'no_longer_current' => 0,
            'appointments_with_data_issues' => 0,
            'requires_review' => 0,
        ];

        foreach ($this->scan($chunkSize) as $result) {
            $summary['scanned']++;

            match ($result['result']) {
                self::RESULT_NEW =>
                    $summary['new_appointments']++,

                self::RESULT_CHANGED =>
                    $summary['changed_appointments']++,

                self::RESULT_UNCHANGED =>
                    $summary['unchanged_appointments']++,

                self::RESULT_REPLACEMENT =>
                    $summary['replacement_appointments']++,

                self::RESULT_MISSING_SOURCE =>
                    $summary['missing_source']++,

                self::RESULT_NO_LONGER_CURRENT =>
                    $summary['no_longer_current']++,
            };

            if (!empty($result['data_issues'])) {
                $summary['appointments_with_data_issues']++;
            }

            if ($result['requires_review']) {
                $summary['requires_review']++;
            }
        }

        return $summary;
    }

    /**
     * Retrieve the latest approved appointment baseline.
     */
    private function findApproval(
        PayrollEmployee $employee,
        HrisAppointment $appointment
    ): ?PayrollAppointment {
        $approvals = PayrollAppointment::query()
            ->approvedBaseline()
            ->where('employee_id', $employee->id)
            ->get();

        return $this->selectApproval(
            $appointment,
            $approvals
        );
    }

    /**
     * Select the single approved baseline.
     *
     * A different HRIS appointment ID represents
     * a potential appointment replacement.
     */
    private function selectApproval(
        HrisAppointment $appointment,
        iterable $approvals
    ): ?PayrollAppointment {
        $approvals = collect($approvals);

        if ($approvals->isEmpty()) {
            return null;
        }

        if ($approvals->count() > 1) {
            throw new LogicException(
                'Multiple approved appointment baselines exist '
                . 'for HRIS employee '
                . $appointment->employee_id
                . '.'
            );
        }

        return $approvals->first();
    }

    /**
     * Report a missing HRIS appointment.
     */
    private function missingSource(
        PayrollEmployee $employee,
        PayrollAppointment $approval
    ): array {
        return [
            'result' => self::RESULT_MISSING_SOURCE,

            'hris_employee_id' =>
                (int) $employee->hris_employee_id,

            'hris_appointment_id' =>
                (int) $approval->hris_appointment_id,

            'employee_id' => (int) $employee->id,

            'approval_id' => (int) $approval->id,

            'previous_hris_appointment_id' =>
                (int) $approval->hris_appointment_id,

            'previous_hash' => $approval->source_hash,

            'current_hash' => null,

            'previous_snapshot' =>
                $approval->approved_snapshot,

            'source_snapshot' => null,

            'is_current' => null,

            'data_issues' => [
                'MISSING_HRIS_APPOINTMENT',
            ],

            'requires_review' => true,
        ];
    }

    /**
     * Ensure that the employee and approved baseline
     * belong to the correct source employee.
     */
    private function validateIdentifiers(
        HrisAppointment $appointment,
        ?PayrollEmployee $employee,
        ?PayrollAppointment $approval
    ): void {
        if (
            $employee !== null &&
            (int) $employee->hris_employee_id !==
            (int) $appointment->employee_id
        ) {
            throw new InvalidArgumentException(
                'HRIS employee identifiers do not match.'
            );
        }

        if ($approval !== null) {
            if ($employee === null) {
                throw new InvalidArgumentException(
                    'An approval requires a local employee.'
                );
            }

            if (
                (int) $approval->employee_id !==
                (int) $employee->id
            ) {
                throw new InvalidArgumentException(
                    'Approval belongs to a different employee.'
                );
            }

            if (!$approval->isApprovedBaseline()) {
                throw new InvalidArgumentException(
                    'Appointment is not an approved baseline.'
                );
            }

            if (
                !$this->hashService->isValidHash(
                    (string) $approval->source_hash
                )
            ) {
                throw new LogicException(
                    'Approved appointment has an invalid source hash.'
                );
            }
        }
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