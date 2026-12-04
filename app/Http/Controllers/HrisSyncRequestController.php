<?php

namespace App\Http\Controllers;

use App\Http\Resources\HrisSyncRequestResource;
use App\Models\HrisSyncRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class HrisSyncRequestController extends Controller
{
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
}