<?php

namespace App\Services\Hris;

use InvalidArgumentException;

class HrisSourceHashService
{
    public const ALGORITHM = 'sha256';

    public const HASH_VERSION = 1;

    /**
     * Generate an employee source hash.
     */
    public function hashEmployee(
        array $snapshot
    ): string {
        $this->validateSnapshot(
            $snapshot,
            [
                'schema_version',
                'hris_employee_id',
                'employee_no',
                'hris_status_id',
                'status',
            ]
        );

        return $this->generateHash(
            'employee',
            $snapshot
        );
    }

    /**
     * Generate an appointment source hash.
     */
    public function hashAppointment(
        array $snapshot
    ): string {
        $this->validateSnapshot(
            $snapshot,
            [
                'schema_version',
                'hris_appointment_id',
                'hris_employee_id',
                'salary_rate',
                'salary_period',
                'effective_date',
                'is_current',
            ]
        );

        return $this->generateHash(
            'appointment',
            $snapshot
        );
    }

    /**
     * Generate a combined source hash.
     */
    public function hashCombined(
        array $snapshot
    ): string {
        $this->validateSnapshot(
            $snapshot,
            [
                'schema_version',
                'employee',
                'appointment',
            ]
        );

        if (!is_array($snapshot['employee'])) {
            throw new InvalidArgumentException(
                'Invalid employee snapshot.'
            );
        }

        $employeeHash = $this->hashEmployee(
            $snapshot['employee']
        );

        $appointmentHash = null;

        if ($snapshot['appointment'] !== null) {
            if (!is_array($snapshot['appointment'])) {
                throw new InvalidArgumentException(
                    'Invalid appointment snapshot.'
                );
            }

            $appointmentHash = $this->hashAppointment(
                $snapshot['appointment']
            );

            if (
                $snapshot['employee']['hris_employee_id'] !==
                $snapshot['appointment']['hris_employee_id']
            ) {
                throw new InvalidArgumentException(
                    'Employee and appointment identifiers do not match.'
                );
            }
        }

        return $this->generateHash(
            'combined',
            [
                'schema_version' =>
                    $snapshot['schema_version'],

                'employee_hash' => $employeeHash,

                'appointment_hash' => $appointmentHash,
            ]
        );
    }

    /**
     * Generate a deterministic SHA-256 hash.
     */
    private function generateHash(
        string $type,
        array $snapshot
    ): string {
        $payload = [
            'hash_version' => self::HASH_VERSION,

            'snapshot_type' => $type,

            'snapshot' => $snapshot,
        ];

        return hash(
            self::ALGORITHM,
            $this->canonicalJson($payload)
        );
    }

    /**
     * Convert a snapshot into canonical JSON.
     */
    public function canonicalJson(
        array $snapshot
    ): string {
        return json_encode(
            $this->normalize($snapshot),
            JSON_THROW_ON_ERROR |
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_PRESERVE_ZERO_FRACTION
        );
    }

    /**
     * Recursively normalize array keys.
     *
     * Associative arrays are sorted by key.
     * Sequential lists preserve their order.
     */
    private function normalize(
        mixed $value
    ): mixed {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            foreach ($value as $key => $item) {
                $value[$key] = $this->normalize(
                    $item
                );
            }

            return $value;
        }

        if (
            $value === null ||
            is_string($value) ||
            is_int($value) ||
            is_bool($value)
        ) {
            return $value;
        }

        throw new InvalidArgumentException(
            'Unsupported snapshot value type: '
            . get_debug_type($value)
        );
    }

    /**
     * Validate required snapshot fields.
     */
    private function validateSnapshot(
        array $snapshot,
        array $requiredKeys
    ): void {
        foreach ($requiredKeys as $key) {
            if (!array_key_exists($key, $snapshot)) {
                throw new InvalidArgumentException(
                    "Snapshot field [{$key}] is missing."
                );
            }
        }

        if (
            $snapshot['schema_version'] !==
            HrisSnapshotService::SCHEMA_VERSION
        ) {
            throw new InvalidArgumentException(
                'Unsupported snapshot schema version.'
            );
        }
    }

    /**
     * Validate a SHA-256 hash.
     */
    public function isValidHash(
        string $hash
    ): bool {
        return preg_match(
            '/\A[a-f0-9]{64}\z/',
            $hash
        ) === 1;
    }

    /**
     * Compare two valid source hashes.
     */
    public function matches(
        string $previousHash,
        string $currentHash
    ): bool {
        if (
            !$this->isValidHash($previousHash) ||
            !$this->isValidHash($currentHash)
        ) {
            return false;
        }

        return hash_equals(
            $previousHash,
            $currentHash
        );
    }

    /**
     * Determine whether a source has changed.
     */
    public function hasChanged(
        string $previousHash,
        string $currentHash
    ): bool {
        return !$this->matches(
            $previousHash,
            $currentHash
        );
    }
}