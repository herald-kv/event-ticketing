<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payments\PayBookingRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Booking;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;

final class PaymentController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    /**
     * 202: the charge happens asynchronously; the booking is confirmed by the webhook.
     */
    public function store(PayBookingRequest $request, Booking $booking): JsonResponse
    {
        $payment = $this->payments->initiate($booking, $request->outcome());

        return (new PaymentResource($payment))->response()->setStatusCode(202);
    }
}
