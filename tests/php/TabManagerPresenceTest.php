<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use Exhaust\App;
use Exhaust\Response\Response;
use Exhaust\Tenancy\Tenant;
use ExhaustWebsocket\Access\AccessService;
use ExhaustWebsocket\Call\CallService;
use ExhaustWebsocket\Call\InMemoryCallStore;
use ExhaustWebsocket\Exhaust\Services;
use ExhaustWebsocket\Exhaust\TabManagerPresence;
use ExhaustWebsocket\Exhaust\Websocket;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Lease\InMemoryLeaseStore;
use ExhaustWebsocket\Outbox\InMemoryOutbox;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Proxy\ProxyHandler;
use ExhaustWebsocket\Proxy\RpcRegistry;
use ExhaustWebsocket\Support\FixedClock;
use ExhaustWebsocket\Tabs\InMemoryTabRegistry;
use ExhaustWebsocket\Tabs\SessionLostNotifier;
use ExhaustWebsocket\Tabs\TabLiveness;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;
use PHPUnit\Framework\TestCase;
use Seba1rx\TabManager\Contracts\SessionStoreInterface;
use Seba1rx\TabManager\TabManager;

/** Presencia de tabs para `seba1rx/tabmanager` 1.3 y aviso de pérdida por el canal del tab, con el `TabManager` real. */
final class TabManagerPresenceTest extends TestCase
{
    private const LIVE = '6ff19a11-97cb-4060-b68f-3b81836ec5f0';
    private const GONE = '7aa19a11-97cb-4060-b68f-3b81836ec5f1';
    private const NEVER = '8bb19a11-97cb-4060-b68f-3b81836ec5f2';

    private FixedClock $clock;
    private InMemoryTabRegistry $registry;
    private Identity $ana;
    /** @var array<string, mixed> Datos de sesión del `TabManager` de la prueba. */
    private array $session = [];

    protected function setUp(): void
    {
        $this->clock = new FixedClock(time());
        $this->registry = new InMemoryTabRegistry();
        $this->ana = new Identity('acme', 'ana');
        $this->session = [];
    }

    protected function tearDown(): void
    {
        Websocket::reset();
        Tenant::clear();
        $_SESSION = [];
    }

    /** `TabManager` real con un almacén en memoria (el de la sesión de la prueba). */
    private function manager(): TabManager
    {
        $session = &$this->session;
        $store = new class ($session) implements SessionStoreInterface {
            /** @param array<string, mixed> $data */
            public function __construct(private array &$data)
            {
            }
            public function start(): void
            {
            }
            public function isActive(): bool
            {
                return true;
            }
            public function get(string $key, mixed $default = null): mixed
            {
                return $this->data[$key] ?? $default;
            }
            public function set(string $key, mixed $value): void
            {
                $this->data[$key] = $value;
            }
            public function has(string $key): bool
            {
                return isset($this->data[$key]);
            }
            public function remove(string $key): void
            {
                unset($this->data[$key]);
            }
        };
        return new TabManager($store);
    }

    /**
     * Deja un tab como lo vería tabmanager tras callar su latido: inactivo (p. ej. `beforeunload` de una recarga) y sin
     * actividad desde hace `$age` segundos.
     */
    private function silence(string $tab, int $age): void
    {
        $this->session['tabmanager']['tabs'][$tab]['is_active'] = false;
        $this->session['tabmanager']['tabs'][$tab]['last_active'] = time() - $age;
    }

    private function presence(?Identity $who = null): TabManagerPresence
    {
        return new TabManagerPresence($this->registry, $who ?? $this->ana, 120, $this->clock);
    }

    public function testLastSeenReportsOnlyTheSessionUsersKnownTabsAndAConnectedOneAsAliveNow(): void
    {
        $now = $this->clock->now();
        $this->registry->touch($this->ana, self::LIVE, 'device-aaaa', $now - 50);
        $this->registry->touch($this->ana, self::GONE, 'device-aaaa', $now - 500);
        // el mismo id de tab en otro usuario o en otro tenant no cuenta para ana
        $this->registry->touch(new Identity('acme', 'beto'), self::NEVER, 'device-bbbb', $now);
        $this->registry->touch(new Identity('globex', 'ana'), self::NEVER, 'device-cccc', $now);

        $seen = $this->presence()->lastSeen([self::LIVE, self::GONE, self::NEVER]);

        // conectado (renovó hace 50 s, dentro de 120): vive ahora; un plazo de limpieza corto no lo borra.
        // GONE sin renovar no se informa: tabmanager le aplica su regla de siempre
        $this->assertSame([self::LIVE => $now], $seen);
        $this->assertSame([], $this->presence()->lastSeen([]));
        $this->assertSame([], $this->presence()->lastSeen(['otro-tab-que-no-existe']));
    }

