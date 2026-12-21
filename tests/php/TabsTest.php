<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Support\FixedClock;
use ExhaustWebsocket\Tabs\InMemoryTabRegistry;
use ExhaustWebsocket\Tabs\TabIndex;
use ExhaustWebsocket\Tabs\TabLiveness;
use ExhaustWebsocket\Tabs\TabReaper;
use ExhaustWebsocket\Tabs\TabState;
use PHPUnit\Framework\TestCase;

final class TabsTest extends TestCase
{
    private FixedClock $clock;
    private InMemoryTabRegistry $registry;
    private TabLiveness $liveness;
    private TabReaper $reaper;
    private Identity $ana;

    protected function setUp(): void
    {
        $this->clock = new FixedClock();
        $this->registry = new InMemoryTabRegistry();
        // renueva cada 60 s: conectado hasta 120 s; plazo de gracia de 1 hora
        $this->liveness = new TabLiveness($this->registry, 60, 3600, $this->clock);
        $this->reaper = new TabReaper($this->liveness, $this->registry);
        $this->ana = new Identity('acme', 'ana');
    }

    private function see(string $tab, ?Identity $who = null): void
    {
        $this->registry->touch($who ?? $this->ana, $tab, 'device-aaaa', $this->clock->now());
    }

    public function testATabMovesThroughTheStatesAsItStopsRenewing(): void
    {
        $this->assertSame(TabState::Unknown, $this->liveness->state($this->ana, 'tab-1'));
        $this->see('tab-1');
        $this->assertSame(TabState::Connected, $this->liveness->state($this->ana, 'tab-1'));

        $this->clock->advance(120);
        $this->assertSame(TabState::Connected, $this->liveness->state($this->ana, 'tab-1'));
        $this->clock->advance(1);
        $this->assertSame(TabState::Disconnected, $this->liveness->state($this->ana, 'tab-1'));

        $this->clock->advance(3600 - 121);
        $this->assertSame(TabState::Disconnected, $this->liveness->state($this->ana, 'tab-1'), 'a los 60 min sigue dentro del plazo');
        $this->clock->advance(122);
        $this->assertSame(TabState::Expired, $this->liveness->state($this->ana, 'tab-1'), 'pasada la hora, vencido');
    }

    public function testATabThatWakesUpComesBackWithTheSameIdAndConnected(): void
    {
        $this->see('tab-1');
        $this->clock->advance(1800);
        $this->assertSame(TabState::Disconnected, $this->liveness->state($this->ana, 'tab-1'));
        $this->see('tab-1');
        $this->assertSame(TabState::Connected, $this->liveness->state($this->ana, 'tab-1'));
    }

    public function testTabsOfOneUserNeverAppearForAnother(): void
    {
        $this->see('tab-1');
        $this->assertSame([], $this->liveness->tabsOf(new Identity('globex', 'ana')));
        $this->assertSame(TabState::Unknown, $this->liveness->state(new Identity('acme', 'beto'), 'tab-1'));
    }

    public function testTheServiceIsHealthyOnlyWhileSomeoneKeepsRenewing(): void
    {
        $this->assertFalse($this->liveness->healthy(), 'sin ningún tab visto no se puede afirmar nada');
        $this->see('tab-1');
        $this->assertTrue($this->liveness->healthy());
        $this->clock->advance(121);
        $this->assertFalse($this->liveness->healthy(), 'si nadie renueva, Centrifugo puede estar caído');
    }

    public function testReaperMarksOnlyExpiredTabsInactiveAndNeverDeletes(): void
    {
        $index = new FakeTabIndex(['viejo', 'dormido', 'vivo', 'ajeno']);
        $this->see('viejo');
        $this->clock->advance(3601);
        $this->see('dormido');
        $this->clock->advance(600);
        $this->see('vivo');
        // 'ajeno' nunca lo vio el websocket

        $this->assertSame(['viejo'], $this->reaper->reap($this->ana, $index));
        $this->assertEqualsCanonicalizing(['viejo', 'dormido', 'vivo', 'ajeno'], $index->ids, 'no se borra nada');
        $this->assertSame(['viejo'], $index->inactive);
        $this->assertNull($this->registry->lastSeen($this->ana, 'viejo'));
    }

    public function testReaperDoesNothingWhenTheWebsocketServiceIsNotHealthy(): void
    {
        $index = new FakeTabIndex(['viejo']);
        $this->see('viejo');
        $this->clock->advance(7200);
        // nadie renovó en dos horas: Centrifugo pudo caerse, así que ni siquiera el vencido se toca
        $this->assertSame([], $this->reaper->reap($this->ana, $index));
        $this->assertSame([], $index->inactive);
    }

    public function testPurgeRemovesRowsOlderThanTheRetention(): void
    {
        $this->see('tab-1');
        $this->clock->advance(100);
        $this->see('tab-2');
        $this->assertSame(1, $this->registry->purge($this->clock->now() - 50));
        $this->assertNull($this->registry->lastSeen($this->ana, 'tab-1'));
        $this->assertNotNull($this->registry->lastSeen($this->ana, 'tab-2'));
    }
}

/** Gestor de tabs falso. */
final class FakeTabIndex implements TabIndex
{
    /** @var list<string> */
    public array $inactive = [];

    /** @param list<string> $ids */
    public function __construct(public array $ids)
    {
    }

    /** {@inheritDoc} */
    public function tabIds(): array
    {
        return $this->ids;
    }

    /** {@inheritDoc} */
    public function markInactive(string $tab): void
    {
        $this->inactive[] = $tab;
    }
}
