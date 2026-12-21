<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Exceptions\UnauthorizedHttpException;
use Exhaust\Exceptions\UnprocessableEntityHttpException;
use Exhaust\Response\Response;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;

/** Entrega al navegador el ticket con el que se conecta. Corre con sesión; el navegador pide uno por intento. */
final class TicketController
{
    /**
     * Emite un ticket para un tab del usuario de la sesión.
     *
     * @return Response `{"ticket": "..."}`
     * @throws UnauthorizedHttpException 401 si no hay sesión o su credencial fue reemplazada por otro dispositivo.
     * @throws UnprocessableEntityHttpException 422 si el id de tab no es válido.
     */
    public function issue(): Response
    {
        $who = Session::identity();
        $device = Session::device();
        $version = Session::version();
        if ($who === null || $device === null || $version === null) {
            throw new UnauthorizedHttpException(null, 'Not logged in');
        }
        $services = Websocket::services();
        if (!$services->access->isCurrent($who, $version)) {
            throw new UnauthorizedHttpException(null, 'The credentials are in use on another device');
        }
        $tab = app()->request->json()['tab'] ?? null;
        if (!HmacTicketIssuer::validId($tab)) {
            throw new UnprocessableEntityHttpException(['tab' => ['Must be 8-64 letters, digits or "-"']]);
        }
        return Response::json(['ticket' => $services->tickets->issue($who, $tab, $device, $version)])->header('Cache-Control', 'no-store');
    }
}
