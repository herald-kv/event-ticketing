<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\BookingStatus;
use App\Enums\ReportStatus;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\ReportExport;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Streams an event's sales to a private CSV, 500 bookings at a time, so memory
 * stays flat however large the event is.
 */
final class GenerateSalesReport implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const string DISK = 'local';

    public const array HEADER = [
        'booking_id', 'attendee_name', 'attendee_email', 'quantity', 'amount', 'currency',
        'booking_status', 'payment_status', 'transaction_id', 'booked_at', 'confirmed_at', 'cancelled_at',
    ];

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public readonly int $reportId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 180];
    }

    public function uniqueId(): string
    {
        return (string) $this->reportId;
    }

    public function handle(): void
    {
        $report = ReportExport::query()->find($this->reportId);

        if ($report === null || $report->status === ReportStatus::Ready) {
            return;
        }

        $disk = Storage::disk(self::DISK);
        $path = "reports/sales-event-{$report->event_id}-".Str::uuid().'.csv';
        $disk->makeDirectory('reports');
        $handle = fopen($disk->path($path), 'wb') ?: throw new RuntimeException('Cannot open report file.');

        try {
            fputcsv($handle, self::HEADER, escape: '');

            Booking::query()
                ->where('event_id', $report->event_id)
                ->whereIn('status', [BookingStatus::Confirmed, BookingStatus::Cancelled])
                ->with(['user:id,name,email', 'latestPayment'])
                ->chunkById(500, function (Collection $bookings) use ($handle): void {
                    $bookings
                        ->map($this->toRow(...))
                        ->each(fn (array $row): int|false => fputcsv($handle, $row, escape: ''));
                });
        } finally {
            fclose($handle);
        }

        $report->forceFill([
            'status' => ReportStatus::Ready,
            'path' => $path,
            'completed_at' => now(),
        ])->save();
    }

    public function failed(?Throwable $exception): void
    {
        ReportExport::query()->whereKey($this->reportId)->update([
            'status' => ReportStatus::Failed,
            'error' => 'Report generation failed. Please try again.',
        ]);

        Log::error('Sales report generation failed.', [
            'report_id' => $this->reportId,
            'exception' => $exception !== null ? $exception::class : null,
        ]);
    }

    /**
     * @return list<string|int>
     */
    private function toRow(Booking $booking): array
    {
        $payment = $booking->latestPayment;

        return [
            $booking->id,
            self::safeCell($booking->user->name),
            self::safeCell($booking->user->email),
            $booking->quantity,
            sprintf('%d.%02d', intdiv($booking->amount_paise, 100), $booking->amount_paise % 100),
            $booking->currency,
            $booking->status->value,
            $payment instanceof Payment ? $payment->status->value : '',
            $payment instanceof Payment ? (string) $payment->provider_transaction_id : '',
            $booking->created_at->toIso8601String(),
            $booking->confirmed_at?->toIso8601String() ?? '',
            $booking->cancelled_at?->toIso8601String() ?? '',
        ];
    }

    /**
     * CSV injection guard: a cell starting with = + - @ (or a tab or carriage return)
     * would be run as a formula by spreadsheet software.
     */
    private static function safeCell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
