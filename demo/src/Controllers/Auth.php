<?php

declare(strict_types=1);

namespace Demo\Controllers;

use Demo\Support\Wiring;
use Exhaust\Cache\Cache;
use Exhaust\Exceptions\TooManyRequestsHttpException;
use Exhaust\Exceptions\UnauthorizedHttpException;
use Exhaust\Exceptions\UnprocessableEntityHttpException;
use Exhaust\Http\ClientIp;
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
    /** Intentos fallidos por cuenta y por IP, y por IP en total, dentro de la ventana. */
    private const FAILS_PER_ACCOUNT = 5;
    private const FAILS_PER_IP = 30;
    private const FAIL_WINDOW = 60;

    /**
     * @return Response `{user, replaced, csrf}`
     * @throws UnprocessableEntityHttpException 422 si el tenant, el usuario o el dispositivo no son ids válidos.
     * @throws UnauthorizedHttpException 401 si la contraseña no coincide.
     * @throws TooManyRequestsHttpException 429 tras demasiados intentos fallidos (se cuentan solo los fallos).
     */
    public function login(): Response
    {
        $body = app()->request->json();
        $who = Identity::tryFrom($body['tenant'] ?? null, $body['name'] ?? null);
        $device = $body['device'] ?? null;
        if ($who === null || !HmacTicketIssuer::validId($device)) {
            throw new UnprocessableEntityHttpException(['id' => ['Invalid tenant, name or device']]);
        }
        // el balde lleva la IP: quien adivina contraseñas de otro no puede bloquearle la cuenta desde otra IP
        $ip = ClientIp::bucket(ClientIp::of(app()->request));
        $account = 'login-fail:' . $who->key() . ':' . $ip;
        $any = 'login-fail-ip:' . $ip;
        $store = Cache::store();
        foreach ([[$account, self::FAILS_PER_ACCOUNT], [$any, self::FAILS_PER_IP]] as [$key, $max]) {
            if ((int) $store->get($key, 0) >= $max) {
                throw new TooManyRequestsHttpException($store->ttl($key) ?? self::FAIL_WINDOW, 'Too Many Requests');
            }
        }
        $expected = Wiring::USERS[$who->tenant][$who->user] ?? null;
        if ($expected === null || !is_string($body['password'] ?? null) || !hash_equals($expected, $body['password'])) {
            $store->increment($account, 1, self::FAIL_WINDOW);
            $store->increment($any, 1, self::FAIL_WINDOW);
            throw new UnauthorizedHttpException(null, 'Invalid credentials');
        }
        $store->delete($account);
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
