<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Call\InMemoryCallStore;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Lease\InMemoryLeaseStore;
use ExhaustWebsocket\Maintenance\Housekeeping;
use ExhaustWebsocket\Outbox\InMemoryOutbox;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Proxy\ProxyHandler;
use ExhaustWebsocket\Proxy\RpcRegistry;
use ExhaustWebsocket\Support\FixedClock;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;
use ExhaustWebsocket\Ticket\InMemoryUsedTickets;
use PHPUnit\Framework\TestCase;

/** Un ticket de conexión vale una sola vez. */
final class UsedTicketsTest extends TestCase
{
    private FixedClock $clock;
    private HmacTicketIssuer $tickets;
    private InMemoryLeaseStore $leases;
    private InMemoryUsedTickets $used;
    private ProxyHandler $proxy;
    private Identity $ana;

    protected function setUp(): void
    {
        $this->clock = new FixedClock();
        $this->tickets = new HmacTicketIssuer(str_repeat('k', 32), 30, $this->clock);
        $this->leases = new InMemoryLeaseStore();
        $this->used = new InMemoryUsedTickets();
        $this->ana = new Identity('acme', 'ana');
        $this->proxy = new ProxyHandler($this->tickets, $this->leases, new InMemoryCallStore(), new RpcRegistry(), 60, null, $this->clock, usedTickets: $this->used);
    }

    /** @return array<string, mixed> */
    private function connectWith(string $ticket): array
    {
        return $this->proxy->handle('connect', ['data' => ['ticket' => $ticket]]) ?? [];
    }

    public function testTheSameTicketOpensOnlyOneConnection(): void
    {
        $lease = $this->leases->claim($this->ana, 'dev-12345');
        $ticket = $this->tickets->issue($this->ana, 'tab-12345', 'dev-12345', $lease->version);

        $this->assertSame('acme.ana', $this->connectWith($ticket)['result']['user']);
        $replay = $this->connectWith($ticket);
        $this->assertArrayNotHasKey('result', $replay, 'el replay no recibe canales');
        $this->assertSame(['code' => 403, 'message' => 'ticket_reused', 'temporary' => true], $replay['error']);
    }

    public function testAFreshTicketWorksAfterAReplay(): void
    {
        $lease = $this->leases->claim($this->ana, 'dev-12345');
        $first = $this->tickets->issue($this->ana, 'tab-12345', 'dev-12345', $lease->version);
        $this->connectWith($first);
        $this->connectWith($first);
        $second = $this->tickets->issue($this->ana, 'tab-12345', 'dev-12345', $lease->version);
        $this->assertSame('acme.ana', $this->connectWith($second)['result']['user'], 'el cliente legítimo reintenta con otro ticket');
    }

    public function testATicketOfAReplacedCredentialIsRefusedAndDoesNotUseUpTheRecord(): void
    {
        $old = $this->leases->claim($this->ana, 'dev-aaaaaa');
        $ticket = $this->tickets->issue($this->ana, 'tab-12345', 'dev-aaaaaa', $old->version);
        $this->leases->claim($this->ana, 'dev-bbbbbb');
        $this->assertArrayHasKey('disconnect', $this->connectWith($ticket));
        $this->assertSame(0, $this->used->purge($this->clock->now() + 1000), 'nada se registró');
    }

    public function testAFailingStoreNeverLetsAConnectionIn(): void
    {
        $failing = new class () implements \ExhaustWebsocket\Contracts\UsedTickets {
            public function consume(string $id, int $expiresAt): bool
            {
                throw new \RuntimeException('base caída');
            }
            public function purge(int $now): int
            {
                return 0;
            }
        };
        $proxy = new ProxyHandler($this->tickets, $this->leases, new InMemoryCallStore(), new RpcRegistry(), 60, null, $this->clock, usedTickets: $failing);
        $lease = $this->leases->claim($this->ana, 'dev-12345');
        $ticket = $this->tickets->issue($this->ana, 'tab-12345', 'dev-12345', $lease->version);
        $this->expectException(\RuntimeException::class);
        $proxy->handle('connect', ['data' => ['ticket' => $ticket]]);
    }

    public function testAForgedTicketNeverReachesTheStore(): void
    {
        $this->connectWith('x.y');
        $this->connectWith(str_repeat('a', 40) . '.' . str_repeat('0', 64));
        $this->assertSame(0, $this->used->purge($this->clock->now() + 1000), 'nada se registró');
    }

    public function testWithoutAStoreTheDefaultStillBlocksReplayInTheProcess(): void
    {
        $proxy = new ProxyHandler($this->tickets, $this->leases, new InMemoryCallStore(), new RpcRegistry(), 60, null, $this->clock);
        $lease = $this->leases->claim($this->ana, 'dev-12345');
        $ticket = $this->tickets->issue($this->ana, 'tab-12345', 'dev-12345', $lease->version);
        $body = ['data' => ['ticket' => $ticket]];
        $this->assertArrayHasKey('result', $proxy->handle('connect', $body) ?? []);
        $this->assertSame(403, $proxy->handle('connect', $body)['error']['code'] ?? null);
    }

    public function testConsumeIsOnceAndPurgeForgetsOnlyTheExpired(): void
    {
        $this->assertTrue($this->used->consume('a', 100));
        $this->assertFalse($this->used->consume('a', 100));
        $this->assertTrue($this->used->consume('b', 200));
        $this->assertSame(1, $this->used->purge(150));
        $this->assertTrue($this->used->consume('a', 300), 'vencido y olvidado: el id puede registrarse otra vez');
        $this->assertFalse($this->used->consume('b', 200));
    }

    public function testHousekeepingPurgesExpiredTickets(): void
    {
        $server = new FakeServer();
        $housekeeping = new Housekeeping(new Publisher($server, new InMemoryOutbox(), $this->clock), new InMemoryCallStore(), null, 7200, $this->clock, $this->used);
        $this->used->consume('viejo', $this->clock->now() + 30);
        $this->clock->advance(31);
        $housekeeping->run();
        $this->assertFalse($this->used->consume('viejo', $this->clock->now() + 30), 'dentro del margen de reloj todavía se recuerda');
        $this->clock->advance(61);
        $housekeeping->run();
        $this->assertTrue($this->used->consume('viejo', $this->clock->now() + 30), 'pasado el margen ya estaba purgado');
    }
}
