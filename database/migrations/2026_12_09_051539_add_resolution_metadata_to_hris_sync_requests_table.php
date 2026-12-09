<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    protected $connection = 'mariadb';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::connection('mariadb')
            ->table(
                'hris_sync_requests',
                function (Blueprint $table) {

                    /*
                    |--------------------------------------------------------------------------
                    | Accounting Resolution Metadata
                    |--------------------------------------------------------------------------
                    */

                    $table->foreignId('resolved_by')
                        ->nullable()
                        ->constrained('users')
                        ->restrictOnDelete();

                    $table->timestamp('resolved_at')
                        ->nullable();

                    $table->string('resolution_reason', 100)
                        ->nullable();

                    $table->text('resolution_remarks')
                        ->nullable();

                    /*
                    |--------------------------------------------------------------------------
                    | Replacement Request Reference
                    |--------------------------------------------------------------------------
                    */

                    $table->foreignId('replacement_request_id')
                        ->nullable()
                        ->constrained('hris_sync_requests')
                        ->restrictOnDelete();

                    /*
                    |--------------------------------------------------------------------------
                    | Resolution Index
                    |--------------------------------------------------------------------------
                    */

                    $table->index(
                        ['status', 'resolved_at'],
                        'hris_sync_requests_resolution_idx'
                    );
                }
            );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('mariadb')
            ->table(
                'hris_sync_requests',
                function (Blueprint $table) {

                    $table->dropForeign([
                        'resolved_by',
                    ]);

                    $table->dropForeign([
                        'replacement_request_id',
                    ]);

                    $table->dropIndex(
                        'hris_sync_requests_resolution_idx'
                    );

                    $table->dropColumn([
                        'resolved_by',
                        'resolved_at',
                        'resolution_reason',
                        'resolution_remarks',
                        'replacement_request_id',
                    ]);
                }
            );
    }
};