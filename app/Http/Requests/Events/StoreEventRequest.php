<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Models\Event;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StoreEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Event::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'venue' => ['required', 'string', 'max:200'],
            'starts_at' => ['required', 'date', 'after:now'],
            'total_seats' => ['required', 'integer', 'min:1', 'max:100000'],
            'price_paise' => ['required', 'integer', 'min:0', 'max:100000000'],
        ];
    }
}
