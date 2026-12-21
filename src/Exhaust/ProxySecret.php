<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Exceptions\ForbiddenHttpException;
use Exhaust\Request\Request;

/**
 * Las rutas `/centrifugo/*` solo las llama Centrifugo, con el secreto compartido en `X-Proxy-Secret`.
 * Sin él cualquiera se haría pasar por cualquier usuario, así que se compara en tiempo constante y se rechaza con 403.
 */
final class ProxySecret implements RouteMiddlewareBlueprint
{
    /** Cabecera con el secreto. */
    public const HEADER = 'X-Proxy-Secret';

    /**
     * {@inheritDoc}
     *
     * @throws ForbiddenHttpException 403 si falta el secreto o no coincide.
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        $given = $request->header(self::HEADER);
        $secret = Websocket::services()->proxySecret;
        if ($given === null || $secret === '' || !hash_equals($secret, $given)) {
            throw new ForbiddenHttpException('Forbidden');
        }
        return $next($request);
    }
}
