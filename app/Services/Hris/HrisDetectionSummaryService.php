<?php

namespace App\Services\Hris;

use App\Models\Appointment;
use App\Models\Employee;
use App\Models\HrisSyncRequest;

class HrisDetectionSummaryService
{
    public function getSummary(): array
    {
        $requestStatuses = HrisSyncRequest::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $requestTypes = HrisSyncRequest::query()
            ->selectRaw('request_type, COUNT(*) as total')
            ->groupBy('request_type')
            ->pluck('total', 'request_type');

        $statuses = [
            'pending',
            'under_review',
            'returned',
            'approved',
            'synchronizing',
            'sync_failed',
            'synced',
            'superseded',
        ];

        $statusCounts = [];

        foreach ($statuses as $status) {
            $statusCounts[$status] =
                (int) ($requestStatuses[$status] ?? 0);
        }

        $appointments = $this->getAppointmentSummary();

        return [
            'employees' => [
                'total' => Employee::query()
                    ->count(),

                'active' => Employee::query()
                    ->active()
                    ->count(),

                'on_hold' => Employee::query()
                    ->onHold()
                    ->count(),

                'inactive' => Employee::query()
                    ->inactive()
                    ->count(),

                'update_pending' => Employee::query()
                    ->pendingSync()
                    ->count(),

                'sync_failed' => Employee::query()
                    ->syncFailed()
                    ->count(),
            ],

            /*
             * New appointment statistics.
             */
            'appointments' => $appointments,

            /*
             * Temporary backward compatibility.
             *
             * Remove this response key after all frontend
             * consumers have migrated to appointments.
             */
            'appointment_approvals' => [
                'total' => $appointments['total'],

                'current_approved' =>
                    $appointments['current_approved'],

                'superseded' =>
                    $appointments['superseded'],

                'revoked' =>
                    $appointments['revoked'],
            ],

            'sync_requests' => [
                'total' => (int) $requestStatuses->sum(),

                'awaiting_review' =>
                    $statusCounts['pending'] +
                    $statusCounts['under_review'],

                'by_status' => $statusCounts,

                'by_type' => $requestTypes
                    ->map(fn($count) => (int) $count)
                    ->all(),
            ],

            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Summarize local appointment versions.
     *
     * Approval and payroll activation are separate
     * lifecycle dimensions.
     */
    private function getAppointmentSummary(): array
    {
        $groups = Appointment::query()
            ->selectRaw(
                'status, activation_status, is_current, '
                . 'COUNT(*) as total'
            )
            ->groupBy(
                'status',
                'activation_status',
                'is_current'
            )
            ->get();

        $summary = [
            'total' => 0,

            'approved' => 0,
            'superseded' => 0,
            'revoked' => 0,

            'scheduled' => 0,
            'active' => 0,
            'expired' => 0,
            'cancelled' => 0,

            'current_approved' => 0,

            'by_approval_status' => [
                Appointment::STATUS_APPROVED => 0,
                Appointment::STATUS_SUPERSEDED => 0,
                Appointment::STATUS_REVOKED => 0,
            ],

            'by_activation_status' => [
                Appointment::ACTIVATION_SCHEDULED => 0,
                Appointment::ACTIVATION_ACTIVE => 0,
                Appointment::ACTIVATION_SUPERSEDED => 0,
                Appointment::ACTIVATION_EXPIRED => 0,
                Appointment::ACTIVATION_CANCELLED => 0,
            ],
        ];

        foreach ($groups as $group) {
            $count = (int) $group->total;

            $status = $group->status;

            $activationStatus =
                $group->activation_status;

            $isCurrent = (bool) $group->is_current;

            $summary['total'] += $count;

            /*
             * Approval lifecycle statistics.
             */
            $summary['by_approval_status'][$status] =
                ($summary['by_approval_status'][$status] ?? 0)
                + $count;

            /*
             * Activation lifecycle statistics.
             */
            $summary['by_activation_status'][$activationStatus] =
                (
                    $summary['by_activation_status']
                    [$activationStatus] ?? 0
                ) + $count;

            /*
             * Latest approved appointment baselines.
             */
            if (
                $status === Appointment::STATUS_APPROVED
            ) {
                $summary['approved'] += $count;
            }

            /*
             * Superseded approval versions.
             */
            if (
                $status === Appointment::STATUS_SUPERSEDED
            ) {
                $summary['superseded'] += $count;
            }

            /*
             * Revoked approval versions.
             */
            if (
                $status === Appointment::STATUS_REVOKED
            ) {
                $summary['revoked'] += $count;
            }

            /*
             * Approved appointments awaiting activation.
             */
            if (
                $status === Appointment::STATUS_APPROVED &&
                $activationStatus ===
                Appointment::ACTIVATION_SCHEDULED
            ) {
                $summary['scheduled'] += $count;
            }

            /*
             * Appointments currently applicable to payroll.
             *
             * A superseded approval may remain active until
             * its replacement becomes payroll-effective.
             */
            if (
                $isCurrent &&
                $activationStatus ===
                Appointment::ACTIVATION_ACTIVE &&
                in_array($status, [
                    Appointment::STATUS_APPROVED,
                    Appointment::STATUS_SUPERSEDED,
                ], true)
            ) {
                $summary['active'] += $count;
            }

            /*
             * Expired appointment activations.
             */
            if (
                $activationStatus ===
                Appointment::ACTIVATION_EXPIRED
            ) {
                $summary['expired'] += $count;
            }

            /*
             * Cancelled appointment activations.
             */
            if (
                $activationStatus ===
                Appointment::ACTIVATION_CANCELLED
            ) {
                $summary['cancelled'] += $count;
            }

            /*
             * Preserve the legacy current_approved metric.
             *
             * This is not equivalent to the latest
             * approved detection baseline.
             */
            if (
                $isCurrent &&
                $status === Appointment::STATUS_APPROVED
            ) {
                $summary['current_approved'] += $count;
            }
        }

        return $summary;
    }
}