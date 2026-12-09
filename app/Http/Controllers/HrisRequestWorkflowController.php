<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Hris\HrisRequestReviewService;
use App\Services\Hris\HrisRequestApprovalService;
use App\Services\Hris\HrisRequestReturnService;
use App\Services\Hris\HrisStaleApprovalResolutionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

class HrisRequestWorkflowController extends Controller
{
    public function __construct(
        private readonly HrisRequestReviewService $reviewService,
        private readonly HrisRequestApprovalService $approvalService,
        private readonly HrisRequestReturnService $returnService,
        private readonly HrisStaleApprovalResolutionService $resolutionService,
    ) {
    }

    /*
    |--------------------------------------------------------------------------
    | Start Accounting Review
    |--------------------------------------------------------------------------
    */

    public function review(
        Request $request,
        int $id
    ): JsonResponse {
        return $this->process(
            $request,
            $id,
            'review'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Approve Synchronization Request
    |--------------------------------------------------------------------------
    */

    public function approve(
        Request $request,
        int $id
    ): JsonResponse {
        return $this->process(
            $request,
            $id,
            'approve'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Return Request for Correction
    |--------------------------------------------------------------------------
    */

    public function returnRequest(
        Request $request,
        int $id
    ): JsonResponse {
        return $this->process(
            $request,
            $id,
            'return'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Stale Approved Request
    |--------------------------------------------------------------------------
    */

    public function resolve(
        Request $request,
        int $id
    ): JsonResponse {
        return $this->process(
            $request,
            $id,
            'resolve'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Shared Accounting Workflow
    |--------------------------------------------------------------------------
    */

    private function process(
        Request $request,
        int $id,
        string $operation
    ): JsonResponse {
        $actor = $request->user();

        if (!$actor instanceof User) {
            return $this->errorResponse(
                message: 'Authentication is required.',
                code: 'UNAUTHENTICATED',
                status: 401
            );
        }

        if (!$this->isAuthorized($actor, $operation)) {
            return $this->errorResponse(
                message: 'Unauthorized Accounting workflow operation.',
                code: 'HRIS_SYNC_FORBIDDEN',
                status: 403
            );
        }

        if ($id < 1) {
            return $this->errorResponse(
                message: 'Invalid synchronization request identifier.',
                code: 'INVALID_SYNC_REQUEST_ID',
                status: 422
            );
        }

        /*
         * Manual stale approval resolution remains
         * disabled until replacement coordination
         * and recovery safeguards are completed.
         */

        if ($operation === 'resolve') {
            return $this->errorResponse(
                message: 'Stale approval resolution is currently disabled.',
                code: 'HRIS_RESOLUTION_DISABLED',
                status: 503
            );
        }

        try {
            $remarks = null;

            if (
                in_array(
                    $operation,
                    ['return', 'resolve'],
                    true
                )
            ) {
                $validated = $request->validate([
                    'remarks' => [
                        'required',
                        'string',
                        'min:5',
                        'max:500',
                    ],
                ]);

                $remarks = trim($validated['remarks']);
            }

            /*
             * Dispatch the authorized workflow operation.
             *
             * Transaction management and workflow state
             * validation remain inside the services.
             */

            $result = match ($operation) {
                'review' =>
                    $this->reviewService->startReview(
                        $id,
                        $actor
                    ),

                'approve' =>
                    $this->approvalService->approve(
                        $id,
                        $actor
                    ),

                'return' =>
                    $this->returnService->returnRequest(
                        $id,
                        $actor,
                        $remarks
                    ),

                'resolve' =>
                    $this->resolutionService->resolve(
                        $id,
                        $actor,
                        $remarks
                    ),

                default =>
                    throw new LogicException(
                        'Unsupported Accounting workflow operation.'
                    ),
            };

            if (($result['success'] ?? false) === true) {
                return $this->successResponse($result);
            }

            return $this->workflowFailureResponse(
                $result
            );

        } catch (ValidationException $exception) {
            return $this->errorResponse(
                message: 'The submitted workflow data is invalid.',
                code: 'HRIS_WORKFLOW_VALIDATION_FAILED',
                status: 422,
                data: [
                    'errors' => $exception->errors(),
                ]
            );

        } catch (AuthorizationException $exception) {
            return $this->errorResponse(
                message: 'Unauthorized Accounting workflow operation.',
                code: 'HRIS_SYNC_FORBIDDEN',
                status: 403
            );

        } catch (ModelNotFoundException $exception) {
            return $this->errorResponse(
                message: 'Required synchronization record was not found.',
                code: 'HRIS_SYNC_RECORD_NOT_FOUND',
                status: 404
            );

        } catch (LogicException $exception) {
            return $this->errorResponse(
                message:
                'The Accounting workflow operation cannot '
                . 'proceed in its current state.',
                code: 'HRIS_WORKFLOW_STATE_CONFLICT',
                status: 409
            );

        } catch (Throwable $exception) {
            report($exception);

            return $this->errorResponse(
                message: 'An unexpected Accounting workflow error occurred.',
                code: 'HRIS_WORKFLOW_UNEXPECTED_ERROR',
                status: 500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Accounting Authorization
    |--------------------------------------------------------------------------
    */

    private function isAuthorized(
        User $actor,
        string $operation
    ): bool {
        if (
            !$actor->exists ||
            !$actor->isAccounting() ||
            !$actor->canAccessSystem()
        ) {
            return false;
        }

        if (
            !$actor->hasPermission('hris.sync.view') ||
            !$actor->hasPermission('hris.sync.review')
        ) {
            return false;
        }

        return match ($operation) {
            'review',
            'return' => true,

            'approve',
            'resolve' =>
                $actor->hasPermission(
                    'hris.sync.approve'
                ),

            default => false,
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Successful Workflow Response
    |--------------------------------------------------------------------------
    */

    private function successResponse(
        array $result
    ): JsonResponse {
        $message = match ($result['action'] ?? null) {
            'review_started' =>
                'Accounting review started successfully.',

            'already_under_review' =>
                'The request is already under your review.',

            'request_approved' =>
                'Synchronization request approved successfully.',

            'already_approved' =>
                'The synchronization request is already approved.',

            'request_returned' =>
                'Synchronization request returned for correction.',

            'already_returned' =>
                'The synchronization request is already returned.',

            'stale_approval_resolved' =>
                'Stale approval resolved successfully.',

            'already_resolved' =>
                'The stale approval is already resolved.',

            default =>
                'Accounting workflow operation completed.',
        };

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $result,
        ], 200)->header(
                'Cache-Control',
                'private, no-store'
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Business Validation and State Conflict Responses
    |--------------------------------------------------------------------------
    */

    private function workflowFailureResponse(
        array $result
    ): JsonResponse {
        $action = $result['action'] ?? null;

        $failure = match ($action) {
            'review_validation_failed' => [
                'message' =>
                    'The HRIS source must be reviewed before proceeding.',
                'code' =>
                    'HRIS_REVIEW_SOURCE_INVALID',
                'status' => 409,
            ],

            'approval_validation_failed' => [
                'message' =>
                    'The request failed approval validation.',
                'code' =>
                    'HRIS_APPROVAL_VALIDATION_FAILED',
                'status' => 422,
            ],

            'existing_approval_source_invalid' => [
                'message' =>
                    'The approved request no longer matches the HRIS source.',
                'code' =>
                    'HRIS_APPROVED_SOURCE_INVALID',
                'status' => 409,
            ],

            'resolution_not_required' => [
                'message' =>
                    'The HRIS source remains valid. Resolution is not required.',
                'code' =>
                    'HRIS_SOURCE_STILL_VALID',
                'status' => 409,
            ],

            'resolution_blocked' => [
                'message' =>
                    'The request requires further Accounting investigation.',
                'code' =>
                    'HRIS_RESOLUTION_REQUIRES_INVESTIGATION',
                'status' => 409,
            ],

            default => [
                'message' =>
                    'An unexpected workflow result was returned.',
                'code' =>
                    'HRIS_WORKFLOW_UNEXPECTED_RESULT',
                'status' => 500,
            ],
        };

        /*
         * Only expose controlled workflow information.
         *
         * Do not expose raw snapshots, source hashes,
         * database exceptions or internal failure details.
         */

        $data = [
            'request_id' =>
                $result['request_id'] ?? null,

            'status' =>
                $result['status'] ?? null,

            'action' =>
                $action,
        ];

        if (is_array($result['validation'] ?? null)) {
            $validation = $result['validation'];

            $data['validation'] = [
                'valid' =>
                    $validation['valid'] ?? false,

                'stale' =>
                    $validation['stale'] ?? null,

                'reason' =>
                    $validation['reason'] ?? null,

                'issue_count' =>
                    $validation['issue_count'] ?? null,

                'checked_at' =>
                    $validation['checked_at'] ?? null,
            ];

            if (is_array($validation['issues'] ?? null)) {
                $data['validation']['issues'] = [];

                foreach ($validation['issues'] as $issue) {
                    if (!is_array($issue)) {
                        continue;
                    }

                    $data['validation']['issues'][] = [
                        'code' =>
                            $issue['code'] ?? 'VALIDATION_ERROR',

                        'message' =>
                            $issue['message'] ?? 'Validation failed.',
                    ];
                }
            }
        }

        return $this->errorResponse(
            message: $failure['message'],
            code: $failure['code'],
            status: $failure['status'],
            data: $data
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Standard Error Response
    |--------------------------------------------------------------------------
    */

    private function errorResponse(
        string $message,
        string $code,
        int $status,
        ?array $data = null
    ): JsonResponse {
        $response = [
            'success' => false,
            'message' => $message,
            'code' => $code,
        ];

        if ($data !== null) {
            $response['data'] = $data;
        }

        return response()->json(
            $response,
            $status
        )->header(
                'Cache-Control',
                'private, no-store'
            );
    }
}