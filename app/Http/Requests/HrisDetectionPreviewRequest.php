<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class HrisDetectionPreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(
            'hris.sync.execute'
        ) ?? false;
    }

    public function rules(): array
    {
        return [
            'chunk_size' => [
                'sometimes',
                'integer',
                'min:1',
                'max:1000',
            ],

            // Persistence is deliberately unavailable
            // through this endpoint.

            'execute' => ['prohibited'],
            'dry_run' => ['prohibited'],
        ];
    }

    public function chunkSize(): int
    {
        return (int) $this->validated(
            'chunk_size',
            200
        );
    }
}