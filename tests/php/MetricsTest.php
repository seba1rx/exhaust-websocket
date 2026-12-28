<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use Exhaust\Console\Kernel;
use Exhaust\Health\Health;
use Exhaust\Tenancy\Tenant;
use ExhaustWebsocket\Access\AccessService;
use ExhaustWebsocket\Call\CallService;
use ExhaustWebsocket\Call\InMemoryCallStore;
use ExhaustWebsocket\Exhaust\MetricsCommand;
use ExhaustWebsocket\Exhaust\Services;
use ExhaustWebsocket\Exhaust\Websocket;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Lease\InMemoryLeaseStore;
use ExhaustWebsocket\Maintenance\Metrics;
use ExhaustWebsocket\Outbox\InMemoryOutbox;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Proxy\ProxyHandler;
use ExhaustWebsocket\Proxy\RpcRegistry;
use ExhaustWebsocket\Support\FixedClock;
use ExhaustWebsocket\Tabs\InMemoryTabRegistry;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/** Métricas agregadas, el comando que las imprime y el check informativo de `/ready`. */
final class MetricsTest extends TestCase
{
    private FakeServer $server;
    private FixedClock $clock;
    private InMemoryOutbox $outbox;
    private InMemoryTabRegistry $tabs;
    private Publisher $publisher;
    private Metrics $metrics;

    protected function setUp(): void
    {
        $this->server = new FakeServer();
        $this->clock = new FixedClock(10_000);
        $this->outbox = new InMemoryOutbox();
        $this->tabs = new InMemoryTabRegistry();
        $this->publisher = new Publisher($this->server, $this->outbox, $this->clock);
        $this->metrics = new Metrics($this->publisher, $this->server, $this->tabs, 120, $this->clock);
        $calls = new InMemoryCallStore();
        $leases = new InMemoryLeaseStore();
        $tickets = new HmacTicketIssuer(str_repeat('k', 32));
        $rpc = new RpcRegistry();
        Websocket::use(new Services(
            $tickets,
            $leases,
            $calls,
            $this->server,
            $this->publisher,
            new AccessService($leases, $this->server),
            new CallService($this->server, $calls),
            new ProxyHandler($tickets, $leases, $calls, $rpc, 60, static fn (string $t, callable $fn): mixed => Tenant::run($t, $fn)),
            $rpc,
            'secreto-compartido-de-prueba',
            metrics: $this->metrics,
        ));
        Health::reset();
    }

    protected function tearDown(): void
    {
        Websocket::reset();
        Health::reset();
    }

    /** @return array<string, int> */
    private function values(): array
    {
        return array_map(static fn (array $m): int => $m['value'], $this->metrics->collect());
    }

    public function testItReportsConnectionsQueueAndTabs(): void
    {
        $this->server->clients = 7;
        $this->publisher->publish('tenant:acme', ['a' => 1]);
        $this->publisher->publish('tenant:acme', ['a' => 2]);
        $this->clock->advance(40);
        $ana = new Identity('acme', 'ana');
        $this->tabs->touch($ana, 'tab-1', 'device-aaaa', 9_990);    // reciente
        $this->tabs->touch($ana, 'tab-2', 'device-aaaa', 9_000);    // antiguo
        $this->tabs->touch(new Identity('globex', 'carla'), 'tab-1', 'device-bbbb', 10_030);

        $v = $this->values();

        $this->assertSame(1, $v['exhaust_websocket_up']);
        $this->assertSame(7, $v['exhaust_websocket_clients']);
        $this->assertSame(2, $v['exhaust_websocket_outbox_pending']);
        $this->assertSame(2, $v['exhaust_websocket_outbox_due']);
        $this->assertSame(0, $v['exhaust_websocket_outbox_retrying']);
        $this->assertSame(40, $v['exhaust_websocket_outbox_overdue_seconds']);
        $this->assertSame(3, $v['exhaust_websocket_tabs_known']);
        $this->assertSame(2, $v['exhaust_websocket_tabs_connected'], 'solo los que renovaron en los últimos 120 s');
        $this->assertSame(10, $v['exhaust_websocket_last_renewal_age_seconds']);
    }

