<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\StatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StatsController extends Controller
{
    public function __construct(private readonly StatsService $stats) {}

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate(['event_id' => ['sometimes', 'integer', 'exists:events,id']]);

        $data = isset($validated['event_id'])
            ? $this->stats->forEvent((int) $validated['event_id'])
            : $this->stats->global();

        return response()->json(['data' => $data]);
    }
}
