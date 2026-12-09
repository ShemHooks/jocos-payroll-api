<?php

namespace App\Http\Resources;

use App\Models\HrisSyncRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class HrisSyncRequestDetailResource extends JsonResource
{
    public function __construct(
        HrisSyncRequest $resource,
        private readonly array $comparison
    ) {
        parent::__construct($resource);
    }

    /**
     * Transform the synchronization request into
     * a detailed Accounting review response.
     */
    public function toArray(Request $request): array
    {
        $source = $this->source_snapshot ?? [];

        $previous = $this->previous_snapshot ?? [];

        /*
         * Reuse the queue resource's workflow metadata
         * and action availability rules.
         *
         * This ensures consistent behavior between
         * the queue and detail endpoints.
         */

        $queueData = (
            new HrisSyncRequestResource($this->resource)
        )->toArray($request);

        return [

            /*
            |--------------------------------------------------------------------------
            | Request Identification
            |--------------------------------------------------------------------------
            */

            'id' => $this->id,

            'hris_employee_id' =>
                $this->hris_employee_id,

            'hris_appointment_id' =>
                $this->hris_appointment_id,

            'employee_id' =>
                $this->employee_id,

            'request_type' =>
                $this->request_type,

            'request_type_label' =>
                $this->request_type_label,

            'status' =>
                $this->status,

            'status_label' =>
                $this->status_label,

            /*
            |--------------------------------------------------------------------------
            | Employee Information
            |--------------------------------------------------------------------------
            */

            'employee' => [

                'previous' => $this->formatEmployee(
                    $previous['employee'] ?? null
                ),

                'current' => $this->formatEmployee(
                    $source['employee'] ?? null
                ),

            ],

            /*
            |--------------------------------------------------------------------------
            | Appointment Information
            |--------------------------------------------------------------------------
            */

            'appointment' => [

                'included' =>
                    isset($source['appointment']),

                'previous' => $this->formatAppointment(
                    $previous['appointment'] ?? null
                ),

                'current' => $this->formatAppointment(
                    $source['appointment'] ?? null
                ),

            ],

            /*
            |--------------------------------------------------------------------------
            | Snapshot Comparison
            |--------------------------------------------------------------------------
            */

            'comparison' => $this->comparison,

            /*
            |--------------------------------------------------------------------------
            | Accounting Workflow
            |--------------------------------------------------------------------------
            */

            'workflow' => array_merge(
                $queueData['workflow'],
                [
                    'detected_at' =>
                        $this->detected_at?->toIso8601String(),

                    'synced_at' =>
                        $this->synced_at?->toIso8601String(),

                    'remarks' =>
                        $this->remarks,
                ]
            ),

            /*
            |--------------------------------------------------------------------------
            | Resolution Information
            |--------------------------------------------------------------------------
            */

            'resolution' => array_merge(
                $queueData['resolution'],
                [
                    'remarks' =>
                        $this->resolution_remarks,
                ]
            ),

            /*
            |--------------------------------------------------------------------------
            | Synchronization Information
            |--------------------------------------------------------------------------
            */

            'synchronization' => array_merge(
                $queueData['synchronization'],
                [
                    'sync_attempts' =>
                        (int) $this->sync_attempts,

                    'failure' =>
                        $this->formatFailure(),
                ]
            ),

            /*
            |--------------------------------------------------------------------------
            | Available Workflow Actions
            |--------------------------------------------------------------------------
            |
            | Use the same action availability rules
            | as the synchronization queue.
            |
            */

            'actions' => $queueData['actions'],

        ];
    }

    /**
     * Format employee snapshot information.
     */
    private function formatEmployee(
        ?array $employee
    ): ?array {
        if ($employee === null) {
            return null;
        }

        $fullName = trim(
            implode(' ', array_filter([
                $employee['first_name'] ?? null,
                $employee['middle_name'] ?? null,
                $employee['last_name'] ?? null,
                $employee['name_extension'] ?? null,
            ]))
        );

        return [

            'hris_employee_id' =>
                $employee['hris_employee_id'] ?? null,

            'employee_no' =>
                $employee['employee_no'] ?? null,

            'first_name' =>
                $employee['first_name'] ?? null,

            'middle_name' =>
                $employee['middle_name'] ?? null,

            'last_name' =>
                $employee['last_name'] ?? null,

            'name_extension' =>
                $employee['name_extension'] ?? null,

            'full_name' =>
                $fullName !== '' ? $fullName : null,

            'hris_status_id' =>
                $employee['hris_status_id'] ?? null,

            'employment_status' => [

                'code' => data_get(
                    $employee,
                    'status.code'
                ),

                'is_separated' => data_get(
                    $employee,
                    'status.is_separated'
                ),

            ],

            'original_hire_date' =>
                $employee['original_hire_date'] ?? null,

            'separation_date' =>
                $employee['separation_date'] ?? null,

        ];
    }

    /**
     * Format appointment snapshot information.
     */
    private function formatAppointment(
        ?array $appointment
    ): ?array {
        if ($appointment === null) {
            return null;
        }

        return [

            'hris_appointment_id' =>
                $appointment['hris_appointment_id'] ?? null,

            'hris_employee_id' =>
                $appointment['hris_employee_id'] ?? null,

            /*
            |--------------------------------------------------------------------------
            | Employment Information
            |--------------------------------------------------------------------------
            */

            'employment_nature' =>
                $appointment['employment_nature'] ?? null,

            'appointment_type' =>
                $appointment['appointment_type'] ?? null,

            'department' =>
                $appointment['department'] ?? null,

            'assigned_department' =>
                $appointment['assigned_department'] ?? null,

            'assigned_office_text' =>
                $appointment['assigned_office_text'] ?? null,

            'division_id' =>
                $appointment['division_id'] ?? null,

            'position' =>
                $appointment['position'] ?? null,

            'plantilla_item_id' =>
                $appointment['plantilla_item_id'] ?? null,

            'fund_source' =>
                $appointment['fund_source'] ?? null,

            'department_fund_source_id' =>
                $appointment['department_fund_source_id'] ?? null,

            /*
            |--------------------------------------------------------------------------
            | Salary Information
            |--------------------------------------------------------------------------
            */

            'salary' => [

                'rate' =>
                    $appointment['salary_rate'] ?? null,

                'rate_period' =>
                    $appointment['salary_period'] ?? null,

                'salary_grade' =>
                    $appointment['salary_grade'] ?? null,

                'step' =>
                    $appointment['step'] ?? null,

                'step_date' =>
                    $appointment['step_date'] ?? null,

                'pay_schedule' =>
                    $appointment['pay_schedule'] ?? null,

            ],

            /*
            |--------------------------------------------------------------------------
            | Appointment Dates
            |--------------------------------------------------------------------------
            */

            'effective_date' =>
                $appointment['effective_date'] ?? null,

            'assumption_date' =>
                $appointment['assumption_date'] ?? null,

            'csc_approval_date' =>
                $appointment['csc_approval_date'] ?? null,

            'end_date' =>
                $appointment['end_date'] ?? null,

            /*
            |--------------------------------------------------------------------------
            | Additional Information
            |--------------------------------------------------------------------------
            */

            'nature_of_work' =>
                $appointment['nature_of_work'] ?? null,

            'nature_of_work_specify' =>
                $appointment['nature_of_work_specify'] ?? null,

            'is_current' =>
                $appointment['is_current'] ?? null,

        ];
    }

    /**
     * Return sanitized synchronization failure information.
     *
     * Never expose raw exception messages, SQL errors,
     * stack traces, or internal database details.
     */
    private function formatFailure(): ?array
    {
        if (
            $this->status !==
            HrisSyncRequest::STATUS_SYNC_FAILED
        ) {
            return null;
        }

        return match ($this->failure_reason) {

            'SYNCHRONIZATION_VALIDATION_FAILED' => [
                'code' =>
                    'HRIS_SYNC_VALIDATION_FAILED',

                'message' =>
                    'The request failed synchronization validation.',
            ],

            'SYNCHRONIZATION_EXECUTION_FAILED' => [
                'code' =>
                    'HRIS_SYNC_EXECUTION_FAILED',

                'message' =>
                    'Synchronization could not be completed.',
            ],

            default => [
                'code' =>
                    'HRIS_SYNC_FAILED',

                'message' =>
                    'The synchronization request requires investigation.',
            ],

        };
    }
}