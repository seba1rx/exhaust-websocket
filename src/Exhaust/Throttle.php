<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Cache\Cache;
use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Exceptions\TooManyRequestsHttpException;
use Exhaust\Http\ClientIp;
use Exhaust\Request\Request;
use Exhaust\Response\Response;
use ExhaustWebsocket\Identity;

/**
 * Límite de frecuencia por usuario (ventana fija), alias `ws.throttle:<máximo>,<segundos>,<ámbito>`.
 *
 * El `throttle` de exhaust cuenta por IP, y aquí no sirve: las rutas del proxy las llama Centrifugo desde loopback
 * (todos los usuarios compartirían un balde) y una oficina entera sale por una sola IP. Por eso el balde es la
 * identidad: la de la sesión (`session`) o la que Centrifugo ya verificó en el cuerpo (`proxy`, solo tras `ws.proxy`).
 * Sin identidad cae a la IP (sesión) o a un balde común (proxy). Los contadores van al `Cache::store()` de la app: debe
 * ser compartido entre procesos (el `FileCache` por defecto lo es).
 */
final class Throttle implements RouteMiddlewareBlueprint
{
    /** Código de la respuesta del proxy cuando se supera el límite. */
    public const RATE_LIMITED = 429;

    private readonly int $max;
    private readonly int $window;

    /**
     * @param int|string $max Peticiones permitidas por ventana (llega como texto desde el alias).
     * @param int|string $window Segundos de la ventana.
     * @param string $scope `session` o `proxy`.
     * @throws \InvalidArgumentException si un valor no es válido.
     */
    public function __construct(int|string $max = 60, int|string $window = 60, private readonly string $scope = 'session')
    {
        if (!ctype_digit((string) $max) || !ctype_digit((string) $window) || (int) $max < 1 || (int) $window < 1) {
            throw new \InvalidArgumentException('ws.throttle needs a positive maximum and window');
        }
        if (!in_array($scope, ['session', 'proxy'], true)) {
            throw new \InvalidArgumentException("ws.throttle scope must be 'session' or 'proxy'");
        }
        $this->max = (int) $max;
        $this->window = (int) $window;
    }

    /**
     * {@inheritDoc}
     *
     * @throws TooManyRequestsHttpException 429 con `Retry-After` en una ruta de sesión. Una ruta del proxy contesta con
     *         un error temporal de Centrifugo (HTTP 200), para que el cliente reciba el motivo y no un fallo interno.
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        $store = Cache::store();
        $key = 'wsthrottle:' . ($request->route['name'] ?? $request->uri->path) . ':' . $this->bucket($request);
        $hits = $store->increment($key, 1, $this->window);
        if ($hits <= $this->max) {
            return $next($request);
        }
        $retry = $store->ttl($key) ?? $this->window;
        if ($this->scope === 'proxy') {
            return Response::json(['error' => ['code' => self::RATE_LIMITED, 'message' => 'rate_limited', 'temporary' => true]])
                ->header('Cache-Control', 'no-store');
        }
        throw new TooManyRequestsHttpException($retry, 'Too Many Requests', ['X-RateLimit-Limit' => (string) $this->max, 'X-RateLimit-Remaining' => '0']);
    }

    /**
     * @param Request $request Petición actual.
     * @return string Identidad, o IP / balde común si no hay.
     */
    private function bucket(Request $request): string
    {
        if ($this->scope === 'proxy') {
            // el cuerpo es de confianza solo porque `ws.proxy` ya comprobó el secreto de Centrifugo
            $user = $request->json()['user'] ?? null;
            return (is_string($user) ? Identity::fromKey($user)?->key() : null) ?? 'anonymous';
        }
        return Session::identity()?->key() ?? ClientIp::bucket(ClientIp::of($request));
    }
}
