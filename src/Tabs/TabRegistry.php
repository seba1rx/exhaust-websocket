<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tabs;

use ExhaustWebsocket\Identity;

/** Cuándo se vio por última vez cada tab: lo único que el servidor sabe de un tab que no está conectado. */
interface TabRegistry
{
    /**
     * Anota que el tab está vivo. Lo llaman `connect` y `refresh` del proxy.
     *
     * @param Identity $who Usuario.
     * @param string $tab Id del tab.
     * @param string $device Id del dispositivo.
     * @param int $now Hora actual.
     * @return void
     */
    public function touch(Identity $who, string $tab, string $device, int $now): void;

    /**
     * @param Identity $who Usuario.
     * @param string $tab Id del tab.
     * @return int|null Última vez que se vio, o null si nunca se registró (o ya se limpió).
     */
    public function lastSeen(Identity $who, string $tab): ?int;

    /**
     * @param Identity $who Usuario.
     * @return array<string, int> id de tab => última vez que se vio.
     */
    public function tabsOf(Identity $who): array;

    /**
     * @return int|null La última vez que se vio cualquier tab de cualquier usuario: señal de que el servicio
     *         websocket está funcionando. null si no hay ninguno.
     */
    public function lastActivity(): ?int;

    /**
     * @param Identity $who Usuario.
     * @param string $tab Id del tab.
     * @return void Olvida el tab.
     */
    public function forget(Identity $who, string $tab): void;

    /**
     * @param int $before Segundo Unix.
     * @return int Tabs borrados: los vistos por última vez antes de esa hora.
     */
    public function purge(int $before): int;

    /**
     * @param int $since Segundo Unix; 0 cuenta todos los tabs registrados.
     * @return int Tabs vistos por última vez en `$since` o después.
     */
    public function count(int $since): int;
}
