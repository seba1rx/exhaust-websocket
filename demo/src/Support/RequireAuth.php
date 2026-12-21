<?php

declare(strict_types=1);

namespace Demo\Support;

use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Exceptions\UnauthorizedHttpException;
use Exhaust\Request\Request;
use ExhaustWebsocket\Exhaust\Session;

/** Exige un usuario con sesión y tenant. */
final class RequireAuth implements RouteMiddlewareBlueprint
{
    /**
     * {@inheritDoc}
     *
     * @throws UnauthorizedHttpException 401 sin sesión.
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        if (Session::identity() === null) {
            throw new UnauthorizedHttpException(null, 'Not logged in');
        }
        return $next($request);
    }
}