    public function testItIsReliableOnlyWithASessionUserAndARecentRenewalOfAnyone(): void
    {
        $this->assertFalse($this->presence()->isReliable(), 'nadie renovó nunca');
        $this->registry->touch(new Identity('globex', 'carla'), self::NEVER, 'device-cccc', $this->clock->now());
        $this->assertTrue($this->presence()->isReliable());
        $this->clock->advance(121);
        $this->assertFalse($this->presence()->isReliable(), 'sin renovaciones en 120 s Centrifugo puede estar caído');

        $this->registry->touch($this->ana, self::LIVE, 'device-aaaa', $this->clock->now());
        $guest = new TabManagerPresence($this->registry, static fn (): ?Identity => null, 120, $this->clock);
        $this->assertFalse($guest->isReliable());
        $this->assertSame([], $guest->lastSeen([self::LIVE]));
    }

    public function testCleanupKeepsAHiddenConnectedTabDeletesAGoneOneAndWarnsItsChannel(): void
    {
        $manager = $this->manager();
        foreach ([self::LIVE, self::GONE, self::NEVER] as $tab) {
            $manager->indexNewTab($tab);
            $this->silence($tab, 600);
        }
        $now = $this->clock->now();
        $this->registry->touch($this->ana, self::LIVE, 'device-aaaa', $now - 50);   // oculto, pero conectado
        $this->registry->touch($this->ana, self::GONE, 'device-aaaa', $now - 400);  // sin conexión desde hace rato
        $server = new FakeServer();
        $publisher = new Publisher($server, new InMemoryOutbox());
        $manager->setPresence($this->presence());
        $manager->onTabsRemoved(new SessionLostNotifier($publisher, $this->ana));

        // con un plazo menor que el intervalo de renovación (60 s), como el `autoCleanupTabs = 30` de engeen
        $removed = $manager->cleanupInactiveTabs(30);
        $publisher->flush();

        // NEVER: el websocket no lo conoce y sigue la regla de tabmanager (inactivo y viejo: se borra)
        $this->assertSame(2, $removed);
        $this->assertTrue($manager->isTabIndexed(self::LIVE));
        $this->assertFalse($manager->isTabIndexed(self::GONE));
        $this->assertSame(
            ['tab:acme.ana.' . self::GONE, 'tab:acme.ana.' . self::NEVER],
            array_column($server->published, 0),
        );
        foreach ($server->published as [, $data]) {
            unset($data['_mid']);
            $this->assertSame(['type' => 'tabmanager', 'event' => 'session_lost'], $data);
        }
    }

    public function testWithoutRecentRenewalsTabmanagerFallsBackToItsOwnRule(): void
    {
        $manager = $this->manager();
        $manager->indexNewTab(self::LIVE);
        $manager->indexNewTab(self::GONE);
        $this->silence(self::GONE, 600);
        // el último aviso de vida es de hace 10 minutos: Centrifugo caído, nadie renueva
        $this->registry->touch($this->ana, self::LIVE, 'device-aaaa', $this->clock->now() - 600);
        $this->registry->touch($this->ana, self::GONE, 'device-aaaa', $this->clock->now() - 600);
        $manager->setPresence($this->presence());

        $this->assertSame(1, $manager->cleanupInactiveTabs(30));
        // activo según su latido: la regla de siempre no lo borra aunque el websocket lo diera por perdido
        $this->assertTrue($manager->isTabIndexed(self::LIVE));
        $this->assertFalse($manager->isTabIndexed(self::GONE));
    }

    public function testAfterAnOutageAnActiveTabNotYetReconnectedIsKeptWhenAnotherTabRenews(): void
    {
        $manager = $this->manager();
        $manager->indexNewTab(self::LIVE);
        $manager->indexNewTab(self::GONE);
        // GONE: oculto, su latido lo dejó activo hace 10 minutos y aún no se reconecta tras la caída
        $this->session['tabmanager']['tabs'][self::GONE]['last_active'] = time() - 600;
        $this->registry->touch($this->ana, self::GONE, 'device-aaaa', $this->clock->now() - 600);
        // Centrifugo volvió: otro tab (de cualquiera) ya renovó, así que la presencia vuelve a ser confiable
        $this->registry->touch(new Identity('globex', 'carla'), self::NEVER, 'device-cccc', $this->clock->now());
        $manager->setPresence($this->presence());
        $this->assertTrue($this->presence()->isReliable());

        $this->assertSame(0, $manager->cleanupInactiveTabs(30));
        $this->assertTrue($manager->isTabIndexed(self::GONE), 'activo según su latido: no se borra por un registro viejo');
    }

