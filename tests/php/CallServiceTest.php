<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Call\CallService;
use ExhaustWebsocket\Call\InMemoryCallStore;
use ExhaustWebsocket\Exceptions\ServerUnavailable;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Support\FixedClock;
use PHPUnit\Framework\TestCase;

final class CallServiceTest extends TestCase
{
    private FakeServer $server;
    private InMemoryCallStore $calls;
    private FixedClock $clock;
    private CallService $service;
    private Identity $ana;

    protected function setUp(): void
    {
        $this->server = new FakeServer();
        $this->calls = new InMemoryCallStore();
        $this->clock = new FixedClock();
        $this->ana = new Identity('acme', 'ana');
        $this->server->presence['user:acme.ana'] = ['client-1' => ['tab' => 'tab-12345', 'device' => 'dev-12345']];
        $this->service = new CallService($this->server, $this->calls, 5, $this->clock, fn (int $us) => $this->clock->advance(1));
    }

    public function testStartPublishesToTheTabChannelAndRemembersTheCalledConnection(): void
    {
        $id = $this->service->start($this->ana, 'tab-12345', 'tab.state', ['a' => 1]);
        $this->assertNotNull($id);
        $this->assertSame('tab:acme.ana.tab-12345', $this->server->published[0][0]);
        $this->assertSame(['type' => 'call', 'id' => $id, 'method' => 'tab.state', 'params' => ['a' => 1]], $this->server->published[0][1]);
        $this->assertFalse($this->calls->reply($id, $this->ana, 'otra-conexion', 'x', $this->clock->now()));
        $this->assertTrue($this->calls->reply($id, $this->ana, 'client-1', 'x', $this->clock->now()));
    }

    public function testAnUnconnectedTabIsNotCalled(): void
    {
        $this->assertNull($this->service->start($this->ana, 'tab-noexiste', 'tab.state'));
        $this->assertSame([], $this->server->published);
    }

    public function testAsyncModeNeedsNoWaiting(): void
    {
        $id = (string) $this->service->start($this->ana, 'tab-12345', 'tab.state');
        $this->assertNull($this->service->result($id, $this->ana));
        $this->calls->reply($id, $this->ana, 'client-1', ['ok' => true], $this->clock->now());
        $this->assertSame(['result' => ['ok' => true]], $this->service->result($id, $this->ana));
    }

    public function testAwaitReturnsTheAnswerAndGivesUpAtTheDeadline(): void
    {
        $id = (string) $this->service->start($this->ana, 'tab-12345', 'tab.state');
        $this->assertNull($this->service->await($id, $this->ana));
        $this->assertGreaterThanOrEqual(5, $this->clock->now() - 1_800_000_000);

        $id = (string) $this->service->start($this->ana, 'tab-12345', 'tab.state');
        $this->calls->reply($id, $this->ana, 'client-1', 'listo', $this->clock->now());
        $this->assertSame(['result' => 'listo'], $this->service->await($id, $this->ana));
    }

    public function testStartPropagatesAnOutageSoTheRouteCanAnswer503(): void
    {
        $this->server->down = true;
        $this->expectException(ServerUnavailable::class);
        $this->service->start($this->ana, 'tab-12345', 'tab.state');
    }
    public function testAnotherUserCannotReadTheResultOfSomeoneElsesCall(): void
    {
        $id = (string) $this->service->start($this->ana, 'tab-12345', 'tab.state');
        $this->calls->reply($id, $this->ana, 'client-1', 'privado', $this->clock->now());
        $this->assertSame(['result' => 'privado'], $this->service->result($id, $this->ana));
        $this->assertNull($this->service->result($id, new Identity('globex', 'ana')));
        $this->assertNull($this->service->result($id, new Identity('acme', 'beto')));
    }
}
