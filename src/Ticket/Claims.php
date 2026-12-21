<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Ticket;

use ExhaustWebsocket\Identity;

/** Lo que afirma un ticket verificado. La firma cubre todos los campos. */
final readonly class Claims
{
    /**
     * @param Identity $who Tenant y usuario.
     * @param string $tab Id del tab.
     * @param string $device Id del dispositivo.
     * @param int $version Versión de credencial con la que se emitió.
     * @param int $expiresAt Segundo Unix de vencimiento.
     * @param string $id Id único del ticket (para exigir un solo uso).
     */
    public function __construct(
        public Identity $who,
        public string $tab,
        public string $device,
        public int $version,
        public int $expiresAt,
        public string $id,
    ) {
    }
}
