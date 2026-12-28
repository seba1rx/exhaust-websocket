<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Routing\Route;

/** Rutas del package, para el `config/routes.php` de la app. */
final class Routes
{
    /**
     * Límites por defecto: `[peticiones, segundos]` por usuario. Un tab pide un ticket por intento de conexión, así que
     * varios tabs abiertos o una reconexión masiva caben con margen.
     */
    public const DEFAULT_LIMITS = ['ticket' => [60, 60], 'rpc' => [120, 60]];

    /**
     * Agrega `/centrifugo/connect|refresh|rpc` (sin sesión, con el secreto compartido) y `/websocket/ticket` (con sesión).
     * El ticket y el RPC llevan límite de frecuencia por usuario (`ws.throttle`). Connect no: sin identidad verificada no
     * hay a quién contar, y cada intento exige un ticket firmado de un solo uso, que sí está limitado. Refresh tampoco:
     * lo dispara Centrifugo al ritmo que fija el servidor (el navegador no puede llamarlo) y, si se le responde un
     * error, Centrifugo desconecta la conexión: limitarlo solo provocaría reconexiones.
     *
     * @param Route $routes Rutas de la app.
     * @param list<string> $ticketMiddleware Middlewares del ticket; se recomienda al menos `csrf` y
     *        `credentials:ExhaustWebsocket\Exhaust\CredentialVersionResolver`. El límite se añade al final: lo que no
     *        pasa la autenticación no gasta el cupo del usuario.
     * @param array<string, array{0: int, 1: int}|null> $limits Cambia los de `DEFAULT_LIMITS` (`ticket`, `rpc`);
     *        `null` desactiva el de esa ruta (p. ej. si lo limita un proxy inverso).
     * @return Route Las mismas rutas.
     * @throws \InvalidArgumentException si `$limits` nombra una ruta desconocida.
     */
    public static function register(Route $routes, array $ticketMiddleware = ['csrf'], array $limits = []): Route
    {
        if ($unknown = array_diff(array_keys($limits), array_keys(self::DEFAULT_LIMITS))) {
            throw new \InvalidArgumentException('Unknown limit: ' . implode(', ', $unknown));
        }
        foreach ($limits as $name => $limit) {
            if ($limit !== null && (!is_array($limit) || count($limit) !== 2 || !is_int($limit[0] ?? null) || !is_int($limit[1] ?? null) || $limit[0] < 1 || $limit[1] < 1)) {
                throw new \InvalidArgumentException("The '{$name}' limit must be [attempts, seconds] with positive integers, or null");
            }
        }
        $limits = $limits + self::DEFAULT_LIMITS;
        $throttle = static fn (string $name, string $scope): array => $limits[$name] === null
            ? []
            : ["ws.throttle:{$limits[$name][0]},{$limits[$name][1]},{$scope}"];

        $routes->group(['prefix' => 'centrifugo', 'type' => 'api', 'middleware' => ['ws.proxy'], 'no_store' => true], static function (Route $r) use ($throttle): void {
            $r->post('/connect', [ProxyController::class, 'connect'])->name('websocket.connect');
            $r->post('/refresh', [ProxyController::class, 'refresh'])->name('websocket.refresh');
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
