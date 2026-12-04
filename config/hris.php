<?php

return [

    /*
    |--------------------------------------------------------------------------
    | HRIS Synchronization Execution
    |--------------------------------------------------------------------------
    |
    | Controls whether approved synchronization requests
    | may be executed through the Payroll REST API.
    |
    | Keep disabled until synchronization integrity,
    | authorization, and rollback tests are completed.
    |
    */

    'synchronization' => [

        'execution_enabled' => env(
            'HRIS_SYNC_EXECUTION_ENABLED',
            false
        ),

    ],

];