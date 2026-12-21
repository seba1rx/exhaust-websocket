<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Contracts;

use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Ticket\Claims;

/** Emite y verifica el ticket firmado con el que el navegador se presenta a Centrifugo. */
interface TicketIssuer
{
    /**
     * @param Identity $who Usuario autenticado por la sesión HTTP.
     * @param string $tab Id del tab que se conecta.
     * @param string $device Id del dispositivo de la sesión.
     * @param int $version Versión de credencial vigente en la sesión.
     * @return string Ticket de vida corta.
     */
    public function issue(Identity $who, string $tab, string $device, int $version): string;

    /**
     * @param string $ticket Lo que presenta el navegador.
     * @return Claims|null null si la firma o el plazo no valen. No mira la versión: eso lo decide el proxy.
     */
    public function verify(string $ticket): ?Claims;
}
