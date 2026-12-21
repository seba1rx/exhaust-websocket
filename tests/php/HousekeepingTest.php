<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Call\InMemoryCallStore;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Maintenance\Housekeeping;
use ExhaustWebsocket\Outbox\InMemoryOutbox;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Support\FixedClock;
use ExhaustWebsocket\Tabs\InMemoryTabRegistry;
use PHPUnit\Framework\TestCase;

final class HousekeepingTest extends TestCase
{
    private FakeServer $server;
    private InMemoryOutbox $outbox;
    private FixedClock $clock;
    private InMemoryTabRegistry $tabs;
    private InMemoryCallStore $calls;
    private Publisher $publisher;
    private Housekeeping $housekeeping;
    private Identity $ana;

    protected function setUp(): void
    {
        $this->server = new FakeServer();
        $this->outbox = new InMemoryOutbox();
        $this->clock = new FixedClock();
        $this->tabs = new InMemoryTabRegistry();
        $this->calls = new InMemoryCallStore();
        $this->publisher = new Publisher($this->server, $this->outbox, $this->clock);
        $this->housekeeping = new Housekeeping($this->publisher, $this->calls, $this->tabs, 7200, $this->clock);
        $this->ana = new Identity('acme', 'ana');
    }

    public function testItDeliversWhatTheOutboxHoldsAndReportsTheCount(): void
    {
        $this->publisher->publish('tenant:acme', ['a' => 1]);
        $this->publisher->publish('tenant:acme', ['a' => 2]);
        $this->assertSame(['sent' => 2, 'tabsPurged' => 0], $this->housekeeping->run());
        $this->assertSame(0, $this->outbox->count());
    }

    public function testItPurgesTabsOnlyAfterTheRetention(): void
    {
        $this->tabs->touch($this->ana, 'tab-12345', 'dev-12345', $this->clock->now());
        $this->clock->advance(7199);
        $this->assertSame(0, $this->housekeeping->run()['tabsPurged'], 'dentro de la retención se conserva');
        $this->assertNotNull($this->tabs->lastSeen($this->ana, 'tab-12345'));
        $this->clock->advance(2);
        $this->assertSame(1, $this->housekeeping->run()['tabsPurged']);
        $this->assertNull($this->tabs->lastSeen($this->ana, 'tab-12345'));
    }

    public function testAnOutageOfCentrifugoDoesNotStopThePurgeAndKeepsTheMessage(): void
    {
        $this->server->down = true;
        $this->publisher->publish('tenant:acme', ['a' => 1]);
        $this->tabs->touch($this->ana, 'tab-12345', 'dev-12345', $this->clock->now());
        $this->clock->advance(8000);
        $this->assertSame(['sent' => 0, 'tabsPurged' => 1], $this->housekeeping->run());
        $this->assertSame(1, $this->outbox->count(), 'el mensaje sigue pendiente');
    }

    public function testItWorksWithoutATabRegistry(): void
    {
        $housekeeping = new Housekeeping($this->publisher, $this->calls, null, 7200, $this->clock);
        $this->assertSame(['sent' => 0, 'tabsPurged' => 0], $housekeeping->run());
    }
}
