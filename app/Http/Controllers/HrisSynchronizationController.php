<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Hris\HrisSynchronizationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;
use Throwable;

class HrisSynchronizationController extends Controller
{
    public function __construct(
        private readonly HrisSynchronizationService $service,
    ) {
    }

    /**
     * Execute an Accounting-approved request.
     */
    public function execute(
        Request $request,
        int $id
    ): JsonResponse {
        return $this->process(
            $request,
            $id,
            false
        );
    }

    /**
     * Retry a failed synchronization request.
     */
    public function retry(
        Request $request,
        int $id
    ): JsonResponse {
        return $this->process(
            $request,
            $id,
            true
        );
    }

    /**
     * Shared API execution workflow.
     */
    private function process(
        Request $request,
        int $id,
        bool $retry
    ): JsonResponse {
        $actor = $request->user();

        $permission = $retry
            ? 'hris.sync.retry'
            : 'hris.sync.execute';

        if (
            !$actor instanceof User ||
            !$actor->isAccounting() ||
            !$actor->canAccessSystem() ||
            !$actor->hasPermission($permission)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized synchronization operation.',
                'code' => 'HRIS_SYNC_FORBIDDEN',
            ], 403);
        }

        /*
         * Operational execution is disabled by default.
         */
        if (
            config(
                'hris.synchronization.execution_enabled',
                false
            ) !== true
        ) {
            return response()->json([
                'success' => false,

                'message' =>
                    'HRIS synchronization execution is disabled.',

                'code' =>
                    'HRIS_SYNC_EXECUTION_DISABLED',
            ], 503);
        }

        if ($id < 1) {
            return response()->json([
                'success' => false,

                'message' =>
                    'Invalid synchronization request identifier.',

                'code' =>
                    'INVALID_SYNC_REQUEST_ID',
            ], 422);
        }

        try {
            $result = $retry
                ? $this->service->retry(
                    $id,
                    $actor
                )
                : $this->service->synchronize(
                    $id,
                    $actor
                );

            if ($result['success']) {
                return response()->json([
                    'success' => true,

                    'message' =>
                        $result['action'] === 'already_synchronized'
                        ? 'Request is already synchronized.'
                        : 'HRIS synchronization completed successfully.',

                    'data' => $result,
                ]);
            }

            $validationFailed =
                $result['action'] === 'validation_failed';

            return response()->json([
                'success' => false,

                'message' => $validationFailed
                    ? 'Synchronization validation failed.'
                    : 'HRIS synchronization failed.',

                'code' => $validationFailed
                    ? 'HRIS_SYNC_VALIDATION_FAILED'
                    : 'HRIS_SYNC_EXECUTION_FAILED',

                'data' => [
                    'request_id' =>
                        $result['request_id'],

                    'status' =>
                        $result['status'],

                    'sync_attempts' =>
                        $result['sync_attempts'] ?? null,
                ],
            ], $validationFailed ? 422 : 500);

        } catch (AuthorizationException $exception) {
            return response()->json([
                'success' => false,

                'message' =>
                    'Unauthorized synchronization operation.',

                'code' =>
                    'HRIS_SYNC_FORBIDDEN',
            ], 403);

        } catch (ModelNotFoundException $exception) {
            return response()->json([
                'success' => false,

                'message' =>
                    'Required synchronization record was not found.',

                'code' =>
                    'HRIS_SYNC_RECORD_NOT_FOUND',
            ], 404);

        } catch (LogicException $exception) {
            return response()->json([
                'success' => false,

                'message' =>
                    'The synchronization operation cannot proceed '
                    . 'in its current state.',

                'code' =>
                    'HRIS_SYNC_STATE_CONFLICT',
            ], 409);

        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'success' => false,

                'message' =>
                    'An unexpected synchronization error occurred.',

                'code' =>
                    'HRIS_SYNC_UNEXPECTED_ERROR',
            ], 500);
        }
    }
}