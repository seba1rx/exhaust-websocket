<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Http\Pipeline;

/**
 * Punto de acceso estático a los servicios, como `Tenant` o `Queue` en exhaust: los controladores y middlewares de
 * exhaust se construyen sin argumentos. Es estado estático: `reset()` en `tearDown()` de las pruebas.
 */
final class Websocket
{
    private static ?Services $services = null;

    /**
     * Registra los servicios y el alias de middleware `ws.proxy`. Se llama desde el bootstrap de la app.
     *
     * @param Services $services Servicios armados.
     * @return void
     */
    public static function use(Services $services): void
    {
        self::$services = $services;
        Pipeline::alias('ws.proxy', ProxySecret::class);
    }

    /**
     * @return Services
     * @throws \LogicException si la app no llamó a `use()`.
     */
    public static function services(): Services
    {
        return self::$services ?? throw new \LogicException('ExhaustWebsocket is not configured: call Websocket::use() in bootstrap.php');
    }

    /**
     * @return void Olvida los servicios.
     */
    public static function reset(): void
    {
        self::$services = null;
    }
}