    public function testFlushAfterResponseDoesNothingWhenTheRequestQueuedNothing(): void
    {
        $server = new FakeServer();
        $outbox = new InMemoryOutbox();
        $rolledBack = 0;
        $this->useServices($server, $outbox, static function () use (&$rolledBack): bool {
            $rolledBack++;
            return false;
        });
        // pendiente de otra petición: lo envía websocket:maintain, no un /health
        $outbox->add('tenant:acme', ['type' => 'notice', '_mid' => 'x'], time());
        Websocket::flushAfterResponse();

        App::getInstance()->terminate(Response::json([]));

        $this->assertSame(0, $rolledBack, 'no abre la base de datos');
        $this->assertSame([], $server->published);
        $this->assertSame(1, $outbox->count());
    }

    public function testTheNotifierSkipsIdsThatCannotBeAChannelAndNeedsAUser(): void
    {
        $server = new FakeServer();
        $publisher = new Publisher($server, new InMemoryOutbox());
        (new SessionLostNotifier($publisher, $this->ana))(['bad.id:x', 'short', self::GONE, self::GONE]);
        (new SessionLostNotifier($publisher, static fn (): ?Identity => null))([self::LIVE]);
        $publisher->flush();
        $this->assertSame(['tab:acme.ana.' . self::GONE], array_column($server->published, 0));
    }

    /** Servicios en memoria, con registro de tabs y la función que revierte la transacción abierta. */
    private function useServices(FakeServer $server, InMemoryOutbox $outbox, ?\Closure $rollBack = null): void
    {
        $tickets = new HmacTicketIssuer(str_repeat('k', 32));
        $leases = new InMemoryLeaseStore();
        $calls = new InMemoryCallStore();
        $rpc = new RpcRegistry();
        Websocket::use(new Services(
            $tickets,
            $leases,
            $calls,
            $server,
            new Publisher($server, $outbox),
            new AccessService($leases, $server),
            new CallService($server, $calls),
            new ProxyHandler($tickets, $leases, $calls, $rpc, 60, static fn (string $t, callable $fn): mixed => $fn()),
            $rpc,
            'secreto-compartido-de-prueba',
            $this->registry,
            new TabLiveness($this->registry, 60),
            rollBackOpenTransaction: $rollBack,
        ));
    }

    public function testAttachTabManagerWiresPresenceAndTheWarningForTheSessionUser(): void
    {
        $server = new FakeServer();
        $this->useServices($server, new InMemoryOutbox());
        $manager = $this->manager();
        $manager->indexNewTab(self::LIVE);
        $manager->indexNewTab(self::GONE);
        $this->silence(self::LIVE, 600);
        $this->silence(self::GONE, 600);
        $this->registry->touch($this->ana, self::LIVE, 'device-aaaa', time());
        $this->registry->touch($this->ana, self::GONE, 'device-aaaa', time() - 600);

        // se engancha antes de que haya sesión (como antes de activateSession()): el usuario se lee al limpiar
        Websocket::attachTabManager($manager);
        Tenant::set('acme');
        $_SESSION['sessionadmin'] = ['isUser' => true, 'id_user' => 'ana'];

        $this->assertSame(1, $manager->cleanupInactiveTabs(30));
        $this->assertTrue($manager->isTabIndexed(self::LIVE));
        $this->assertSame([], $server->published, 'solo encola: publica flush()');
        Websocket::services()->publisher->flush();
        $this->assertSame(['tab:acme.ana.' . self::GONE], array_column($server->published, 0));
    }

    public function testFlushAfterResponsePublishesFromTheTerminateHookAfterRollingBackALeftOpenTransaction(): void
    {
        $server = new FakeServer();
        $outbox = new InMemoryOutbox();
        $rolledBack = 0;
        $this->useServices($server, $outbox, static function () use (&$rolledBack): bool {
            $rolledBack++;
            return false;
        });
        Websocket::flushAfterResponse();
        Websocket::services()->publisher->publish('tenant:acme', ['type' => 'notice']);
        $this->assertSame([], $server->published, 'nada sale antes de terminar la petición');

        App::getInstance()->terminate(Response::json([]));

        $this->assertSame(1, $rolledBack);
        $this->assertSame(['tenant:acme'], array_column($server->published, 0));
    }

    public function testFlushAfterResponseWithCentrifugoDownKeepsTheMessageQueued(): void
    {
        $server = new FakeServer();
        $server->down = true;
        $outbox = new InMemoryOutbox();
        $this->useServices($server, $outbox);
        Websocket::flushAfterResponse();
        Websocket::services()->publisher->publish('tenant:acme', ['type' => 'notice']);

        App::getInstance()->terminate(Response::json([]));

        $this->assertSame(1, $outbox->count(), 'queda para websocket:maintain');
    }
}
