<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tabs;

use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Support\Clock;
use ExhaustWebsocket\Support\SystemClock;

/** Estado de un tab a partir del registro: sin llamar a Centrifugo, así que funciona aunque esté caído. */
final class TabLiveness
{
    /**
     * @param TabRegistry $registry Registro de tabs.
     * @param int $refreshSeconds Cada cuánto renueva su conexión un tab vivo.
     * @param int $graceSeconds Plazo de gracia: un tab desconectado conserva sus datos este tiempo (por defecto 1 hora).
     * @param Clock $clock Fuente de la hora.
     */
    public function __construct(
        private readonly TabRegistry $registry,
        private readonly int $refreshSeconds = 60,
        private readonly int $graceSeconds = 3600,
        private readonly Clock $clock = new SystemClock(),
    ) {
    }

    /**
     * Un tab vivo renueva cada `refresh` segundos; se le dan dos renovaciones de margen (los navegadores aflojan los
     * temporizadores de un tab en segundo plano).
     *
     * @return int Segundos sin renovar a partir de los cuales deja de considerarse conectado.
     */
    public function connectedWithin(): int
    {
        return 2 * $this->refreshSeconds;
    }

    /**
     * @return int Plazo de gracia en segundos.
     */
    public function grace(): int
    {
        return $this->graceSeconds;
    }

    /**
     * @param Identity $who Usuario.
     * @param string $tab Id del tab.
     * @return TabState Estado del tab.
     */
    public function state(Identity $who, string $tab): TabState
    {
        return $this->stateAt($this->registry->lastSeen($who, $tab));
    }

    /**
     * @param Identity $who Usuario.
     * @return array<string, array{state: TabState, lastSeen: int}> Todos los tabs que el registro conoce del usuario.
     */
    public function tabsOf(Identity $who): array
    {
        $tabs = [];
        foreach ($this->registry->tabsOf($who) as $tab => $seen) {
            $tabs[$tab] = ['state' => $this->stateAt($seen), 'lastSeen' => $seen];
        }
        return $tabs;
    }

    /**
     * ¿El servicio websocket está funcionando? Lo está si algún tab renovó hace poco. Si Centrifugo cae, nadie renueva
     * y todos los tabs parecerían desconectados: en ese caso no se puede afirmar nada y `tabmanager` debe seguir solo.
     *
     * @return bool
     */
    public function healthy(): bool
    {
        $last = $this->registry->lastActivity();
        return $last !== null && $this->clock->now() - $last <= $this->connectedWithin();
    }

    /**
     * @param int|null $seen Última vez vista.
     * @return TabState
     */
    private function stateAt(?int $seen): TabState
    {
        if ($seen === null) {
            return TabState::Unknown;
        }
        $age = $this->clock->now() - $seen;
        return match (true) {
            $age <= $this->connectedWithin() => TabState::Connected,
            $age <= $this->graceSeconds => TabState::Disconnected,
            default => TabState::Expired,
        };
    }
}
