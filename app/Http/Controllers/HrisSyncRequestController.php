<?php

namespace App\Http\Controllers;

use App\Http\Resources\HrisSyncRequestDetailResource;
use App\Http\Resources\HrisSyncRequestResource;
use App\Models\HrisSyncRequest;
use App\Models\User;
use App\Services\Hris\HrisSnapshotComparisonService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use LogicException;

class HrisSyncRequestController extends Controller
{
    public function __construct(
        private readonly HrisSnapshotComparisonService $comparisonService,
    ) {
    }

    /**
     * Display the HRIS synchronization request queue.
     */
    public function index(
        Request $request
    ): AnonymousResourceCollection {
        $validated = $request->validate([
            'status' => [
                'sometimes',
                'string',
                Rule::in([
                    HrisSyncRequest::STATUS_PENDING,
                    HrisSyncRequest::STATUS_UNDER_REVIEW,
                    HrisSyncRequest::STATUS_RETURNED,
                    HrisSyncRequest::STATUS_APPROVED,
                    HrisSyncRequest::STATUS_SYNCHRONIZING,
                    HrisSyncRequest::STATUS_SYNC_FAILED,
                    HrisSyncRequest::STATUS_SYNCED,
                    HrisSyncRequest::STATUS_SUPERSEDED,
                ]),
            ],

            'request_type' => [
                'sometimes',
                'string',
                Rule::in([
                    HrisSyncRequest::TYPE_NEW_EMPLOYEE,
                    HrisSyncRequest::TYPE_EMPLOYEE_UPDATE,
                    HrisSyncRequest::TYPE_NEW_APPOINTMENT,
                    HrisSyncRequest::TYPE_CONTRACT_RENEWAL,
                    HrisSyncRequest::TYPE_SALARY_ADJUSTMENT,
                    HrisSyncRequest::TYPE_PROMOTION,
                    HrisSyncRequest::TYPE_TRANSFER,
                    HrisSyncRequest::TYPE_APPOINTMENT_UPDATE,
                    HrisSyncRequest::TYPE_SEPARATION,
                    HrisSyncRequest::TYPE_STATUS_CHANGE,
                ]),
            ],

            'hris_employee_id' => [
                'sometimes',
                'integer',
                'min:1',
            ],

            'per_page' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],

            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],
        ]);

        $query = HrisSyncRequest::query();

        /*
        |--------------------------------------------------------------------------
        | Apply Filters
        |--------------------------------------------------------------------------
        */

        if (isset($validated['status'])) {
            $query->where(
                'status',
                $validated['status']
            );
        }

        if (isset($validated['request_type'])) {
            $query->ofType(
                $validated['request_type']
            );
        }

        if (isset($validated['hris_employee_id'])) {
            $query->forHrisEmployee(
                (int) $validated['hris_employee_id']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Ordering and Pagination
        |--------------------------------------------------------------------------
        */

        $requests = $query
            ->orderByDesc('detected_at')
            ->orderByDesc('id')
            ->paginate(
                (int) ($validated['per_page'] ?? 20)
            )
            ->withQueryString();

        return HrisSyncRequestResource::collection(
            $requests
        );
    }

    /**
     * Display a detailed HRIS synchronization request.
     *
     * This endpoint is read-only and does not initiate
     * review, approval, or synchronization.
     */
    public function show(
        Request $request,
        int $id
    ): JsonResponse {
        $user = $request->user();

        /*
        |--------------------------------------------------------------------------
        | Authorization
        |--------------------------------------------------------------------------
        */

        if (
            !$user instanceof User ||
            !$user->isAccounting() ||
            !$user->canAccessSystem() ||
            !$user->hasPermission('hris.sync.view')
        ) {
            return response()->json([
                'success' => false,

                'message' =>
                    'You are not authorized to view this synchronization request.',

                'code' =>
                    'HRIS_SYNC_FORBIDDEN',
            ], 403);
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Request Identifier
        |--------------------------------------------------------------------------
        */

        if ($id < 1) {
            return response()->json([
                'success' => false,

                'message' =>
                    'Invalid synchronization request identifier.',

                'code' =>
                    'INVALID_SYNC_REQUEST_ID',
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Retrieve Local Synchronization Request
        |--------------------------------------------------------------------------
        */

        $syncRequest = HrisSyncRequest::query()
            ->find($id);

        if ($syncRequest === null) {
            return response()->json([
                'success' => false,

                'message' =>
                    'Synchronization request not found.',

                'code' =>
                    'HRIS_SYNC_REQUEST_NOT_FOUND',
            ], 404);
        }

        /*
        |--------------------------------------------------------------------------
        | Compare Stored Snapshots
        |--------------------------------------------------------------------------
        */

        try {
            $comparison = $this->comparisonService
                ->compare($syncRequest);

        } catch (LogicException $exception) {
            /*
             * Do not expose snapshot contents,
             * raw exception messages, or source hashes.
             */

            return response()->json([
                'success' => false,

                'message' =>
                    'The synchronization request contains invalid or inconsistent snapshot data.',

                'code' =>
                    'HRIS_SYNC_SNAPSHOT_INVALID',
            ], 409);
        }

        /*
        |--------------------------------------------------------------------------
        | Return Detailed Accounting Response
        |--------------------------------------------------------------------------
        */

        $resource = new HrisSyncRequestDetailResource(
            $syncRequest,
            $comparison
        );

        return response()->json([
            'success' => true,

            'message' =>
                'Synchronization request retrieved successfully.',

            'data' => $resource->resolve($request),
        ], 200)->header(
                'Cache-Control',
                'private, no-store'
            );
    }
}