<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Event;
use App\Services\Demo\DemoToolkit;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('demo:stampede
    {event? : Existing event id (omit to create a fresh event)}
    {--seats=5 : Seats for a fresh event}
    {--concurrency=50 : Number of simultaneous booking attempts (separate processes)}
    {--quantity=1 : Tickets per attempt}')]
#[Description('Demo: fire genuinely concurrent booking attempts at one event and prove nothing is oversold')]
final class DemoStampede extends Command
{
    public function handle(DemoToolkit $toolkit): int
    {
        if ($this->laravel->isProduction()) {
            $this->components->error('Demo commands are disabled in production.');

            return self::FAILURE;
        }

        $concurrency = max(1, (int) $this->option('concurrency'));
        $quantity = max(1, (int) $this->option('quantity'));
        $event = $this->argument('event') !== null
            ? Event::query()->findOrFail((int) $this->argument('event'))
            : $toolkit->freshStampedeEvent(max(1, (int) $this->option('seats')));

        $this->components->info(sprintf(
            'Event #%d "%s": %d of %d seats available. Launching %d processes, %d ticket(s) each...',
            $event->id, $event->title, $event->available_seats, $event->total_seats, $concurrency, $quantity,
        ));

        $results = $toolkit->runProcessStampede($event, $concurrency, $quantity);
        $inventory = $toolkit->inventory($event);

        $this->table(['Outcome', 'Requests'], [
            ['Booked', $results->where('ok', true)->count()],
            ...$results->where('ok', false)->countBy('code')
                ->map(fn (int $count, string $code): array => ["Rejected: {$code}", $count])->values()->all(),
        ]);

        $this->table(['Inventory', 'Value'], [
            ['Total seats', $inventory['total_seats']],
            ['Held or sold', $inventory['occupied']],
            ['Available now', $inventory['available']],
            ['Slowest request (incl. lock wait)', $results->max('waited_ms').' ms'],
        ]);

        $inventory['consistent']
            ? $this->components->info('No overselling: available + held/sold = total, and available >= 0.')
            : $this->components->error('INVENTORY INCONSISTENT.');

        return self::SUCCESS;
    }
}
