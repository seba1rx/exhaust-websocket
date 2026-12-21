<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Routing\Route;

/** Rutas del package, para el `config/routes.php` de la app. */
final class Routes
{
    /**
     * Agrega `/centrifugo/connect|refresh|rpc` (sin sesión, con el secreto compartido) y `/websocket/ticket` (con sesión).
     *
     * @param Route $routes Rutas de la app.
     * @param list<string> $ticketMiddleware Middlewares del ticket; se recomienda al menos `csrf` y
     *        `credentials:ExhaustWebsocket\Exhaust\CredentialVersionResolver`.
     * @return Route Las mismas rutas.
     */
    public static function register(Route $routes, array $ticketMiddleware = ['csrf']): Route
    {
        $routes->group(['prefix' => 'centrifugo', 'type' => 'api', 'middleware' => ['ws.proxy'], 'no_store' => true], static function (Route $r): void {
            $r->post('/connect', [ProxyController::class, 'connect'])->name('websocket.connect');
            $r->post('/refresh', [ProxyController::class, 'refresh'])->name('websocket.refresh');
            $r->post('/rpc', [ProxyController::class, 'rpc'])->name('websocket.rpc');
        });
        $routes->post('/websocket/ticket', [TicketController::class, 'issue'])
            ->api()
            ->name('websocket.ticket')
            ->middleware($ticketMiddleware)
            ->noStore();
        return $routes;
    }
}
