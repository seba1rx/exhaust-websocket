<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Lease;

/** Resultado de tomar la credencial para un dispositivo. */
final readonly class Lease
{
    /**
     * @param int $version Versión vigente tras el login.
     * @param bool $replaced true si había otro dispositivo y quedó botado.
     */
    public function __construct(public int $version, public bool $replaced)
    {
    }
}
