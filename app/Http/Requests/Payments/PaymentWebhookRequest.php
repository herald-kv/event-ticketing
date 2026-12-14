<?php

declare(strict_types=1);

namespace App\Http\Requests\Payments;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class PaymentWebhookRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'id' => ['required', 'string', 'max:150'],
            'transaction_id' => ['required', 'string', 'max:100'],
            'reference' => ['required', 'string', 'max:64'],
            'amount_paise' => ['required', 'integer', 'min:0'],
            'currency' => ['required', 'string', 'size:3'],
            'status' => ['required', 'string', 'in:succeeded,failed'],
        ];
    }
}
