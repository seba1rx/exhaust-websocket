<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tabs;

use ExhaustWebsocket\Identity;

/**
 * Señala al gestor de tabs de la app cuáles tabs el websocket da por vencidos. Resuelve lo que un gestor basado en
 * latidos no puede: un tab suspendido deja de latir, y uno cerrado mientras dormía nunca avisa.
 *
 * Nunca borra: solo marca como inactivo. Borrar queda para las reglas del gestor (`tabmanager` borra los inactivos
 * pasado su plazo), de modo que un error de este componente no destruye los datos de un tab vivo; si el tab sigue
 * vivo, su siguiente latido lo reactiva.
 *
 * Con el servicio websocket sano manda el registro; si no, no hace nada y el gestor sigue con sus propias reglas
 * (`tabmanager` queda como respaldo). Los tabs que el websocket nunca vio también quedan para el gestor.
 *
 * Con `seba1rx/tabmanager` ≥ 1.3 se prefiere la presencia (`Websocket::attachTabManager()` o
 * `setPresence(TabManagerPresence::forSession())`): decide tabmanager en su propia limpieza y avisa al tab borrado.
 * Este componente se mantiene por compatibilidad y para gestores de tabs sin presencia.
 */
final class TabReaper
{
    /**
     * @param TabLiveness $liveness Estado de los tabs.
     * @param TabRegistry $registry Registro, para olvidar los tabs ya señalados.
     */
    public function __construct(private readonly TabLiveness $liveness, private readonly TabRegistry $registry)
    {
    }

    /**
     * @param Identity $who Usuario de la sesión actual.
     * @param TabIndex $index Gestor de tabs de esa sesión.
     * @return list<string> Ids de los tabs marcados como inactivos.
     */
    public function reap(Identity $who, TabIndex $index): array
    {
        if (!$this->liveness->healthy()) {
            return [];
        }
        $marked = [];
        foreach ($index->tabIds() as $tab) {
            // desconectado dentro del plazo de gracia, conectado o nunca visto: no se toca
            if ($this->liveness->state($who, $tab) === TabState::Expired) {
                $index->markInactive($tab);
                $this->registry->forget($who, $tab);
                $marked[] = $tab;
            }
        }
        return $marked;
    }
}
