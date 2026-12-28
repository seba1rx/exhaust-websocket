<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Http\Pipeline;
use Exhaust\Scheduling\Schedule;

/**
 * Punto de acceso estático a los servicios, como `Tenant` o `Queue` en exhaust: los controladores y middlewares de
 * exhaust se construyen sin argumentos. Es estado estático: `reset()` en `tearDown()` de las pruebas.
 */
final class Websocket
{
    private static ?Services $services = null;

    /**
     * Registra los servicios y los alias de middleware `ws.proxy` y `ws.throttle`. Se llama desde el bootstrap de la app.
     *
     * @param Services $services Servicios armados.
     * @return void
     */
    public static function use(Services $services): void
    {
        self::$services = $services;
        Pipeline::alias('ws.proxy', ProxySecret::class);
        Pipeline::alias('ws.throttle', Throttle::class);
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
     * Registra `websocket:maintain` cada minuto en el planificador de la app (`Kernel::schedule`). El comando también
     * debe añadirse al `Kernel` (`add(new MaintainCommand())`).
     *
     * @param Schedule $schedule Planificador de exhaust.
     * @return void
     */
    public static function schedule(Schedule $schedule): void
    {
        $schedule->command('websocket:maintain')->everyMinute()->withoutOverlapping();
    }

    /**
     * @return void Olvida los servicios.
     */
    public static function reset(): void
    {
        self::$services = null;
    }
}
