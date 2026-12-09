<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\HrisDetectionController;
use App\Http\Controllers\HrisSyncRequestController;
use App\Http\Controllers\HrisRequestWorkflowController;
use App\Http\Controllers\HrisSynchronizationController;
use App\Support\ApiResponse;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    /*
    |--------------------------------------------------------------------------
    | Public Routes
    |--------------------------------------------------------------------------
    */

    Route::get('/health', function () {
        return ApiResponse::success([
            'service' => 'PGNO Payroll API',
            'version' => 'v1',
            'status' => 'healthy',
        ], 'API is operational.');
    });

    /*
    |--------------------------------------------------------------------------
    | Authentication
    |--------------------------------------------------------------------------
    */

    Route::prefix('auth')->group(function () {

        Route::post('/login', [
            AuthController::class,
            'login',
        ])->middleware('throttle:login');

        Route::middleware([
            'auth:sanctum',
            'account.active',
        ])->group(function () {

            Route::get('/me', [
                AuthController::class,
                'me',
            ]);

            Route::post('/change-password', [
                AuthController::class,
                'changePassword',
            ])->middleware('throttle:auth-change-password');

            Route::post('/logout', [
                AuthController::class,
                'logout',
            ]);

            Route::get('/permissions', [
                AuthController::class,
                'permissions',
            ])->middleware('password.changed');
        });
    });

    /*
    |--------------------------------------------------------------------------
    | Protected Business Routes
    |--------------------------------------------------------------------------
    */

    Route::middleware([
        'auth:sanctum',
        'account.active',
        'password.changed',
    ])->group(function () {

        /*
        |--------------------------------------------------------------------------
        | System Administration
        |--------------------------------------------------------------------------
        */

        // User management
        // Role management
        // Organizational unit management
        // Organizational assignments
        // HRIS department access mappings

        /*
        |--------------------------------------------------------------------------
        | HRIS Integration
        |--------------------------------------------------------------------------
        */

        // HRIS reference data
        // HRIS employee records
        // HRIS appointment records

        /*
        |--------------------------------------------------------------------------
        | Accounting
        |--------------------------------------------------------------------------
        */

        // Synchronization review
        // Synchronization approval
        // Approved record synchronization
        // Payroll employee eligibility
        // Appointment approval history

        /*
        |--------------------------------------------------------------------------
        | Payroll Management
        |--------------------------------------------------------------------------
        */

        // Approved employee registry
        // Payroll preparation
        // Payroll submission
        // Payroll review

        /*
        |--------------------------------------------------------------------------
        | Treasury
        |--------------------------------------------------------------------------
        */

        // Approved payroll records
        // Treasury exports

    });

    /*
    |--------------------------------------------------------------------------
    | HRIS Detection
    |--------------------------------------------------------------------------
    */

    Route::prefix('hris/detection')
        ->middleware([
            'auth:sanctum',
            'account.active',
            'password.changed',
            'role:accounting',
            'permission:hris.sync.view',
        ])
        ->controller(HrisDetectionController::class)
        ->group(function () {

            Route::get('/status', 'status')
                ->name('hris.detection.status');

            Route::get('/summary', 'summary')
                ->name('hris.detection.summary');

            Route::post('/preview', 'preview')
                ->middleware([
                    'permission:hris.sync.execute',
                    'throttle:hris-detection-preview',
                ])
                ->name('hris.detection.preview');
        });

    /*
    |--------------------------------------------------------------------------
    | HRIS Synchronization Requests
    |--------------------------------------------------------------------------
    */

    Route::prefix('hris/sync')
        ->middleware([
            'auth:sanctum',
            'account.active',
            'password.changed',
            'role:accounting',
            'permission:hris.sync.view',
        ])
        ->group(function () {

            /*
            |--------------------------------------------------------------------------
            | Synchronization Queue
            |--------------------------------------------------------------------------
            */

            Route::get('/requests', [
                HrisSyncRequestController::class,
                'index',
            ])->name('hris.sync.requests.index');

            /*
            |--------------------------------------------------------------------------
            | Synchronization Request Details
            |--------------------------------------------------------------------------
            */

            Route::get('/requests/{id}', [
                HrisSyncRequestController::class,
                'show',
            ])
                ->whereNumber('id')
                ->name('hris.sync.requests.show');

            /*
            |--------------------------------------------------------------------------
            | Accounting Review
            |--------------------------------------------------------------------------
            */

            Route::post('/requests/{id}/review', [
                HrisRequestWorkflowController::class,
                'review',
            ])
                ->whereNumber('id')
                ->middleware('permission:hris.sync.review')
                ->name('hris.sync.requests.review');

            /*
            |--------------------------------------------------------------------------
            | Accounting Approval
            |--------------------------------------------------------------------------
            */

            Route::post('/requests/{id}/approve', [
                HrisRequestWorkflowController::class,
                'approve',
            ])
                ->whereNumber('id')
                ->middleware([
                    'permission:hris.sync.review',
                    'permission:hris.sync.approve',
                ])
                ->name('hris.sync.requests.approve');

            /*
            |--------------------------------------------------------------------------
            | Return Request for Correction
            |--------------------------------------------------------------------------
            */

            Route::post('/requests/{id}/return', [
                HrisRequestWorkflowController::class,
                'returnRequest',
            ])
                ->whereNumber('id')
                ->middleware('permission:hris.sync.review')
                ->name('hris.sync.requests.return');

            /*
            |--------------------------------------------------------------------------
            | Stale Approval Resolution
            |--------------------------------------------------------------------------
            |
            | The endpoint is registered but remains disabled
            | at the controller level until replacement
            | coordination safeguards are completed.
            |
            */

            Route::post('/requests/{id}/resolve', [
                HrisRequestWorkflowController::class,
                'resolve',
            ])
                ->whereNumber('id')
                ->middleware([
                    'permission:hris.sync.review',
                    'permission:hris.sync.approve',
                ])
                ->name('hris.sync.requests.resolve');

            /*
            |--------------------------------------------------------------------------
            | Synchronization Execution
            |--------------------------------------------------------------------------
            */

            Route::post('/requests/{id}/execute', [
                HrisSynchronizationController::class,
                'execute',
            ])
                ->whereNumber('id')
                ->middleware('permission:hris.sync.execute')
                ->name('hris.sync.requests.execute');

            /*
            |--------------------------------------------------------------------------
            | Synchronization Retry
            |--------------------------------------------------------------------------
            */

            Route::post('/requests/{id}/retry', [
                HrisSynchronizationController::class,
                'retry',
            ])
                ->whereNumber('id')
                ->middleware('permission:hris.sync.retry')
                ->name('hris.sync.requests.retry');
        });
});