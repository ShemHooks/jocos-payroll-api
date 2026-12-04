<?php

namespace App\Services\Hris;

use App\Models\Hris\Employee as HrisEmployee;
use App\Models\Hris\Appointment as HrisAppointment;
use App\Models\HrisSyncRequest;

class HrisSourceValidationService
{
    public function __construct(
        private readonly HrisSnapshotService $snapshotService,
        private readonly HrisSourceHashService $hashService,
    ) {
    }

    /**
     * Validate a stored request against live HRIS data.
     *
     * Database connection errors deliberately propagate.
     * An unavailable database is not a missing record.
     */
    public function validate(
        HrisSyncRequest $request
    ): array {
        $storedSnapshot = $request->source_snapshot;

        if (!is_array($storedSnapshot)) {
            return $this->failure(
                'INVALID_STORED_SNAPSHOT'
            );
        }

        $storedHash = $this->hashService
            ->hashCombined($storedSnapshot);

        if (
            !$this->hashService->matches(
                $request->source_hash,
                $storedHash
            )
        ) {
            return $this->failure(
                'STORED_SNAPSHOT_HASH_MISMATCH'
            );
        }

        if (
            $storedSnapshot['employee']['hris_employee_id']
            !== (int) $request->hris_employee_id ||
            ($storedSnapshot['appointment']['hris_appointment_id']
                ?? null) !== $request->hris_appointment_id
        ) {
            return $this->failure(
                'STORED_SNAPSHOT_IDENTIFIER_MISMATCH'
            );
        }

        $employee = HrisEmployee::query()
            ->with('status')
            ->find($request->hris_employee_id);

        if ($employee === null) {
            return $this->failure(
                'MISSING_HRIS_EMPLOYEE'
            );
        }

        $appointment = null;

        if ($request->hris_appointment_id !== null) {
            $appointment = HrisAppointment::query()
                ->withPayrollReferences()
                ->find($request->hris_appointment_id);

            if ($appointment === null) {
                return $this->failure(
                    'MISSING_HRIS_APPOINTMENT'
                );
            }

            if (
                (int) $appointment->employee_id !==
                (int) $employee->id
            ) {
                return $this->failure(
                    'APPOINTMENT_EMPLOYEE_MISMATCH'
                );
            }

            if (!$appointment->is_current) {
                return $this->failure(
                    'APPOINTMENT_NO_LONGER_CURRENT'
                );
            }
        }

        $currentSnapshot = $this->snapshotService
            ->buildCombined(
                $employee,
                $appointment
            );

        $currentHash = $this->hashService
            ->hashCombined($currentSnapshot);

        if (
            $currentSnapshot['employee']
            ['status']['is_separated'] === true
        ) {
            return $this->failure(
                'EMPLOYEE_SEPARATED',
                $currentSnapshot,
                $currentHash
            );
        }

        if (
            ($currentSnapshot['appointment']
            ['appointment_type']['category'] ?? null)
            === 'SEPARATION'
        ) {
            return $this->failure(
                'SEPARATION_APPOINTMENT',
                $currentSnapshot,
                $currentHash
            );
        }

        $matches = $this->hashService->matches(
            $request->source_hash,
            $currentHash
        );

        return [
            'valid' => $matches,

            'stale' => !$matches,

            'reason' => $matches
                ? null
                : 'HRIS_SOURCE_CHANGED',

            'current_hash' => $currentHash,

            'current_snapshot' => $currentSnapshot,

            'checked_at' => now()->toIso8601String(),
        ];
    }

    private function failure(
        string $reason,
        ?array $snapshot = null,
        ?string $hash = null
    ): array {
        return [
            'valid' => false,

            'stale' => true,

            'reason' => $reason,

            'current_hash' => $hash,

            'current_snapshot' => $snapshot,

            'checked_at' => now()->toIso8601String(),
        ];
    }
}