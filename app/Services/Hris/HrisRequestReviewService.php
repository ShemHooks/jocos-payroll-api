<?php

namespace App\Services\Hris;

use App\Models\HrisSyncRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;

class HrisRequestReviewService
{
    public function __construct(
        private readonly HrisSourceValidationService $sourceValidationService,
    ) {
    }

    /**
     * Start the Accounting review of a synchronization request.
     */
    public function startReview(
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
                'Review must begin outside an existing transaction.'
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

                $reviewer = User::query()
                    ->findOrFail($actor->getKey());

                $this->authorizeActor($reviewer);

                /*
                |--------------------------------------------------------------------------
                | Validate Review State
                |--------------------------------------------------------------------------
                */

                if (!$syncRequest->canBeReviewed()) {
                    throw new LogicException(
                        'The synchronization request cannot be reviewed in its current state.'
                    );
                }

                $alreadyUnderReview =
                    $syncRequest->status ===
                    HrisSyncRequest::STATUS_UNDER_REVIEW;

                if ($alreadyUnderReview) {
                    if (
                        $syncRequest->reviewed_by === null ||
                        $syncRequest->reviewed_at === null
                    ) {
                        throw new LogicException(
                            'The existing review metadata is incomplete.'
                        );
                    }

                    if (
                        (int) $syncRequest->reviewed_by !==
                        (int) $reviewer->getKey()
                    ) {
                        throw new LogicException(
                            'The synchronization request is already assigned to another reviewer.'
                        );
                    }
                } elseif (
                    $syncRequest->status !==
                    HrisSyncRequest::STATUS_PENDING
                ) {
                    throw new LogicException(
                        'Only pending requests may begin a new review.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Validate HRIS Source Freshness
                |--------------------------------------------------------------------------
                */

                $validation = $this->sourceValidationService
                    ->validate($syncRequest);

                if (($validation['valid'] ?? false) !== true) {
                    return [
                        'success' => false,

                        'action' =>
                            'review_validation_failed',

                        'request_id' =>
                            $syncRequest->id,

                        'status' =>
                            $syncRequest->status,

                        'code' =>
                            'HRIS_REVIEW_SOURCE_INVALID',

                        'message' =>
                            'The HRIS source requires revalidation before review.',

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

                /*
                |--------------------------------------------------------------------------
                | Idempotent Review
                |--------------------------------------------------------------------------
                */

                if ($alreadyUnderReview) {
                    return $this->buildResponse(
                        $syncRequest,
                        'already_under_review'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Protect Existing Workflow Metadata
                |--------------------------------------------------------------------------
                */

                if (
                    $syncRequest->reviewed_by !== null ||
                    $syncRequest->reviewed_at !== null ||
                    $syncRequest->approved_by !== null ||
                    $syncRequest->approved_at !== null ||
                    $syncRequest->synced_at !== null
                ) {
                    throw new LogicException(
                        'The pending request contains unexpected workflow metadata.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Start Accounting Review
                |--------------------------------------------------------------------------
                */

                $syncRequest->forceFill([
                    'status' =>
                        HrisSyncRequest::STATUS_UNDER_REVIEW,

                    'reviewed_by' =>
                        $reviewer->getKey(),

                    'reviewed_at' =>
                        now(),
                ]);

                $syncRequest->saveOrFail();

                return $this->buildResponse(
                    $syncRequest,
                    'review_started'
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
                'You are not authorized to review HRIS synchronization requests.'
            );
        }
    }

    /**
     * Build a successful review response.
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

            'message' => $action === 'already_under_review'
                ? 'The synchronization request is already under your review.'
                : 'Accounting review started successfully.',
        ];
    }
}