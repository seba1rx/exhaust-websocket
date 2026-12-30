<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Support\Clock;
use ExhaustWebsocket\Support\SystemClock;
use ExhaustWebsocket\Tabs\TabRegistry;
use Seba1rx\TabManager\Contracts\TabPresenceInterface;

/**
 * Presencia de tabs para `seba1rx/tabmanager` (≥ 1.3) a partir del registro de tabs del websocket. Centrifugo renueva
 * cada conexión contra PHP aunque el tab esté oculto o con los temporizadores frenados, así que el registro sabe que un
 * tab vive cuando su latido HTTP calla. Con esto, `cleanupInactiveTabs()` deja de borrar tabs ocultos o recargándose.
 *
 *   $tabManager->setPresence(TabManagerPresence::forSession());   // o Websocket::attachTabManager($tabManager)
 *
 * Solo responde por los tabs del usuario de la sesión (`Session::identity()`), nunca por ids que traiga el navegador
 * de otro usuario: un id ajeno no aparece en el resultado y tabmanager le aplica su regla de siempre.
 */
final class TabManagerPresence implements TabPresenceInterface
{
    /** @var \Closure(): ?Identity Usuario de la sesión; se resuelve en cada consulta (la sesión puede abrirse después). */
    private readonly \Closure $who;

    /**
     * @param TabRegistry $registry Registro de tabs del websocket.
     * @param Identity|\Closure(): ?Identity|null $who Usuario de la sesión, o función que lo entrega (sin usuario no
     *        se afirma nada).
     * @param int $connectedWithin Segundos sin renovar a partir de los cuales un tab deja de contar como conectado y
     *        el servicio entero como caído (`TabLiveness::connectedWithin()`, 2 × refresh: 120 s por defecto).
     * @param Clock $clock Fuente de la hora.
     */
    public function __construct(
        private readonly TabRegistry $registry,
        Identity|\Closure|null $who,
        private readonly int $connectedWithin = 120,
        private readonly Clock $clock = new SystemClock(),
    ) {
        $this->who = $who instanceof \Closure ? $who : static fn (): ?Identity => $who;
    }

    /**
     * Presencia de la sesión actual con los servicios registrados en `Websocket::use()`. El usuario se lee de la sesión
     * en cada consulta, así que puede crearse antes de `activateSession()`.
     *
     * @return self
     * @throws \LogicException si la app no llamó a `Websocket::use()` o los servicios no tienen registro de tabs.
     */
    public static function forSession(): self
    {
        $services = Websocket::services();
        $registry = $services->tabs ?? throw new \LogicException('The websocket services have no tab registry');
        return new self($registry, Session::identity(...), $services->liveness?->connectedWithin() ?? 120);
    }

    /**
     * Una sola consulta al registro. Un tab que renovó dentro de `connectedWithin` está conectado ahora mismo (su
     * siguiente renovación aún no toca): se informa la hora actual, no la de su última renovación, para que una
     * limpieza con un plazo menor que el intervalo de renovación no borre un tab conectado.
     *
     * Un tab sin renovación reciente no se informa: puede estar cerrado o esperando reconectarse tras una caída de
     * Centrifugo (al volver, basta que otro tab renueve para que `isReliable()` diga que sí). Tabmanager le aplica
     * entonces su regla de siempre, que no borra un tab que su latido dejó activo (R4).
     *
     * @param list<string> $tabIds Ids de tab de la sesión.
     * @return array<string, int> id => hora actual, solo de los tabs del usuario conectados ahora.
     */
    public function lastSeen(array $tabIds): array
    {
        $who = ($this->who)();
        if ($who === null || $tabIds === []) {
            return [];
        }
        $known = $this->registry->tabsOf($who);
        $now = $this->clock->now();
        $seen = [];
        foreach ($tabIds as $tab) {
            $tab = (string) $tab;
            if (isset($known[$tab]) && $now - $known[$tab] <= $this->connectedWithin) {
                $seen[$tab] = $now;
            }
        }
        return $seen;
    }

    /**
     * La regla de `TabLiveness::healthy()`: si ningún tab de nadie renovó en `connectedWithin`, Centrifugo puede estar
     * caído y todos parecerían desconectados; entonces no se afirma nada y tabmanager sigue con su latido.
     *
     * @return bool
     */
    public function isReliable(): bool
    {
        if (($this->who)() === null) {
            return false;
        }
        $last = $this->registry->lastActivity();
        return $last !== null && $this->clock->now() - $last <= $this->connectedWithin;
    }
}
