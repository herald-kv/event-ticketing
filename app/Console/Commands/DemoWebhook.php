<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\Demo\DemoToolkit;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('demo:webhook {payment : Payment attempt id}
    {--status=succeeded : succeeded|failed}
    {--replay : Deliver the same signed webhook twice}
    {--tamper : Change the body after signing}
    {--wrong-amount : Report a different amount (validly signed)}')]
#[Description('Demo: (re)deliver a signed provider webhook for a payment attempt')]
final class DemoWebhook extends Command
{
    public function handle(DemoToolkit $toolkit): int
    {
        if ($this->laravel->isProduction()) {
            $this->components->error('Demo commands are disabled in production.');

            return self::FAILURE;
        }

        $mode = match (true) {
            (bool) $this->option('replay') => 'replay',
            (bool) $this->option('tamper') => 'tamper',
            (bool) $this->option('wrong-amount') => 'wrong_amount',
            default => 'deliver',
        };

        try {
            $deliveries = $toolkit->redeliverWebhook(
                Payment::query()->findOrFail((int) $this->argument('payment')),
                $mode,
                (string) $this->option('status'),
            );
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($deliveries as $d) {
            $this->line(sprintf('Delivery %d -> HTTP %d %s', $d['delivery'], $d['status'], json_encode($d['body'])));
        }

        return self::SUCCESS;
    }
}
