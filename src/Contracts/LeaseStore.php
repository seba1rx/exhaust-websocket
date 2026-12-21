<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Contracts;

use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Lease\Lease;

/**
 * Reserva de credencial: una credencial en un solo dispositivo. El que entra bota al que estaba.
 * La versión sube cuando cambia el dispositivo o se sale; cada ticket y conexión lleva la que vio al entrar.
 */
interface LeaseStore
{
    /**
     * Toma la credencial para un dispositivo. Atómico: dos logins simultáneos no pueden quedar ambos como vigentes.
     *
     * @param Identity $who Usuario.
     * @param string $device Id del dispositivo que entra.
     * @return Lease Versión vigente y si se reemplazó a otro dispositivo.
     */
    public function claim(Identity $who, string $device): Lease;

    /**
     * Libera la credencial y sube la versión: ninguna conexión ni ticket anterior vale.
     *
     * @param Identity $who Usuario.
     * @return int Versión nueva.
     */
    public function release(Identity $who): int;

    /**
     * Libera solo si la versión vigente sigue siendo `$version`. Atómico: entre comprobar y liberar, otro login no puede
     * colarse y quedar botado por una sesión que ya no era la vigente.
     *
     * @param Identity $who Usuario.
     * @param int $version Versión que recuerda la sesión que sale.
     * @return bool false si otro dispositivo ya tomó la credencial: no se libera nada.
     */
    public function releaseIf(Identity $who, int $version): bool;

    /**
     * @param Identity $who Usuario.
     * @return int Versión vigente (0 si nunca entró).
     */
    public function version(Identity $who): int;
}
