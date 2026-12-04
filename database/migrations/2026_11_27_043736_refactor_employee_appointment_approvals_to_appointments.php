<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    protected $connection = 'mariadb';

    public function up(): void
    {
        $schema = Schema::connection('mariadb');

        // This migration assumes an empty approval table.
        // Existing records require a dedicated backfill migration.
        if (
            DB::connection('mariadb')
                ->table('employee_appointment_approvals')
                ->exists()
        ) {
            throw new RuntimeException(
                'Existing appointment approvals require backfilling.'
            );
        }

        $schema->rename(
            'employee_appointment_approvals',
            'appointments'
        );

        $schema->table('appointments', function (Blueprint $table) {

            // Employment references from HRIS.
            $table->unsignedInteger('nature_id');
            $table->unsignedInteger('type_id');

            // Organizational references.
            $table->unsignedInteger('department_id');
            $table->unsignedInteger('division_id')->nullable();
            $table->unsignedInteger('assigned_department_id')->nullable();
            $table->string('assigned_office_text', 150)->nullable();

            // Position and funding references.
            $table->unsignedInteger('position_id');
            $table->unsignedBigInteger('plantilla_item_id')->nullable();
            $table->unsignedBigInteger('department_fund_source_id')->nullable();

            // Salary information.
            $table->unsignedTinyInteger('salary_grade')->nullable();
            $table->unsignedTinyInteger('step')->nullable();
            $table->date('step_date')->nullable();

            $table->decimal('rate', 12, 2);
            $table->string('rate_period', 20);
            $table->string('pay_schedule', 10);

            // Official HRIS appointment dates.
            $table->date('effective_date');
            $table->date('assumption_date')->nullable();
            $table->date('csc_approval_date')->nullable();
            $table->date('end_date')->nullable();

            // Employment details.
            $table->string('nature_of_work', 100)->nullable();
            $table->string('nature_of_work_specify', 255)->nullable();

            // Payroll activation.
            $table->string('activation_status', 20)
                ->default('scheduled');

            $table->timestamp('activated_at')->nullable();

            $table->foreignId('activated_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();

            // Payroll effective dates remain independent
            // of official HRIS appointment dates.
            $table->date('payroll_effective_date')
                ->nullable()
                ->change();

            // Approved appointments are not automatically active.
            $table->boolean('is_current')
                ->default(false)
                ->change();

            // Query indexes.
            $table->index(
                ['employee_id', 'activation_status'],
                'idx_appointments_employee_activation'
            );

            $table->index(
                ['department_id', 'activation_status'],
                'idx_appointments_department_activation'
            );

            $table->index(
                ['activation_status', 'payroll_effective_date'],
                'idx_appointments_activation_date'
            );

            $table->index(
                'nature_id',
                'idx_appointments_nature'
            );

            $table->index(
                'position_id',
                'idx_appointments_position'
            );
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('mariadb');

        // Prevent accidental loss of approved appointment data.
        if (
            DB::connection('mariadb')
                ->table('appointments')
                ->exists()
        ) {
            throw new RuntimeException(
                'Cannot roll back while appointments exist.'
            );
        }

        $schema->table('appointments', function (Blueprint $table) {

            $table->dropForeign(['activated_by']);

            $table->dropIndex('idx_appointments_employee_activation');
            $table->dropIndex('idx_appointments_department_activation');
            $table->dropIndex('idx_appointments_activation_date');
            $table->dropIndex('idx_appointments_nature');
            $table->dropIndex('idx_appointments_position');

            $table->dropColumn([
                'nature_id',
                'type_id',
                'department_id',
                'division_id',
                'assigned_department_id',
                'assigned_office_text',
                'position_id',
                'plantilla_item_id',
                'department_fund_source_id',
                'salary_grade',
                'step',
                'step_date',
                'rate',
                'rate_period',
                'pay_schedule',
                'effective_date',
                'assumption_date',
                'csc_approval_date',
                'end_date',
                'nature_of_work',
                'nature_of_work_specify',
                'activation_status',
                'activated_at',
                'activated_by',
            ]);

            $table->date('payroll_effective_date')
                ->nullable(false)
                ->change();

            $table->boolean('is_current')
                ->default(true)
                ->change();
        });

        $schema->rename(
            'appointments',
            'employee_appointment_approvals'
        );
    }
};