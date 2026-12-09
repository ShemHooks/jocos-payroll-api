<?php

namespace App\Services\Hris;

use App\Models\HrisSyncRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class HrisRequestReturnService
{
    /**
     * Return a synchronization request for correction.
     *
     * This operation does not modify HRIS records,
     * local employees, appointments, or payroll data.
     */
    public function returnRequest(
        int $requestId,
        User $actor,
        string $remarks
    ): array {
        if ($requestId < 1) {
            throw new LogicException(
                'Invalid synchronization request identifier.'
            );
        }

        $this->authorizeActor($actor);

        $remarks = $this->validateRemarks(
            $remarks
        );

        $connection = DB::connection('mariadb');

        if ($connection->transactionLevel() !== 0) {
            throw new LogicException(
                'Returning a request must begin outside an existing transaction.'
            );
        }

        return $connection->transaction(
            function () use ($requestId, $actor, $remarks): array {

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

                $reviewer = User::query()
                    ->findOrFail($actor->getKey());

                $this->authorizeActor($reviewer);

                /*
                |--------------------------------------------------------------------------
                | Idempotent Return
                |--------------------------------------------------------------------------
                */

                if (
                    $syncRequest->status ===
                    HrisSyncRequest::STATUS_RETURNED
                ) {
                    return $this->resolveExistingReturn(
                        $syncRequest,
                        $reviewer,
                        $remarks
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Validate Return State
                |--------------------------------------------------------------------------
                */

                if (!$syncRequest->canBeReturned()) {
                    throw new LogicException(
                        'The synchronization request cannot be returned in its current state.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Validate Reviewer Ownership
                |--------------------------------------------------------------------------
                */

                $this->ensureReviewerOwnership(
                    $syncRequest,
                    $reviewer
                );

                /*
                |--------------------------------------------------------------------------
                | Protect Workflow Metadata
                |--------------------------------------------------------------------------
                */

                $this->ensureNotApprovedOrSynchronized(
                    $syncRequest
                );

                /*
                |--------------------------------------------------------------------------
                | Return Synchronization Request
                |--------------------------------------------------------------------------
                |
                | Source validation is intentionally not
                | required because invalid HRIS information
                | may be the reason for returning the request.
                |
                */

                $syncRequest->forceFill([
                    'status' =>
                        HrisSyncRequest::STATUS_RETURNED,

                    'remarks' =>
                        $remarks,
                ]);

                if (!$syncRequest->saveOrFail()) {
                    throw new LogicException(
                        'The synchronization request could not be returned.'
                    );
                }

                return $this->buildResponse(
                    $syncRequest,
                    'request_returned'
                );
            },
            3
        );
    }

    /**
     * Authorize an Accounting reviewer.
     */
    private function authorizeActor(
        User $actor
    ): void {
        if (
            !$actor->exists ||
            !$actor->isAccounting() ||
            !$actor->canAccessSystem() ||
            !$actor->hasPermission('hris.sync.view') ||
            !$actor->hasPermission('hris.sync.review')
        ) {
            throw new AuthorizationException(
                'You are not authorized to return HRIS synchronization requests.'
            );
        }
    }

    /**
     * Validate Accounting return remarks.
     */
    private function validateRemarks(
        string $remarks
    ): string {
        $remarks = trim($remarks);

        if (
            mb_strlen($remarks) < 5 ||
            mb_strlen($remarks) > 500
        ) {
            throw ValidationException::withMessages([
                'remarks' => [
                    'Return remarks must contain between 5 and 500 characters.',
                ],
            ]);
        }

        return $remarks;
    }

    /**
     * Ensure that only the assigned reviewer
     * may return the synchronization request.
     */
    private function ensureReviewerOwnership(
        HrisSyncRequest $syncRequest,
        User $actor
    ): void {
        if (
            $syncRequest->reviewed_by === null ||
            $syncRequest->reviewed_at === null
        ) {
            throw new LogicException(
                'The synchronization request contains incomplete review metadata.'
            );
        }

        if (
            (int) $syncRequest->reviewed_by !==
            (int) $actor->getKey()
        ) {
            throw new AuthorizationException(
                'Only the assigned reviewer may return this request.'
            );
        }
    }

    /**
     * Prevent returning requests that contain
     * approval or synchronization metadata.
     */
    private function ensureNotApprovedOrSynchronized(
        HrisSyncRequest $syncRequest
    ): void {
        if (
            $syncRequest->approved_by !== null ||
            $syncRequest->approved_at !== null ||
            $syncRequest->synced_at !== null ||
            $syncRequest->last_sync_attempt_at !== null ||
            (int) $syncRequest->sync_attempts !== 0
        ) {
            throw new LogicException(
                'The synchronization request contains unexpected approval or synchronization metadata.'
            );
        }
    }

    /**
     * Resolve an existing returned request.
     *
     * Original return remarks must not be silently
     * overwritten by repeated API requests.
     */
    private function resolveExistingReturn(
        HrisSyncRequest $syncRequest,
        User $actor,
        string $remarks
    ): array {
        $this->ensureReviewerOwnership(
            $syncRequest,
            $actor
        );

        $this->ensureNotApprovedOrSynchronized(
            $syncRequest
        );

        if ($syncRequest->remarks !== $remarks) {
            throw new LogicException(
                'The synchronization request has already been returned with different remarks.'
            );
        }

        return $this->buildResponse(
            $syncRequest,
            'already_returned'
        );
    }

    /**
     * Build the Accounting return response.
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

            'remarks' =>
                $syncRequest->remarks,

            'requires_correction' =>
                true,

            'message' => $action === 'already_returned'
                ? 'The synchronization request has already been returned.'
                : 'The synchronization request was returned for correction.',
        ];
    }
}