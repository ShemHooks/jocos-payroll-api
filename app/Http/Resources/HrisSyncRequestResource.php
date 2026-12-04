<?php

namespace App\Http\Resources;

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
            | Available Workflow Actions
            |--------------------------------------------------------------------------
            */

            'actions' => [
                'can_review' =>
                    $this->canBeReviewed()
                    && ($user?->hasPermission(
                        'hris.sync.review'
                    ) ?? false),

                'can_approve' =>
                    $this->canBeApproved()
                    && ($user?->hasPermission(
                        'hris.sync.approve'
                    ) ?? false),

                'can_return' =>
                    $this->canBeReturned()
                    && ($user?->hasPermission(
                        'hris.sync.review'
                    ) ?? false),
            ],
        ];
    }
}