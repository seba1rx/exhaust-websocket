<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Outbox\InMemoryOutbox;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Support\FixedClock;
use PHPUnit\Framework\TestCase;

final class PublisherTest extends TestCase
{
    private FakeServer $server;
    private InMemoryOutbox $outbox;
    private FixedClock $clock;
    private Publisher $publisher;

    protected function setUp(): void
    {
        $this->server = new FakeServer();
        $this->outbox = new InMemoryOutbox();
        $this->clock = new FixedClock();
        $this->publisher = new Publisher($this->server, $this->outbox, $this->clock, maxAttempts: 3);
    }

    public function testPublishOnlyQueuesAndNeverTouchesCentrifugo(): void
    {
        $this->server->down = true;
        $this->publisher->publish('tenant:acme', ['a' => 1]);
        $this->assertSame(1, $this->outbox->count());
        $this->assertSame([], $this->server->published);
    }

    public function testFlushSendsWhatIsPending(): void
    {
        $this->publisher->publish('tenant:acme', ['a' => 1]);
        $this->assertSame(1, $this->publisher->flush());
        $this->assertSame('tenant:acme', $this->server->published[0][0]);
        $this->assertSame(1, $this->server->published[0][1]['a']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $this->server->published[0][1]['_mid']);
        $this->assertSame(0, $this->outbox->count());
    }

    public function testAnOutageKeepsTheMessageAndItIsSentOnceCentrifugoReturns(): void
    {
        $this->server->down = true;
        $this->publisher->publish('tenant:acme', ['a' => 1]);
        $this->assertSame(0, $this->publisher->flush());
        $this->assertSame(1, $this->outbox->count());

        $this->server->down = false;
        $this->assertSame(0, $this->publisher->flush(), 'todavía en espera');
        $this->clock->advance(3);
        $this->assertSame(1, $this->publisher->flush());
        $this->assertSame(0, $this->outbox->count());
    }

    public function testAMessageIsDroppedAfterTheMaximumAttempts(): void
    {
        $this->server->down = true;
        $this->publisher->publish('tenant:acme', ['a' => 1]);
        for ($i = 0; $i < 3; $i++) {
            $this->publisher->flush();
            $this->clock->advance(600);
        }
        $this->assertSame(0, $this->outbox->count());
        $this->assertSame([], $this->server->published);
    }

    public function testTwoWorkersNeverTakeTheSameMessage(): void
    {
        $this->publisher->publish('tenant:acme', ['a' => 1]);
        $first = $this->outbox->reserve(10, $this->clock->now(), 60);
        $second = $this->outbox->reserve(10, $this->clock->now(), 60);
        $this->assertCount(1, $first);
        $this->assertCount(0, $second);
    }
    public function testOnlyChannelsBuiltWithChannelsArePublished(): void
    {
        $who = new \ExhaustWebsocket\Identity('acme', 'ana');
        foreach ([\ExhaustWebsocket\Channels::tenant('acme'), \ExhaustWebsocket\Channels::user($who), \ExhaustWebsocket\Channels::tab($who, 'tab-12345')] as $ok) {
            $this->publisher->publish($ok, ['a' => 1]);
        }
        $this->assertSame(3, $this->outbox->count());
        foreach (['', 'tenant:', 'tenant:a.b', 'user:acme', 'tab:acme.ana', 'other:acme', "tenant:acme\n", 'tenant:acme:x', 'tenant:ac me'] as $bad) {
            try {
                $this->publisher->publish($bad, []);
                $this->fail("se aceptó el canal «{$bad}»");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(3, $this->outbox->count());
    }
    public function testAnOutagePassTriesOneMessageOnlyAndLeavesTheRestUntouched(): void
    {
        $this->server->down = true;
        foreach (['a', 'b', 'c'] as $n) {
            $this->publisher->publish("tenant:{$n}", []);
        }
        $this->publisher->flush();
        // el primero falló y quedó en espera; los otros dos no se reservaron, así que siguen disponibles ya
        $this->server->down = false;
        $this->assertSame(2, $this->publisher->flush(), 'los no intentados salen en la pasada siguiente, sin esperar el backoff');
        $this->assertSame(1, $this->outbox->count());
    }
}
