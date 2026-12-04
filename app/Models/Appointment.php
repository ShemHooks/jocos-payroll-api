<?php

namespace App\Models;

use App\Models\Hris\Appointment as HrisAppointment;
use App\Models\Hris\Department;
use App\Models\Hris\EmploymentNature;
use App\Models\Hris\AppointmentType;
use App\Models\Hris\Position;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Appointment extends Model
{
    protected $connection = 'mariadb';

    protected $table = 'appointments';

    protected $guarded = ['*'];

    /*
    |--------------------------------------------------------------------------
    | Approval statuses
    |--------------------------------------------------------------------------
    */

    public const STATUS_APPROVED = 'approved';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_REVOKED = 'revoked';

    /*
    |--------------------------------------------------------------------------
    | Payroll activation statuses
    |--------------------------------------------------------------------------
    */

    public const ACTIVATION_SCHEDULED = 'scheduled';

    public const ACTIVATION_ACTIVE = 'active';

    public const ACTIVATION_SUPERSEDED = 'superseded';

    public const ACTIVATION_EXPIRED = 'expired';

    public const ACTIVATION_CANCELLED = 'cancelled';

    /*
    |--------------------------------------------------------------------------
    | Salary periods
    |--------------------------------------------------------------------------
    */

    public const RATE_PERIOD_DAILY = 'daily';

    public const RATE_PERIOD_MONTHLY = 'monthly';

    /*
    |--------------------------------------------------------------------------
    | Pay schedules
    |--------------------------------------------------------------------------
    */

    public const PAY_SCHEDULE_10_25 = '10/25';

    public const PAY_SCHEDULE_15_30 = '15/30';

    /*
    |--------------------------------------------------------------------------
    | Attribute casts
    |--------------------------------------------------------------------------
    */

    protected function casts(): array
    {
        return [
            'employee_id' => 'integer',
            'hris_appointment_id' => 'integer',
            'hris_sync_request_id' => 'integer',

            'version' => 'integer',

            'nature_id' => 'integer',
            'type_id' => 'integer',

            'department_id' => 'integer',
            'division_id' => 'integer',
            'assigned_department_id' => 'integer',

            'position_id' => 'integer',
            'plantilla_item_id' => 'integer',
            'department_fund_source_id' => 'integer',

            'salary_grade' => 'integer',
            'step' => 'integer',
            'step_date' => 'date',

            'rate' => 'decimal:2',

            'effective_date' => 'date',
            'assumption_date' => 'date',
            'csc_approval_date' => 'date',
            'end_date' => 'date',

            'payroll_effective_date' => 'date',
            'payroll_end_date' => 'date',

            'approved_snapshot' => 'array',

            'is_current' => 'boolean',

            'approved_by' => 'integer',
            'approved_at' => 'datetime',

            'activated_by' => 'integer',
            'activated_at' => 'datetime',

            'supersedes_id' => 'integer',
            'superseded_at' => 'datetime',

            'revoked_by' => 'integer',
            'revoked_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Local relationships
    |--------------------------------------------------------------------------
    */

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function syncRequest(): BelongsTo
    {
        return $this->belongsTo(
            HrisSyncRequest::class,
            'hris_sync_request_id'
        );
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'approved_by'
        );
    }

    public function activator(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'activated_by'
        );
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'revoked_by'
        );
    }

    public function previousVersion(): BelongsTo
    {
        return $this->belongsTo(
            self::class,
            'supersedes_id'
        );
    }

    public function succeedingVersions(): HasMany
    {
        return $this->hasMany(
            self::class,
            'supersedes_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Read-only HRIS relationships
    |--------------------------------------------------------------------------
    */

    public function hrisAppointment(): BelongsTo
    {
        return $this->belongsTo(
            HrisAppointment::class,
            'hris_appointment_id'
        );
    }

    public function nature(): BelongsTo
    {
        return $this->belongsTo(
            EmploymentNature::class,
            'nature_id'
        );
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(
            AppointmentType::class,
            'type_id'
        );
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(
            Department::class,
            'department_id'
        );
    }

    public function assignedDepartment(): BelongsTo
    {
        return $this->belongsTo(
            Department::class,
            'assigned_department_id'
        );
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(
            Position::class,
            'position_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Approval scopes
    |--------------------------------------------------------------------------
    */

    public function scopeApproved(
        Builder $query
    ): Builder {
        return $query->where(
            'status',
            self::STATUS_APPROVED
        );
    }

    public function scopeSuperseded(
        Builder $query
    ): Builder {
        return $query->where(
            'status',
            self::STATUS_SUPERSEDED
        );
    }

    public function scopeRevoked(
        Builder $query
    ): Builder {
        return $query->where(
            'status',
            self::STATUS_REVOKED
        );
    }

    public function scopeApprovedBaseline(
        Builder $query
    ): Builder {
        return $query->where(
            'status',
            self::STATUS_APPROVED
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Activation scopes
    |--------------------------------------------------------------------------
    */

    public function scopeScheduled(
        Builder $query
    ): Builder {
        return $query->where(
            'activation_status',
            self::ACTIVATION_SCHEDULED
        );
    }

    public function scopeActive(
        Builder $query
    ): Builder {
        return $query
            ->where(
                'activation_status',
                self::ACTIVATION_ACTIVE
            )
            ->where('is_current', true)
            ->whereIn('status', [
                self::STATUS_APPROVED,
                self::STATUS_SUPERSEDED,
            ]);
    }

    public function scopeCurrent(
        Builder $query
    ): Builder {
        return $query->where(
            'is_current',
            true
        );
    }

    public function scopeExpired(
        Builder $query
    ): Builder {
        return $query->where(
            'activation_status',
            self::ACTIVATION_EXPIRED
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Employee and appointment scopes
    |--------------------------------------------------------------------------
    */

    public function scopeForEmployee(
        Builder $query,
        int $employeeId
    ): Builder {
        return $query->where(
            'employee_id',
            $employeeId
        );
    }

    public function scopeForHrisAppointment(
        Builder $query,
        int $appointmentId
    ): Builder {
        return $query->where(
            'hris_appointment_id',
            $appointmentId
        );
    }

    public function scopeForDepartment(
        Builder $query,
        int $departmentId
    ): Builder {
        return $query->where(
            'department_id',
            $departmentId
        );
    }

    public function scopeLatestVersion(
        Builder $query
    ): Builder {
        return $query
            ->orderByDesc('version')
            ->orderByDesc('id');
    }

    /*
    |--------------------------------------------------------------------------
    | Salary scopes
    |--------------------------------------------------------------------------
    */

    public function scopeDailyRated(
        Builder $query
    ): Builder {
        return $query->where(
            'rate_period',
            self::RATE_PERIOD_DAILY
        );
    }

    public function scopeMonthlyRated(
        Builder $query
    ): Builder {
        return $query->where(
            'rate_period',
            self::RATE_PERIOD_MONTHLY
        );
    }

    public function scopeForPaySchedule(
        Builder $query,
        string $schedule
    ): Builder {
        return $query->where(
            'pay_schedule',
            $schedule
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Payroll applicability scopes
    |--------------------------------------------------------------------------
    */

    public function scopeEffectiveOn(
        Builder $query,
        string $date
    ): Builder {
        return $query
            ->whereNotNull('payroll_effective_date')
            ->whereDate(
                'payroll_effective_date',
                '<=',
                $date
            )
            ->where(function (Builder $query) use ($date) {
                $query
                    ->whereNull('payroll_end_date')
                    ->orWhereDate(
                        'payroll_end_date',
                        '>=',
                        $date
                    );
            });
    }

    public function scopeOverlappingPeriod(
        Builder $query,
        string $startDate,
        string $endDate
    ): Builder {
        return $query
            ->whereNotNull('payroll_effective_date')
            ->whereDate(
                'payroll_effective_date',
                '<=',
                $endDate
            )
            ->where(function (Builder $query) use ($startDate) {
                $query
                    ->whereNull('payroll_end_date')
                    ->orWhereDate(
                        'payroll_end_date',
                        '>=',
                        $startDate
                    );
            });
    }

    public function scopeHistoricalCandidates(
        Builder $query
    ): Builder {
        return $query
            ->whereIn('status', [
                self::STATUS_APPROVED,
                self::STATUS_SUPERSEDED,
            ])
            ->whereIn('activation_status', [
                self::ACTIVATION_ACTIVE,
                self::ACTIVATION_SUPERSEDED,
                self::ACTIVATION_EXPIRED,
            ])
            ->whereNotNull('activated_at');
    }

    /*
    |--------------------------------------------------------------------------
    | Approval helpers
    |--------------------------------------------------------------------------
    */

    public function isApprovedBaseline(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isSuperseded(): bool
    {
        return $this->status === self::STATUS_SUPERSEDED;
    }

    public function isRevoked(): bool
    {
        return $this->status === self::STATUS_REVOKED;
    }

    /*
    |--------------------------------------------------------------------------
    | Activation helpers
    |--------------------------------------------------------------------------
    */

    public function isScheduled(): bool
    {
        return $this->activation_status
            === self::ACTIVATION_SCHEDULED;
    }

    public function isActive(): bool
    {
        return $this->activation_status
            === self::ACTIVATION_ACTIVE
            && $this->is_current
            && in_array($this->status, [
                self::STATUS_APPROVED,
                self::STATUS_SUPERSEDED,
            ], true);
    }

    public function isCurrent(): bool
    {
        return $this->is_current === true;
    }

    public function isExpired(): bool
    {
        return $this->activation_status
            === self::ACTIVATION_EXPIRED;
    }

    /*
    |--------------------------------------------------------------------------
    | Salary helpers
    |--------------------------------------------------------------------------
    */

    public function isDailyRated(): bool
    {
        return $this->rate_period
            === self::RATE_PERIOD_DAILY;
    }

    public function isMonthlyRated(): bool
    {
        return $this->rate_period
            === self::RATE_PERIOD_MONTHLY;
    }

    public function hasValidRatePeriod(): bool
    {
        return in_array($this->rate_period, [
            self::RATE_PERIOD_DAILY,
            self::RATE_PERIOD_MONTHLY,
        ], true);
    }

    public function hasValidPaySchedule(): bool
    {
        return in_array($this->pay_schedule, [
            self::PAY_SCHEDULE_10_25,
            self::PAY_SCHEDULE_15_30,
        ], true);
    }

    public function hasPositiveRate(): bool
    {
        return $this->rate !== null
            && is_numeric($this->rate)
            && (float) $this->rate > 0;
    }

    /*
    |--------------------------------------------------------------------------
    | Versioning and snapshot helpers
    |--------------------------------------------------------------------------
    */

    public function isFirstVersion(): bool
    {
        return $this->version === 1;
    }

    public function hasPreviousVersion(): bool
    {
        return $this->supersedes_id !== null;
    }

    public function matchesSourceHash(
        string $hash
    ): bool {
        return is_string($this->source_hash)
            && hash_equals($this->source_hash, $hash);
    }

    public function snapshotValue(
        string $key,
        mixed $default = null
    ): mixed {
        return data_get(
            $this->approved_snapshot,
            $key,
            $default
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Basic payroll data validation
    |--------------------------------------------------------------------------
    */

    public function hasValidPayrollDates(): bool
    {
        if ($this->payroll_effective_date === null) {
            return false;
        }

        if ($this->payroll_end_date === null) {
            return true;
        }

        return $this->payroll_end_date->greaterThanOrEqualTo(
            $this->payroll_effective_date
        );
    }

    public function hasCompleteBasicPayrollData(): bool
    {
        return $this->hasPositiveRate()
            && $this->hasValidRatePeriod()
            && $this->hasValidPaySchedule()
            && $this->hasValidPayrollDates();
    }

    /*
    |--------------------------------------------------------------------------
    | Display attributes
    |--------------------------------------------------------------------------
    */

    public function getVersionLabelAttribute(): string
    {
        return 'V' . $this->version;
    }

    public function getStatusLabelAttribute(): string
    {
        return ucwords(
            str_replace('_', ' ', $this->status ?? '')
        );
    }

    public function getActivationStatusLabelAttribute(): string
    {
        return ucwords(
            str_replace(
                '_',
                ' ',
                $this->activation_status ?? ''
            )
        );
    }
}