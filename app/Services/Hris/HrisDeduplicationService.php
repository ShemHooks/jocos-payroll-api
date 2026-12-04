<?php

namespace App\Services\Hris;

use InvalidArgumentException;

class HrisDeduplicationService
{
    public const KEY_VERSION = 1;

    public function __construct(
        private readonly HrisSourceHashService $hashService,
    ) {
    }

    /**
     * Generate a deterministic synchronization event key.
     */
    public function generate(
        int $hrisEmployeeId,
        ?int $hrisAppointmentId,
        string $sourceHash,
        ?string $previousEmployeeHash = null,
        ?int $previousApprovalId = null,
        ?string $previousAppointmentHash = null,
        ?int $previousSyncRequestId = null,
    ): string {
        $this->validateIdentifier(
            $hrisEmployeeId,
            'hris_employee_id'
        );

        $this->validateNullableIdentifier(
            $hrisAppointmentId,
            'hris_appointment_id'
        );

        $this->validateNullableIdentifier(
            $previousApprovalId,
            'previous_approval_id'
        );

        $this->validateNullableIdentifier(
            $previousSyncRequestId,
            'previous_sync_request_id'
        );

        $this->validateHash(
            $sourceHash,
            'source_hash'
        );

        $this->validateNullableHash(
            $previousEmployeeHash,
            'previous_employee_hash'
        );

        $this->validateNullableHash(
            $previousAppointmentHash,
            'previous_appointment_hash'
        );

        if (
            ($previousApprovalId === null) !==
            ($previousAppointmentHash === null)
        ) {
            throw new InvalidArgumentException(
                'Previous approval ID and appointment hash '
                . 'must be provided together.'
            );
        }

        $payload = [
            'key_version' => self::KEY_VERSION,

            'domain' => 'hris_sync_event',

            'hris_employee_id' => $hrisEmployeeId,

            'hris_appointment_id' => $hrisAppointmentId,

            'source_hash' => $sourceHash,

            'previous_employee_hash' =>
                $previousEmployeeHash,

            'previous_approval_id' =>
                $previousApprovalId,

            'previous_appointment_hash' =>
                $previousAppointmentHash,

            'previous_sync_request_id' =>
                $previousSyncRequestId,
        ];

        return hash(
            HrisSourceHashService::ALGORITHM,
            $this->hashService->canonicalJson($payload)
        );
    }

    /**
     * Validate a generated deduplication key.
     */
    public function isValidKey(
        string $key
    ): bool {
        return $this->hashService->isValidHash($key);
    }

    /**
     * Compare two synchronization event keys.
     */
    public function matches(
        string $firstKey,
        string $secondKey
    ): bool {
        return $this->hashService->matches(
            $firstKey,
            $secondKey
        );
    }

    private function validateIdentifier(
        int $value,
        string $field
    ): void {
        if ($value < 1) {
            throw new InvalidArgumentException(
                "Field [{$field}] must be a positive integer."
            );
        }
    }

    private function validateNullableIdentifier(
        ?int $value,
        string $field
    ): void {
        if ($value === null) {
            return;
        }

        $this->validateIdentifier(
            $value,
            $field
        );
    }

    private function validateHash(
        string $value,
        string $field
    ): void {
        if (!$this->hashService->isValidHash($value)) {
            throw new InvalidArgumentException(
                "Field [{$field}] must be a valid SHA-256 hash."
            );
        }
    }

    private function validateNullableHash(
        ?string $value,
        string $field
    ): void {
        if ($value === null) {
            return;
        }

        $this->validateHash(
            $value,
            $field
        );
    }
}