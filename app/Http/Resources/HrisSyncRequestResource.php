<?php

namespace App\Http\Resources;

use App\Models\HrisSyncRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class HrisSyncRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $snapshot = $this->source_snapshot ?? [];

        $employee = $snapshot['employee'] ?? [];
        $appointment = $snapshot['appointment'] ?? [];

        $user = $request->user();

        $employeeName = trim(implode(' ', array_filter([
            $employee['first_name'] ?? null,
            $employee['middle_name'] ?? null,
            $employee['last_name'] ?? null,
            $employee['name_extension'] ?? null,
        ])));

        $executionEnabled = config(
            'hris.synchronization.execution_enabled',
            false
        ) === true;

        $ownsReview = $this->ownsReview($user);

        return [
            'id' => $this->id,

            'hris_employee_id' => $this->hris_employee_id,
            'hris_appointment_id' => $this->hris_appointment_id,
            'employee_id' => $this->employee_id,

            /*
            |--------------------------------------------------------------------------
            | Employee Information
            |--------------------------------------------------------------------------
            */

            'employee_no' => $employee['employee_no'] ?? null,

            'employee_name' => $employeeName !== ''
                ? $employeeName
                : null,

            /*
            |--------------------------------------------------------------------------
            | Appointment Information
            |--------------------------------------------------------------------------
            */

            'department' => data_get(
                $appointment,
                'department.name'
            ),

            'position' => data_get(
                $appointment,
                'position.title'
            ),

            'employment_nature' => data_get(
                $appointment,
                'employment_nature.code'
            ),

            /*
            |--------------------------------------------------------------------------
            | Request Information
            |--------------------------------------------------------------------------
            */

            'request_type' => $this->request_type,

            'request_type_label' => $this->request_type_label,

            'status' => $this->status,

            'status_label' => $this->status_label,

            /*
            |--------------------------------------------------------------------------
            | Workflow Timestamps
            |--------------------------------------------------------------------------
            */

            'detected_at' =>
                $this->detected_at?->toIso8601String(),

            'reviewed_at' =>
                $this->reviewed_at?->toIso8601String(),

            'approved_at' =>
                $this->approved_at?->toIso8601String(),

            'synced_at' =>
                $this->synced_at?->toIso8601String(),

            /*
            |--------------------------------------------------------------------------
            | Accounting Workflow Information
            |--------------------------------------------------------------------------
            */

            'workflow' => [
                'reviewed_by' =>
                    $this->reviewed_by,

                'reviewed_at' =>
                    $this->reviewed_at?->toIso8601String(),

                'approved_by' =>
                    $this->approved_by,

                'approved_at' =>
                    $this->approved_at?->toIso8601String(),

                'is_owned_by_current_user' =>
                    $ownsReview,

                'is_assigned' =>
                    $this->reviewed_by !== null,

                'is_terminal' =>
                    $this->isTerminal(),
            ],

            /*
            |--------------------------------------------------------------------------
            | Resolution Information
            |--------------------------------------------------------------------------
            */

            'resolution' => [
                'is_resolved' =>
                    $this->isResolved(),

                'has_resolution_metadata' =>
                    $this->hasResolutionMetadata(),

                'resolved_by' =>
                    $this->resolved_by,

                'resolved_at' =>
                    $this->resolved_at?->toIso8601String(),

                'reason' =>
                    $this->resolution_reason,

                'has_replacement' =>
                    $this->hasReplacementRequest(),

                'replacement_request_id' =>
                    $this->replacement_request_id,

                'resolution_enabled' =>
                    false,
            ],

            /*
            |--------------------------------------------------------------------------
            | Synchronization Information
            |--------------------------------------------------------------------------
            */

            'synchronization' => [
                'execution_enabled' =>
                    $executionEnabled,

                'sync_attempts' =>
                    $this->sync_attempts,

                'last_sync_attempt_at' =>
                    $this->last_sync_attempt_at?->toIso8601String(),

                'synced_at' =>
                    $this->synced_at?->toIso8601String(),
            ],

            /*
            |--------------------------------------------------------------------------
            | Available Workflow Actions
            |--------------------------------------------------------------------------
            */

            'actions' => $this->resolveActions(
                $user,
                $executionEnabled
            ),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Workflow Action Availability
    |--------------------------------------------------------------------------
    */

    private function resolveActions(
        mixed $user,
        bool $executionEnabled
    ): array {
        $canView = $this->hasPermission(
            $user,
            'hris.sync.view'
        );

        $canReview = $canView
            && $this->hasPermission(
                $user,
                'hris.sync.review'
            );

        $canApprove = $canReview
            && $this->hasPermission(
                $user,
                'hris.sync.approve'
            );

        $canExecute = $canView
            && $this->hasPermission(
                $user,
                'hris.sync.execute'
            );

        $canRetry = $canView
            && $this->hasPermission(
                $user,
                'hris.sync.retry'
            );

        $ownsReview = $this->ownsReview($user);

        $hasCleanWorkflow =
            $this->hasCleanUnapprovedWorkflow();

        $hasCleanResolution =
            !$this->hasResolutionMetadata()
            && !$this->hasReplacementRequest();

        $isPending =
            $this->status === HrisSyncRequest::STATUS_PENDING;

        $isUnderReview =
            $this->status === HrisSyncRequest::STATUS_UNDER_REVIEW;

        $hasNoReviewer =
            $this->reviewed_by === null
            && $this->reviewed_at === null;

        $hasValidReviewer =
            $this->reviewed_by !== null
            && $this->reviewed_at !== null;

        return [
            /*
             * Pending requests may be claimed.
             *
             * Under-review requests may only be
             * continued by their assigned reviewer.
             */

            'can_review' =>
                $canReview
                && $this->canBeReviewed()
                && $hasCleanWorkflow
                && (
                    ($isPending && $hasNoReviewer)
                    ||
                    (
                        $isUnderReview
                        && $hasValidReviewer
                        && $ownsReview
                    )
                ),

            /*
             * Only the assigned reviewer with
             * approval permission may approve.
             */

            'can_approve' =>
                $canApprove
                && $this->canBeApproved()
                && $isUnderReview
                && $hasValidReviewer
                && $ownsReview
                && $hasCleanWorkflow,

            /*
             * Only the assigned reviewer may
             * return the request for correction.
             */

            'can_return' =>
                $canReview
                && $this->canBeReturned()
                && $isUnderReview
                && $hasValidReviewer
                && $ownsReview
                && $hasCleanWorkflow,

            /*
             * Manual stale resolution remains
             * operationally disabled.
             */

            'can_resolve' => false,

            /*
             * Synchronization requires an approved
             * request and enabled execution.
             */

            'can_execute' =>
                $executionEnabled
                && $canExecute
                && $this->canBeSynchronized()
                && $hasCleanResolution
                && $this->synced_at === null
                && $this->last_sync_attempt_at === null
                && $this->sync_attempts === 0,

            /*
             * Retry is restricted to failed
             * synchronization requests.
             */

            'can_retry' =>
                $executionEnabled
                && $canRetry
                && $this->canBeRetried()
                && $hasCleanResolution
                && $this->synced_at === null
                && $this->last_sync_attempt_at !== null
                && $this->sync_attempts > 0,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Reviewer Ownership
    |--------------------------------------------------------------------------
    */

    private function ownsReview(
        mixed $user
    ): bool {
        if (
            !$user instanceof User ||
            !$user->exists ||
            $this->reviewed_by === null ||
            $this->reviewed_at === null
        ) {
            return false;
        }

        return (int) $this->reviewed_by
            === (int) $user->getKey();
    }

    /*
    |--------------------------------------------------------------------------
    | Unapproved Workflow Integrity
    |--------------------------------------------------------------------------
    */

    private function hasCleanUnapprovedWorkflow(): bool
    {
        return $this->approved_by === null
            && $this->approved_at === null
            && $this->synced_at === null
            && $this->last_sync_attempt_at === null
            && $this->sync_attempts === 0
            && !$this->hasResolutionMetadata()
            && !$this->hasReplacementRequest();
    }

    /*
    |--------------------------------------------------------------------------
    | Accounting Permission Validation
    |--------------------------------------------------------------------------
    */

    private function hasPermission(
        mixed $user,
        string $permission
    ): bool {
        return $user instanceof User
            && $user->exists
            && $user->isAccounting()
            && $user->canAccessSystem()
            && $user->hasPermission($permission);
    }
}