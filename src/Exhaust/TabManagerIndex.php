<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use ExhaustWebsocket\Tabs\TabIndex;
use Seba1rx\TabManager\TabManager;

/**
 * Presta `seba1rx/tabmanager` a `TabReaper`. `tabmanager` guarda los datos de cada tab en la sesión del usuario, así
 * que la limpieza corre dentro de una petición de esa sesión (p. ej. en el latido o al abrir un tab).
 *
 *   Websocket::services()->reaper->reap(Session::identity(), new TabManagerIndex($tabManager));
 *
 * Requiere `seba1rx/tabmanager` (sugerido, no obligatorio). Con tabmanager ≥ 1.3 se prefiere `Websocket::attachTabManager()`
 * (presencia y aviso de pérdida); esto queda por compatibilidad.
 */
final class TabManagerIndex implements TabIndex
{
    /**
     * @param TabManager $manager Gestor de tabs de la sesión actual.
     */
    public function __construct(private readonly TabManager $manager)
    {
    }

    /** {@inheritDoc} */
    public function tabIds(): array
    {
        return array_values(array_map('strval', array_keys($this->manager->debug())));
    }

    /** {@inheritDoc} */
    public function markInactive(string $tab): void
    {
        $this->manager->markInactiveTab($tab);
    }
}
