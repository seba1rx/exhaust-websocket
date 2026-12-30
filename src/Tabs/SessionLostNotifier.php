<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tabs;

use ExhaustWebsocket\Channels;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;

/**
 * Avisa a cada tab que perdió sus datos de sesión, por su propio canal (`tab:`), en el momento en que el gestor de tabs
 * de la app los borra. El navegador lo traduce a la pérdida de sesión del gestor (`bridgeTabManager` en
 * `exhaust-websocket-tabmanager.js`) sin esperar a que el tab vuelva a estar visible.
 *
 * Es el oyente de `TabManager::onTabsRemoved()` de `seba1rx/tabmanager` (≥ 1.3), pero no depende de él: recibe la lista
 * de ids borrados. Solo encola (`Publisher::publish`); el envío lo hace `Publisher::flush()` (con exhaust,
 * `Websocket::flushAfterResponse()`) o `websocket:maintain`.
 */
final class SessionLostNotifier
{
    /** Lo que recibe el tab: nada más, para que el navegador pueda exigir esta forma exacta. */
    public const MESSAGE = ['type' => 'tabmanager', 'event' => 'session_lost'];

    /** @var \Closure(): ?Identity Dueño de los tabs: el usuario de la sesión en la que corrió la limpieza. */
    private readonly \Closure $who;

    /**
     * @param Publisher $publisher Publicación con cola.
     * @param Identity|\Closure(): ?Identity|null $who Usuario de la sesión, o función que lo entrega; sin usuario no se
     *        avisa nada (no hay canal al que publicar).
     */
    public function __construct(private readonly Publisher $publisher, Identity|\Closure|null $who)
    {
        $this->who = $who instanceof \Closure ? $who : static fn (): ?Identity => $who;
    }

    /**
     * @param list<string> $tabIds Tabs borrados por el gestor en esta sesión.
     * @return void Encola un aviso por tab. Ignora los ids que no pueden ser de un canal (el gestor los recibió del
     *         navegador): un id malo no impide avisar a los demás.
     */
    public function __invoke(array $tabIds): void
    {
        $who = ($this->who)();
        if ($who === null) {
            return;
        }
        foreach (array_unique($tabIds) as $tab) {
            if (HmacTicketIssuer::validId($tab)) {
                $this->publisher->publish(Channels::tab($who, $tab), self::MESSAGE);
            }
        }
    }
}
