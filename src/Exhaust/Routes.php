<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Routing\Route;

/** Rutas del package, para el `config/routes.php` de la app. */
final class Routes
{
    /**
     * Límites por defecto: `[peticiones, segundos]` por usuario. Un tab pide un ticket por intento de conexión y renueva
     * cada `refresh_seconds`, así que varios tabs abiertos o una reconexión masiva caben con margen.
     */
    public const DEFAULT_LIMITS = ['ticket' => [60, 60], 'refresh' => [120, 60], 'rpc' => [120, 60]];

    /**
     * Agrega `/centrifugo/connect|refresh|rpc` (sin sesión, con el secreto compartido) y `/websocket/ticket` (con sesión).
     * El ticket, el refresh y el RPC llevan límite de frecuencia por usuario (`ws.throttle`); connect no: sin identidad
     * verificada no hay a quién contar, y cada intento exige un ticket firmado de un solo uso, que sí está limitado.
     *
     * @param Route $routes Rutas de la app.
     * @param list<string> $ticketMiddleware Middlewares del ticket; se recomienda al menos `csrf` y
     *        `credentials:ExhaustWebsocket\Exhaust\CredentialVersionResolver`. El límite se añade al final: lo que no
     *        pasa la autenticación no gasta el cupo del usuario.
     * @param array<string, array{0: int, 1: int}|null> $limits Cambia los de `DEFAULT_LIMITS` (`ticket`, `refresh`,
     *        `rpc`); `null` desactiva el de esa ruta (p. ej. si lo limita un proxy inverso).
     * @return Route Las mismas rutas.
     * @throws \InvalidArgumentException si `$limits` nombra una ruta desconocida.
     */
    public static function register(Route $routes, array $ticketMiddleware = ['csrf'], array $limits = []): Route
    {
        if ($unknown = array_diff(array_keys($limits), array_keys(self::DEFAULT_LIMITS))) {
            throw new \InvalidArgumentException('Unknown limit: ' . implode(', ', $unknown));
        }
        $limits = $limits + self::DEFAULT_LIMITS;
        $throttle = static fn (string $name, string $scope): array => $limits[$name] === null
            ? []
            : ["ws.throttle:{$limits[$name][0]},{$limits[$name][1]},{$scope}"];

        $routes->group(['prefix' => 'centrifugo', 'type' => 'api', 'middleware' => ['ws.proxy'], 'no_store' => true], static function (Route $r) use ($throttle): void {
            $r->post('/connect', [ProxyController::class, 'connect'])->name('websocket.connect');
            $r->post('/refresh', [ProxyController::class, 'refresh'])->name('websocket.refresh')->middleware($throttle('refresh', 'proxy'));
            $r->post('/rpc', [ProxyController::class, 'rpc'])->name('websocket.rpc')->middleware($throttle('rpc', 'proxy'));
        });
        $routes->post('/websocket/ticket', [TicketController::class, 'issue'])
            ->api()
            ->name('websocket.ticket')
            ->middleware([...$ticketMiddleware, ...$throttle('ticket', 'session')])
            ->noStore();
        return $routes;
    }
}
