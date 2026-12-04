<?php

namespace App\Http\Controllers;

use App\Http\Requests\HrisDetectionPreviewRequest;
use App\Services\Hris\HrisDetectionPipelineService;
use App\Services\Hris\HrisDetectionSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class HrisDetectionController extends Controller
{
    public function __construct(
        private readonly HrisDetectionPipelineService $pipeline,
        private readonly HrisDetectionSummaryService $summaryService,
    ) {
    }

    /**
     * GET /api/v1/hris/detection/status
     */
    public function status(): JsonResponse
    {
        $hrisConnected = $this->isConnected('hris');

        $payrollConnected = $this->isConnected('mariadb');

        $healthy = $hrisConnected && $payrollConnected;

        return response()->json([
            'success' => $healthy,

            'message' => $healthy
                ? 'HRIS detection services are available.'
                : 'One or more database connections are unavailable.',

            'data' => [
                'hris_connected' => $hrisConnected,

                'payroll_connected' => $payrollConnected,

                'detection_mode' => 'dry_run',

                'execution_enabled' => false,

                'automatic_approval_enabled' => false,

                'automatic_sync_enabled' => false,

                'checked_at' => now()->toIso8601String(),
            ],
        ], $healthy ? 200 : 503);
    }

    /**
     * GET /api/v1/hris/detection/summary
     */
    public function summary(): JsonResponse
    {
        return response()->json([
            'success' => true,

            'message' =>
                'HRIS synchronization summary retrieved successfully.',

            'data' => $this->summaryService->getSummary(),
        ]);
    }

    /**
     * POST /api/v1/hris/detection/preview
     */
    public function preview(
        HrisDetectionPreviewRequest $request
    ): JsonResponse {
        $lock = Cache::lock(
            'hris:detection:api-preview',
            600
        );

        if (!$lock->get()) {
            return response()->json([
                'success' => false,

                'message' =>
                    'An HRIS detection preview is already running.',

                'code' => 'HRIS_DETECTION_IN_PROGRESS',

                'data' => null,
            ], 409);
        }

        try {
            $summary = $this->pipeline->run(
                dryRun: true,
                chunkSize: $request->chunkSize()
            );

            return response()->json([
                'success' => true,

                'message' =>
                    'HRIS detection preview completed successfully.',

                'data' => $summary,
            ]);

        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'success' => false,

                'message' =>
                    'Unable to complete HRIS detection preview.',

                'code' => 'HRIS_DETECTION_FAILED',

                'data' => null,
            ], 503);

        } finally {
            $lock->release();
        }
    }

    private function isConnected(
        string $connection
    ): bool {
        try {
            DB::connection($connection)
                ->select('SELECT 1');

            return true;

        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}