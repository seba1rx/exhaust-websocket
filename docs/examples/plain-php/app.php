<?php

declare(strict_types=1);

/**
 * Las tres operaciones que la app hace con su propia sesión. Cómo sabe quién es el usuario es cosa de la app:
 * aquí `$tenant` y `$user` son lo que ya autenticó (nunca algo que mande el navegador sin verificar).
 */

use ExhaustWebsocket\Channels;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;

/**
 * Justo después de que el login de la app tuvo éxito.
 *
 * @param array<string, object|string> $ws Servicios.
 * @param string $tenant Empresa del usuario autenticado.
 * @param string $user Usuario autenticado.
 * @param string $device Id del dispositivo (lo genera el navegador: `ExhaustWebsocket.deviceId()`).
 * @return int Versión de credencial: guárdela en su sesión.
 */
function websocketLogin(array $ws, string $tenant, string $user, string $device): int
{
    return $ws['access']->login(new Identity($tenant, $user), $device)->version;   // corta al dispositivo anterior
}

/**
 * POST /websocket/ticket (protéjala con el CSRF y la sesión de su app).
 *
 * @param array<string, object|string> $ws Servicios.
 * @param string $tenant Empresa de la sesión.
 * @param string $user Usuario de la sesión.
 * @param string $device Dispositivo de la sesión.
 * @param int $version Versión que guardó el login.
 * @param mixed $tab Id de tab que envió el navegador.
 * @return array{0: int, 1: array<string, string>} Estado HTTP y cuerpo.
 */
function websocketTicket(array $ws, string $tenant, string $user, string $device, int $version, mixed $tab): array
{
    $who = new Identity($tenant, $user);
    if (!$ws['access']->isCurrent($who, $version)) {
        return [401, ['error' => 'replaced']];                // otro dispositivo tomó la credencial
    }
    if (!HmacTicketIssuer::validId($tab)) {
        return [422, ['error' => 'invalid_tab']];
    }
    return [200, ['ticket' => $ws['tickets']->issue($who, $tab, $device, $version)]];
}

/**
 * Avisar a todos los usuarios de una empresa. Llámela después de confirmar la transacción de la base.
 *
 * @param array<string, object|string> $ws Servicios.
 * @param string $tenant Empresa destino.
 * @param string $text Texto del aviso.
 * @return void
 */
function websocketNotifyTenant(array $ws, string $tenant, string $text): void
{
    $ws['publisher']->publish(Channels::tenant($tenant), ['type' => 'notice', 'text' => $text]);   // solo encola
    $ws['publisher']->flush();                                                                      // envía; si falla, queda en cola
}
