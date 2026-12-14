<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('event')) ?? false;
    }

    /**
     * `available_seats`, `status` and `organiser_id` are not accepted: they are
     * system-managed. Capacity changes go through `total_seats` only.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'max:200'],
            'venue' => ['sometimes', 'string', 'max:200'],
            'starts_at' => ['sometimes', 'date', 'after:now'],
            'total_seats' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'price_paise' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
        ];
    }
}
