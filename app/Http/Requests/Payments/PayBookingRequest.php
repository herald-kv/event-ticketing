<?php

declare(strict_types=1);

namespace App\Http\Requests\Payments;

use App\Enums\SimulatedOutcome;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class PayBookingRequest extends FormRequest
{
    /**
     * Returns the policy Response (not a bool) so "deny as not found" stays a 404.
     */
    public function authorize(): Response
    {
        return Gate::inspect('pay', $this->route('booking'));
    }

    /**
     * `outcome` steers the simulated provider in demos and tests. It is refused in production.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'outcome' => [
                Rule::prohibitedIf(app()->isProduction()),
                'sometimes',
                Rule::enum(SimulatedOutcome::class),
            ],
        ];
    }

    public function outcome(): SimulatedOutcome
    {
        return SimulatedOutcome::tryFrom($this->string('outcome')->value()) ?? SimulatedOutcome::Success;
    }
}
