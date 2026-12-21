<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Console\Command;

/** `websocket:maintain`: entrega lo pendiente del outbox y limpia llamadas vencidas y tabs viejos. */
final class MaintainCommand extends Command
{
    public string $signature = 'websocket:maintain';
    public string $description = 'Delivers pending websocket messages and purges expired calls and old tab records';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $housekeeping = Websocket::services()->housekeeping ?? throw new \LogicException('Housekeeping is not configured');
        $done = $housekeeping->run();
        $this->line(sprintf('sent=%d tabs_purged=%d', $done['sent'], $done['tabsPurged']));
        return self::SUCCESS;
    }
}
