<?php

declare(strict_types=1);

namespace Demo\Controllers;

use Demo\Support\Wiring;
use Exhaust\Exceptions\UnauthorizedHttpException;
use Exhaust\Exceptions\UnprocessableEntityHttpException;
use Exhaust\Response\Response;
use Exhaust\Security\Csrf;
use Exhaust\Security\CredentialVersion;
use Exhaust\Tenancy\Tenant;
use ExhaustWebsocket\Exhaust\Session;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;

/** Login, logout y /me de la demo. */
final class Auth
{
    /**
     * @return Response `{user, replaced, csrf}`
     * @throws UnprocessableEntityHttpException 422 si el tenant, el usuario o el dispositivo no son ids válidos.
     * @throws UnauthorizedHttpException 401 si la contraseña no coincide.
     */
    public function login(): Response
    {
        $body = app()->request->json();
        $who = Identity::tryFrom($body['tenant'] ?? null, $body['name'] ?? null);
        $device = $body['device'] ?? null;
        if ($who === null || !HmacTicketIssuer::validId($device)) {
            throw new UnprocessableEntityHttpException(['id' => ['Invalid tenant, name or device']]);
        }
        $expected = Wiring::USERS[$who->tenant][$who->user] ?? null;
        if ($expected === null || !is_string($body['password'] ?? null) || !hash_equals($expected, $body['password'])) {
            throw new UnauthorizedHttpException(null, 'Invalid credentials');
        }
        // un login sobre una sesión abierta no hereda tenant, dispositivo ni versión del usuario anterior
        unset($_SESSION['demo_tenant'], $_SESSION[Session::DEVICE_KEY], $_SESSION[CredentialVersion::SESSION_KEY]);
        app()->sessionManager->createUserSession($who->user);
        $_SESSION['demo_tenant'] = $who->tenant;
        Tenant::set($who->tenant);
        try {
            $replaced = Session::begin($device);
        } catch (\Throwable $e) {
            // sin reserva de credencial no hay sesión a medias
            app()->sessionManager->terminate();
            throw $e;
        }
        return Response::json(['user' => $who->key(), 'replaced' => $replaced, 'csrf' => Csrf::token()]);
    }

    /**
     * @return Response Vacía: sube la versión, corta las conexiones y cierra la sesión.
     */
    public function logout(): Response
    {
        Session::end();
        app()->sessionManager->terminate();
        return Response::json(new \stdClass());
    }

    /**
     * @return Response `{user, csrf}`
     */
    public function me(): Response
    {
        return Response::json(['user' => Session::identity()?->key(), 'csrf' => Csrf::token()]);
    }
}