    public function testACentrifugoOutageIsAMetricNotAnError(): void
    {
        $this->server->down = true;
        $this->publisher->publish('tenant:acme', ['a' => 1]);

        $v = $this->values();

        $this->assertSame(0, $v['exhaust_websocket_up']);
        $this->assertArrayNotHasKey('exhaust_websocket_clients', $v);
        $this->assertSame(1, $v['exhaust_websocket_outbox_pending']);
    }

    public function testFailedDeliveriesCountAsRetryingAndAgeTheQueueOnlyWhenOverdue(): void
    {
        $this->server->down = true;
        $this->publisher->publish('tenant:acme', ['a' => 1]);
        $this->publisher->flush();   // falla: queda para más tarde

        $v = $this->values();

        $this->assertSame(1, $v['exhaust_websocket_outbox_retrying']);
        $this->assertSame(0, $v['exhaust_websocket_outbox_due'], 'aún no toca reintentar');
        $this->assertSame(0, $v['exhaust_websocket_outbox_overdue_seconds']);
        $this->clock->advance(3600);
        $this->assertGreaterThan(0, $this->values()['exhaust_websocket_outbox_overdue_seconds']);
    }

    public function testTheTextFormatIsPrometheusAndCarriesNoIdentifyingData(): void
    {
        $this->tabs->touch(new Identity('acme', 'ana'), 'tab-secreto-1', 'device-aaaa', 9_990);
        $this->publisher->publish('user:acme.ana', ['text' => 'contenido privado']);

        $text = $this->metrics->prometheus();

        $this->assertStringContainsString("# TYPE exhaust_websocket_up gauge\nexhaust_websocket_up 1\n", $text);
        $this->assertMatchesRegularExpression('/^[a-z_]+ \d+$/m', $text);
        foreach (['acme', 'ana', 'tab-secreto', 'contenido', 'device', '{'] as $leak) {
            $this->assertStringNotContainsString($leak, $text, "la salida no debe llevar «{$leak}»");
        }
        $this->assertStringEndsWith("\n", $text);
    }

    public function testTheCommandPrintsTheMetrics(): void
    {
        $out = new BufferedOutput();

        $code = (new Kernel())->add(new MetricsCommand())->call('websocket:metrics', [], $out);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('exhaust_websocket_outbox_pending 0', $out->fetch());
    }

    public function testReadyIsInformativeByDefaultSoAnOutageNeverTakesTheNodeOut(): void
    {
        Websocket::health();
        $this->assertTrue(Health::run()['ok']);
        $this->assertArrayNotHasKey('skipped', Health::run()['checks']['websocket']);

        $this->server->down = true;
        $down = Health::run();
        $this->assertTrue($down['ok'], 'R4: sin Centrifugo el HTTP sigue sirviendo');
        $this->assertTrue($down['checks']['websocket']['skipped']);
        $this->assertSame('websocket server unreachable', $down['checks']['websocket']['message']);
    }

    public function testReadyWarnsWhenTheQueueStopsDrainingAndFailsOnlyInStrictMode(): void
    {
        $this->publisher->publish('tenant:acme', ['a' => 1]);
        $this->clock->advance(301);

        Websocket::health();
        $lenient = Health::run();
        $this->assertTrue($lenient['ok']);
        $this->assertSame('publication queue is not draining', $lenient['checks']['websocket']['message']);

        Health::reset();
        Websocket::health(strict: true);
        $strict = Health::run();
        $this->assertFalse($strict['ok']);
        $this->assertSame('publication queue is not draining', $strict['checks']['websocket']['message']);

        $this->server->down = true;
        $this->assertSame('websocket server unreachable', Health::run()['checks']['websocket']['message']);
    }

    public function testReadyMessagesCarryNoNumbersOrNames(): void
    {
        Websocket::health();
        $this->server->down = true;

        $this->assertDoesNotMatchRegularExpression('/\d/', Health::run()['checks']['websocket']['message']);
    }
}
