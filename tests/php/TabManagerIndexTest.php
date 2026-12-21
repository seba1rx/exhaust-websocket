<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Exhaust\TabManagerIndex;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Support\FixedClock;
use ExhaustWebsocket\Tabs\InMemoryTabRegistry;
use ExhaustWebsocket\Tabs\TabLiveness;
use ExhaustWebsocket\Tabs\TabReaper;
use PHPUnit\Framework\TestCase;
use Seba1rx\TabManager\Contracts\SessionStoreInterface;
use Seba1rx\TabManager\TabManager;

/** El `TabManager` real de `seba1rx/tabmanager`, con un almacén en memoria, limpiado con lo que sabe el websocket. */
final class TabManagerIndexTest extends TestCase
{
    public function testTheRealTabManagerGetsTheExpiredTabMarkedInactiveAndKeepsTheLiveOne(): void
    {
        $store = new class () implements SessionStoreInterface {
            /** @var array<string, mixed> */
            public array $data = [];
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
        $manager = new TabManager($store);
        $live = '6ff19a11-97cb-4060-b68f-3b81836ec5f0';
        $dead = '7aa19a11-97cb-4060-b68f-3b81836ec5f1';
        $manager->indexNewTab($live);
        $manager->indexNewTab($dead);
        // el tab "muerto" nunca avisó de su cierre: tabmanager lo ve activo para siempre
        $this->assertTrue($manager->isTabIndexed($dead));

        $clock = new FixedClock();
        $registry = new InMemoryTabRegistry();
        $liveness = new TabLiveness($registry, 60, 3600, $clock);
        $ana = new Identity('acme', 'ana');
        $registry->touch($ana, $dead, 'device-aaaa', $clock->now());
        $clock->advance(4000);
        $registry->touch($ana, $live, 'device-aaaa', $clock->now());

        $marked = (new TabReaper($liveness, $registry))->reap($ana, new TabManagerIndex($manager));

        $this->assertSame([$dead], $marked);
        $this->assertTrue($manager->isTabIndexed($dead), 'sus datos siguen: borrar es cosa de tabmanager');
        $this->assertSame(0, $manager->cleanupInactiveTabs(3600), 'aún dentro del plazo de tabmanager');
        $this->assertTrue($manager->isTabIndexed($live));
    }
}
