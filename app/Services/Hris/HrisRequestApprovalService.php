<?php

namespace App\Services\Hris;

use App\Models\HrisSyncRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;

class HrisRequestApprovalService
{
    public function __construct(
        private readonly HrisSynchronizationValidationService $validationService,
        private readonly HrisSourceValidationService $sourceValidationService,
    ) {
    }

    /**
     * Approve a reviewed HRIS synchronization request.
     *
     * Approval does not execute synchronization
     * or activate payroll appointments.
     */
    public function approve(
        int $requestId,
        User $actor
    ): array {
        if ($requestId < 1) {
            throw new LogicException(
                'Invalid synchronization request identifier.'
            );
        }

        $this->authorizeActor($actor);

        $connection = DB::connection('mariadb');

        if ($connection->transactionLevel() !== 0) {
            throw new LogicException(
                'Approval must begin outside an existing transaction.'
            );
        }

        return $connection->transaction(
            function () use ($requestId, $actor): array {

                /*
                |--------------------------------------------------------------------------
                | Lock Synchronization Request
                |--------------------------------------------------------------------------
                */

                $syncRequest = HrisSyncRequest::query()
                    ->lockForUpdate()
                    ->findOrFail($requestId);

                /*
                |--------------------------------------------------------------------------
                | Revalidate Accounting Authorization
                |--------------------------------------------------------------------------
                */

                $approver = User::query()
                    ->findOrFail($actor->getKey());

                $this->authorizeActor($approver);

                /*
                |--------------------------------------------------------------------------
                | Idempotent Approval
                |--------------------------------------------------------------------------
                */

                if (
                    $syncRequest->status ===
                    HrisSyncRequest::STATUS_APPROVED
                ) {
                    return $this->resolveExistingApproval(
                        $syncRequest,
                        $approver
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Validate Approval State
                |--------------------------------------------------------------------------
                */

                if (!$syncRequest->canBeApproved()) {
                    throw new LogicException(
                        'The synchronization request cannot be approved in its current state.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Verify Reviewer Ownership
                |--------------------------------------------------------------------------
                */

                if (
                    (int) $syncRequest->reviewed_by !==
                    (int) $approver->getKey()
                ) {
                    throw new AuthorizationException(
                        'Only the assigned reviewer may approve this request.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Protect Workflow Metadata
                |--------------------------------------------------------------------------
                */

                if (
                    $syncRequest->approved_by !== null ||
                    $syncRequest->approved_at !== null ||
                    $syncRequest->synced_at !== null ||
                    $syncRequest->last_sync_attempt_at !== null ||
                    (int) $syncRequest->sync_attempts !== 0
                ) {
                    throw new LogicException(
                        'The request contains unexpected approval or synchronization metadata.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Validate HRIS Source and Payroll Data
                |--------------------------------------------------------------------------
                */

                $validation = $this->validationService
                    ->validateForApproval($syncRequest);

                if (($validation['valid'] ?? false) !== true) {
                    return [
                        'success' => false,

                        'action' =>
                            'approval_validation_failed',

                        'request_id' =>
                            $syncRequest->id,

                        'status' =>
                            $syncRequest->status,

                        'code' =>
                            'HRIS_APPROVAL_VALIDATION_FAILED',

                        'message' =>
                            'The synchronization request failed approval validation.',

                        'validation' => [
                            'valid' => false,

                            'issue_count' =>
                                $validation['issue_count'] ?? 0,

                            'issues' =>
                                $validation['issues'] ?? [],

                            'checked_at' =>
                                $validation['checked_at'] ?? null,
                        ],
                    ];
                }

                /*
                |--------------------------------------------------------------------------
                | Record Accounting Approval
                |--------------------------------------------------------------------------
                */

                $syncRequest->forceFill([
                    'status' =>
                        HrisSyncRequest::STATUS_APPROVED,

                    'approved_by' =>
                        $approver->getKey(),

                    'approved_at' =>
                        now(),
                ]);

                if (!$syncRequest->saveOrFail()) {
                    throw new LogicException(
                        'The synchronization request approval could not be saved.'
                    );
                }

                return $this->buildResponse(
                    $syncRequest,
                    'request_approved'
                );
            },
            3
        );
    }

    /**
     * Resolve an existing approval without modifying
     * its original approval metadata.
     */
    private function resolveExistingApproval(
        HrisSyncRequest $syncRequest,
        User $actor
    ): array {
        if (
            !$syncRequest->canBeSynchronized() ||
            $syncRequest->reviewed_by === null ||
            $syncRequest->reviewed_at === null ||
            $syncRequest->synced_at !== null ||
            $syncRequest->last_sync_attempt_at !== null ||
            (int) $syncRequest->sync_attempts !== 0 ||
            (int) $syncRequest->reviewed_by !==
            (int) $syncRequest->approved_by
        ) {
            throw new LogicException(
                'The existing approval metadata is inconsistent.'
            );
        }

        if (
            (int) $syncRequest->approved_by !==
            (int) $actor->getKey()
        ) {
            throw new AuthorizationException(
                'The synchronization request was approved by another Accounting user.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Revalidate Existing Approval Source
        |--------------------------------------------------------------------------
        */

        $validation = $this->sourceValidationService
            ->validate($syncRequest);

        if (($validation['valid'] ?? false) !== true) {
            return [
                'success' => false,

                'action' =>
                    'existing_approval_source_invalid',

                'request_id' =>
                    $syncRequest->id,

                'status' =>
                    $syncRequest->status,

                'code' =>
                    'HRIS_APPROVED_SOURCE_INVALID',

                'message' =>
                    'The approved request requires source revalidation.',

                'validation' => [
                    'valid' => false,

                    'stale' =>
                        $validation['stale'] ?? false,

                    'reason' =>
                        $validation['reason'] ?? null,

                    'checked_at' =>
                        $validation['checked_at'] ?? null,
                ],
            ];
        }

        return $this->buildResponse(
            $syncRequest,
            'already_approved'
        );
    }

    /**
     * Authorize the Accounting approver.
     */
    private function authorizeActor(
        User $actor
    ): void {
        if (
            !$actor->exists ||
            !$actor->isAccounting() ||
            !$actor->canAccessSystem() ||
            !$actor->hasPermission('hris.sync.view') ||
            !$actor->hasPermission('hris.sync.review') ||
            !$actor->hasPermission('hris.sync.approve')
        ) {
            throw new AuthorizationException(
                'You are not authorized to approve HRIS synchronization requests.'
            );
        }
    }

    /**
     * Build the approval response.
     */
    private function buildResponse(
        HrisSyncRequest $syncRequest,
        string $action
    ): array {
        return [
            'success' => true,

            'action' => $action,

            'request_id' =>
                $syncRequest->id,

            'hris_employee_id' =>
                $syncRequest->hris_employee_id,

            'hris_appointment_id' =>
                $syncRequest->hris_appointment_id,

            'request_type' =>
                $syncRequest->request_type,

            'status' =>
                $syncRequest->status,

            'reviewed_by' =>
                $syncRequest->reviewed_by,

            'reviewed_at' =>
                $syncRequest->reviewed_at
                        ?->toIso8601String(),

            'approved_by' =>
                $syncRequest->approved_by,

            'approved_at' =>
                $syncRequest->approved_at
                        ?->toIso8601String(),

            'execution_enabled' =>
                config(
                    'hris.synchronization.execution_enabled',
                    false
                ) === true,

            'message' => $action === 'already_approved'
                ? 'The synchronization request is already approved.'
                : 'Accounting approval completed successfully.',
        ];
    }
}