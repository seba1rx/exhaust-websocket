<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Maintenance;

use ExhaustWebsocket\Contracts\Server;
use ExhaustWebsocket\Exceptions\ServerUnavailable;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Support\Clock;
use ExhaustWebsocket\Support\SystemClock;
use ExhaustWebsocket\Tabs\TabRegistry;

/**
 * Métricas del package, en formato de texto de Prometheus. Solo números agregados: nunca tenants, usuarios, canales ni
 * contenido de mensajes (no hay etiquetas), así que la salida se puede enviar a un monitor externo sin filtrar datos.
 * Una caída de Centrifugo no es un error aquí: se informa con `exhaust_websocket_up 0`. Las conexiones salen de la API
 * `info` de Centrifugo, que cada nodo actualiza cada pocos segundos: el valor va unos segundos atrasado.
 */
final class Metrics
{
    /**
     * @param Publisher $publisher Cola de publicación.
     * @param Server $server Centrifugo.
     * @param TabRegistry|null $tabs Registro de tabs, si la app lo usa.
     * @param int $connectedWithin Segundos desde la última renovación en los que un tab cuenta como conectado.
     * @param Clock $clock Fuente de la hora.
     */
    public function __construct(
        private readonly Publisher $publisher,
        private readonly Server $server,
        private readonly ?TabRegistry $tabs,
        private readonly int $connectedWithin,
        private readonly Clock $clock = new SystemClock(),
    ) {
    }

    /**
     * @param float $infoTimeout Segundos máximos de espera a Centrifugo (la salud usa uno corto).
     * @return array<string, array{help: string, type: string, value: int}> Nombre => descripción, tipo y valor. Una
     *         métrica sin dato (p. ej. las conexiones con Centrifugo caído) no aparece.
     */
    public function collect(float $infoTimeout = 3.0): array
    {
        $now = $this->clock->now();
        $m = [];
        try {
            $info = $this->server->info($infoTimeout);
            $m['exhaust_websocket_up'] = ['help' => 'Centrifugo answers (1) or not (0)', 'type' => 'gauge', 'value' => 1];
            $m['exhaust_websocket_clients'] = ['help' => 'Open connections (as reported by Centrifugo, a few seconds behind)', 'type' => 'gauge', 'value' => $info['clients']];
        } catch (ServerUnavailable) {
            $m['exhaust_websocket_up'] = ['help' => 'Centrifugo answers (1) or not (0)', 'type' => 'gauge', 'value' => 0];
        }
        $backlog = $this->publisher->backlog();
        $m['exhaust_websocket_outbox_pending'] = ['help' => 'Messages waiting in the outbox', 'type' => 'gauge', 'value' => $backlog['pending']];
        $m['exhaust_websocket_outbox_due'] = ['help' => 'Outbox messages ready to be sent now', 'type' => 'gauge', 'value' => $backlog['due']];
        $m['exhaust_websocket_outbox_retrying'] = ['help' => 'Outbox messages that already failed or are being sent', 'type' => 'gauge', 'value' => $backlog['retrying']];
        $m['exhaust_websocket_outbox_overdue_seconds'] = ['help' => 'How long the oldest due message has waited (grows if websocket:maintain stops)', 'type' => 'gauge', 'value' => $backlog['overdue_seconds']];
        if ($this->tabs !== null) {
            $m['exhaust_websocket_tabs_known'] = ['help' => 'Tabs in the registry', 'type' => 'gauge', 'value' => $this->tabs->count(0)];
            $m['exhaust_websocket_tabs_connected'] = ['help' => 'Tabs that renewed their connection recently', 'type' => 'gauge', 'value' => $this->tabs->count($now - $this->connectedWithin)];
            $last = $this->tabs->lastActivity();
            if ($last !== null) {
                $m['exhaust_websocket_last_renewal_age_seconds'] = ['help' => 'Seconds since any tab renewed its connection', 'type' => 'gauge', 'value' => max(0, $now - $last)];
            }
        }
        return $m;
    }

    /**
     * @return string Texto de exposición de Prometheus (termina en salto de línea).
     */
    public function prometheus(): string
    {
        $out = '';
        foreach ($this->collect() as $name => $metric) {
            $out .= "# HELP {$name} {$metric['help']}\n# TYPE {$name} {$metric['type']}\n{$name} {$metric['value']}\n";
        }
        return $out;
    }
}
