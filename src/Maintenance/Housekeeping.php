<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Maintenance;

use ExhaustWebsocket\Contracts\CallStore;
use ExhaustWebsocket\Contracts\UsedTickets;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Support\Clock;
use ExhaustWebsocket\Support\SystemClock;
use ExhaustWebsocket\Tabs\TabRegistry;

/**
 * Tareas periódicas del package, pensadas para correr cada minuto desde el planificador de la app: entregar lo que el
 * outbox dejó pendiente, borrar llamadas vencidas y podar el registro de tabs.
 *
 * No marca tabs como inactivos (`TabReaper`): los datos de cada tab viven en la sesión del usuario, que solo se puede
 * abrir dentro de una petición de esa sesión.
 */
final class Housekeeping
{
    /** Segundos de desfase de reloj entre nodos que tolera el registro de tickets usados. */
    private const TICKET_CLOCK_MARGIN = 60;

    /**
     * @param Publisher $publisher Publicación con cola y reintento.
     * @param CallStore $calls Llamadas pendientes.
     * @param TabRegistry|null $tabs Registro de tabs, si la app lo usa.
     * @param int $tabRetentionSeconds Cuánto se conserva un tab sin verse antes de podarlo. Debe superar la gracia de
     *        `TabLiveness`: un tab podado vuelve a ser «desconocido» y ya no se puede marcar como vencido.
     * @param Clock $clock Fuente de la hora.
     * @param UsedTickets|null $usedTickets Tickets usados: se borran los ya vencidos.
     */
    public function __construct(
        private readonly Publisher $publisher,
        private readonly CallStore $calls,
        private readonly ?TabRegistry $tabs,
        private readonly int $tabRetentionSeconds,
        private readonly Clock $clock = new SystemClock(),
        private readonly ?UsedTickets $usedTickets = null,
    ) {
    }

    /**
     * @return array{sent: int, tabsPurged: int} Mensajes entregados y tabs podados. Si Centrifugo está caído, `sent` es 0
     *         y el resto del trabajo sigue: nada de esto debe depender de que Centrifugo responda.
     */
    public function run(): array
    {
        $now = $this->clock->now();
        $sent = $this->publisher->flush();
        $this->calls->purge($now);
        $purged = $this->tabs?->purge($now - $this->tabRetentionSeconds) ?? 0;
        // con margen: un nodo con el reloj adelantado no debe olvidar un ticket que otro nodo aún acepta
        $this->usedTickets?->purge($now - self::TICKET_CLOCK_MARGIN);
        return ['sent' => $sent, 'tabsPurged' => $purged];
    }
}
