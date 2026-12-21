<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Security\CredentialVersion;
use Exhaust\Tenancy\Tenant;
use ExhaustWebsocket\Identity;

/**
 * Puente con la sesión de exhaust. El usuario sale de `sessionadmin` y el tenant de `Tenant`, que `ResolveTenant`
 * fija desde la sesión: nada de esto viene del navegador.
 */
final class Session
{
    /** Clave de sesión con el id del dispositivo. */
    public const DEVICE_KEY = '_exhaust_websocket_device';

    /**
     * Toma la credencial para un dispositivo, y deja versión y dispositivo en la sesión. Se llama justo después del
     * login de la app (`createUserSession()`); si había otro dispositivo, queda botado.
     *
     * @param string $device Id del dispositivo (el navegador lo guarda en `localStorage`).
     * @return bool true si se reemplazó a otro dispositivo.
     * @throws \LogicException si no hay usuario ni tenant en la sesión.
     */
    public static function begin(string $device): bool
    {
        $who = self::identity() ?? throw new \LogicException('No logged-in user with a tenant');
        $lease = Websocket::services()->access->login($who, $device);
        CredentialVersion::remember($lease->version);
        $_SESSION[self::DEVICE_KEY] = $device;
        return $lease->replaced;
    }

    /**
     * Sale: sube la versión y corta las conexiones, salvo que esta sesión ya haya sido reemplazada por otro dispositivo.
     * Se llama antes de terminar la sesión de la app.
     *
     * @return void
     */
    public static function end(): void
    {
        $who = self::identity();
        $version = self::version();
        if ($who !== null && $version !== null) {
            Websocket::services()->access->logout($who, $version);
        }
    }

    /**
     * @return Identity|null El usuario de la sesión en su tenant, o null si es invitado o no hay tenant.
     */
    public static function identity(): ?Identity
    {
        $session = $_SESSION['sessionadmin'] ?? [];
        if (empty($session['isUser']) || !isset($session['id_user']) || !Tenant::has()) {
            return null;
        }
        return Identity::tryFrom(Tenant::id(), $session['id_user']);
    }

    /**
     * @return string|null Id del dispositivo con el que se abrió la sesión.
     */
    public static function device(): ?string
    {
        $device = $_SESSION[self::DEVICE_KEY] ?? null;
        return is_string($device) ? $device : null;
    }

    /**
     * @return int|null Versión de credencial que recuerda la sesión.
     */
    public static function version(): ?int
    {
        $version = $_SESSION[CredentialVersion::SESSION_KEY] ?? null;
        return is_int($version) ? $version : null;
    }
}
