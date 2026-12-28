<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Health\Health;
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
     * Añade el check `websocket` al `/ready` de exhaust. Por defecto es **informativo**: si Centrifugo no responde, o la
     * cola de publicación no se vacía (¿está agendado `websocket:maintain`?), el check aparece como `skipped` con el
     * motivo, pero `/ready` sigue siendo 200. Es a propósito: la app debe seguir funcionando sin websocket (R4) y un
     * `/ready` que fallara sacaría al nodo del balanceador justo cuando el HTTP sí funciona.
     *
     * @param bool $strict true para que esos casos fallen `/ready` (solo si el nodo no sirve de nada sin websocket).
     * @param int $maxOverdueSeconds Cuánto puede esperar el mensaje vencido más antiguo antes de avisar.
     * @param float $timeout Segundos máximos que `/ready` espera a Centrifugo: menos que el timeout del sondeo (un
     *        Centrifugo congelado acepta la conexión y no responde).
     * @return void
     */
    public static function health(bool $strict = false, int $maxOverdueSeconds = 300, float $timeout = 0.5): void
    {
        Health::check('websocket', static function () use ($strict, $maxOverdueSeconds, $timeout): bool|string|\Exhaust\Health\SkippedCheck {
            $m = self::services()->metrics?->collect($timeout);
            if ($m === null) {
                return Health::skipped('metrics not configured');
            }
            $problem = match (true) {
                ($m['exhaust_websocket_up']['value'] ?? 0) !== 1 => 'websocket server unreachable',
                $m['exhaust_websocket_outbox_overdue_seconds']['value'] > $maxOverdueSeconds => 'publication queue is not draining',
                default => null,
            };
            return match (true) {
                $problem === null => true,
                $strict => $problem,
                default => Health::skipped($problem),
            };
        });
    }

    /**
     * @return void Olvida los servicios.
     */
    public static function reset(): void
    {
        self::$services = null;
    }
}
