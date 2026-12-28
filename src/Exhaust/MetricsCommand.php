<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Console\Command;

/**
 * `websocket:metrics`: escribe las métricas en formato Prometheus. Pensado para el colector de archivos de texto
 * (`node_exporter`) o para una tarea programada: así no hace falta publicar ninguna ruta HTTP con métricas.
 */
final class MetricsCommand extends Command
{
    public string $signature = 'websocket:metrics';
    public string $description = 'Prints the websocket metrics in Prometheus text format';

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $metrics = Websocket::services()->metrics ?? throw new \LogicException('Metrics are not configured');
        $this->output->write($metrics->prometheus());
        return self::SUCCESS;
    }
}
