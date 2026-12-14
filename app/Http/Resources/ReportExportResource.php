<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\ReportStatus;
use App\Models\ReportExport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ReportExport
 */
final class ReportExportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'status' => $this->status->value,
            'error' => $this->error,
            'created_at' => $this->created_at->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'download_url' => $this->status === ReportStatus::Ready
                ? route('admin.reports.download', $this->id)
                : null,
        ];
    }
}
