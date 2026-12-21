<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use Exhaust\Console\Kernel;
use Exhaust\Scheduling\Schedule;
use Exhaust\Tenancy\Tenant;
use ExhaustWebsocket\Access\AccessService;
use ExhaustWebsocket\Call\CallService;
use ExhaustWebsocket\Call\InMemoryCallStore;
use ExhaustWebsocket\Exhaust\MaintainCommand;
use ExhaustWebsocket\Exhaust\Services;
use ExhaustWebsocket\Exhaust\Websocket;
use ExhaustWebsocket\Lease\InMemoryLeaseStore;
use ExhaustWebsocket\Maintenance\Housekeeping;
use ExhaustWebsocket\Outbox\InMemoryOutbox;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Proxy\ProxyHandler;
use ExhaustWebsocket\Proxy\RpcRegistry;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/** `websocket:maintain` dentro del `Kernel` de exhaust y agendado cada minuto. */
final class MaintainCommandTest extends TestCase
{
    private FakeServer $server;
    private Publisher $publisher;

    protected function setUp(): void
    {
        $this->server = new FakeServer();
        $this->publisher = new Publisher($this->server, new InMemoryOutbox());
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
            housekeeping: new Housekeeping($this->publisher, $calls, null, 7200),
        ));
    }

    protected function tearDown(): void
    {
        Websocket::reset();
    }

    public function testTheCommandDeliversPendingMessagesThroughTheKernel(): void
    {
        $kernel = (new Kernel())->add(new MaintainCommand());
        $this->publisher->publish('tenant:acme', ['a' => 1]);
        $out = new BufferedOutput();

        $this->assertSame(0, $kernel->call('websocket:maintain', [], $out));
        $this->assertStringContainsString('sent=1', $out->fetch());
        $this->assertCount(1, $this->server->published);
    }

    public function testTheHelperSchedulesItEveryMinuteWithoutOverlap(): void
    {
        $kernel = (new Kernel())->add(new MaintainCommand())->schedule(Websocket::schedule(...));
        $this->publisher->publish('tenant:acme', ['a' => 1]);

        $results = $kernel->buildSchedule()->runDue(new \DateTimeImmutable('2026-12-21 10:07:00'));

        $this->assertCount(1, $results);
        $this->assertStringStartsNotWith('failed', (string) reset($results));
        $this->assertCount(1, $this->server->published);
    }
}
