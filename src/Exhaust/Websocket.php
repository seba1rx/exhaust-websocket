<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\App;
use Exhaust\Health\Health;
use Exhaust\Http\Pipeline;
use Exhaust\Logging\Log;
use Exhaust\Scheduling\Schedule;
use ExhaustWebsocket\Tabs\SessionLostNotifier;
use Seba1rx\TabManager\TabManager;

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
     * Publica lo encolado después de enviar la respuesta (exhaust ≥ 1.10, `app()->onTerminate()`): el usuario no espera
     * a Centrifugo, ni uno lento o caído (R4). Es la forma recomendada: un `Publisher::flush()` dentro del controlador
     * demora la respuesta lo que tarde Centrifugo. Se llama una vez, en el bootstrap, tras `use()`.
     *
     * Antes de publicar revierte una transacción que la petición haya dejado abierta en la conexión de los almacenes
     * (exhaust solo revierte las suyas): en esa misma conexión, `flush()` vería y publicaría un aviso no confirmado.
     * Bajo php-fpm o LiteSpeed el cliente ya tiene su respuesta; bajo `php -S` y mod_php espera igual (lo dice exhaust).
     * Solo actúa si la petición encoló algo (`Publisher::hasQueued()`): un `/health` o un `connect` del proxy no abren
     * la base de datos ni esperan a Centrifugo. Lo pendiente de otras peticiones lo envía `websocket:maintain`.
     *
     * @return void
     */
    public static function flushAfterResponse(): void
    {
        App::getInstance()->onTerminate(static function (): void {
            $services = self::services();
            if (!$services->publisher->hasQueued()) {
                return;
            }
            if ($services->rollBackOpenTransaction !== null && ($services->rollBackOpenTransaction)()) {
                Log::warning('ExhaustWebsocket: a transaction left open was rolled back before publishing');
            }
            $services->publisher->flush();
        });
    }

    /**
     * Conecta `seba1rx/tabmanager` (≥ 1.3) con el websocket, para el usuario de la sesión:
     * - `setPresence()`: `cleanupInactiveTabs()` consulta el registro de tabs y no borra un tab oculto o recargándose
     *   que sigue conectado (`TabManagerPresence`). Sin renovaciones recientes, tabmanager sigue con su latido (R4).
     * - `onTabsRemoved()`: cada tab borrado recibe `{type: 'tabmanager', event: 'session_lost'}` por su canal `tab:`
     *   (`SessionLostNotifier`); en el navegador, `ExhaustWebsocket.bridgeTabManager()` dispara la pérdida de sesión.
     *
     * Puede llamarse antes de abrir la sesión: el usuario se lee en cada limpieza. El aviso solo se encola; con
     * `flushAfterResponse()` sale al terminar la petición, si no con `websocket:maintain`.
     *
     *   $tabs = new SessionAdminBridge();
     *   Websocket::attachTabManager($tabs);
     *   $session->setTabHandler($tabs);
     *
     * @param TabManager $manager Gestor de tabs de la petición (p. ej. el `SessionAdminBridge` de sessionadmin).
     * @return void
     */
    public static function attachTabManager(TabManager $manager): void
    {
        $manager->setPresence(TabManagerPresence::forSession());
        $manager->onTabsRemoved(new SessionLostNotifier(self::services()->publisher, Session::identity(...)));
    }

    /**
     * @return void Olvida los servicios.
     */
    public static function reset(): void
    {
        self::$services = null;
    }
}
