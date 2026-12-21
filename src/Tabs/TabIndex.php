<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tabs;

/** Lo que `TabReaper` necesita del gestor de tabs de la app (p. ej. `tabmanager`). */
interface TabIndex
{
    /**
     * @return list<string> Ids de los tabs que el gestor tiene indexados para la sesión actual.
     */
    public function tabIds(): array;

    /**
     * @param string $tab Id del tab.
     * @return void Lo marca como inactivo, sin borrar sus datos: la limpieza queda en manos de las reglas del gestor.
     */
    public function markInactive(string $tab): void;
}
