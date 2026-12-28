<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Pdo\PdoCallStore;
use ExhaustWebsocket\Pdo\PdoLeaseStore;
use ExhaustWebsocket\Pdo\PdoOutbox;
use ExhaustWebsocket\Pdo\Schema;
use ExhaustWebsocket\Support\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * Contra MySQL/MariaDB real. Sin `EXHAUST_WEBSOCKET_TEST_DB_DSN` se salta: queda "no verificado".
 * Solo una base de pruebas (`exhaust_websocket_test` o `engeen_test`); las tablas llevan el prefijo `wst_`.
 */
final class PdoStoresTest extends TestCase
{
    private \PDO $pdo;
    private const PREFIX = 'wst_';

    protected function setUp(): void
    {
        $dsn = getenv('EXHAUST_WEBSOCKET_TEST_DB_DSN');
        if ($dsn === false || $dsn === '') {
            $this->markTestSkipped('Set EXHAUST_WEBSOCKET_TEST_DB_DSN/_USER/_PASSWORD to run the MySQL tests');
        }
        require_once __DIR__ . '/../../demo/bin/dsn.php';
        if (!in_array(dsnDatabase($dsn), ['exhaust_websocket_test', 'engeen_test'], true)) {
            $this->markTestSkipped('Only the exhaust_websocket_test or engeen_test databases are allowed');
        }
        $this->pdo = new \PDO($dsn, getenv('EXHAUST_WEBSOCKET_TEST_DB_USER') ?: null, getenv('EXHAUST_WEBSOCKET_TEST_DB_PASSWORD') ?: null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        foreach (Schema::drop(self::PREFIX) as $sql) {
            $this->pdo->exec($sql);
        }
        foreach (Schema::create(self::PREFIX) as $sql) {
            $this->pdo->exec($sql);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach (Schema::drop(self::PREFIX) as $sql) {
                $this->pdo->exec($sql);
            }
        }
    }

    public function testLeaseReplacesTheOldDeviceAndKeepsTenantsApart(): void
    {
        $leases = new PdoLeaseStore($this->pdo, self::PREFIX);
        $ana = new Identity('acme', 'ana');
        $first = $leases->claim($ana, 'device-aaaa');
        $same = $leases->claim($ana, 'device-aaaa');
        $second = $leases->claim($ana, 'device-bbbb');
        $other = $leases->claim(new Identity('globex', 'ana'), 'device-cccc');
        $this->assertSame([false, false, true, false], [$first->replaced, $same->replaced, $second->replaced, $other->replaced]);
        $this->assertSame($second->version, $leases->version($ana));
        $this->assertGreaterThan($first->version, $second->version);
        $this->assertSame(0, $other->version);
    }

    public function testReleaseRaisesTheVersionAndFreesTheDevice(): void
    {
        $leases = new PdoLeaseStore($this->pdo, self::PREFIX);
        $ana = new Identity('acme', 'ana');
        $lease = $leases->claim($ana, 'device-aaaa');
        $this->assertGreaterThan($lease->version, $leases->release($ana));
        $this->assertFalse($leases->claim($ana, 'device-bbbb')->replaced);
        $this->assertSame(1, (new PdoLeaseStore($this->pdo, self::PREFIX))->release(new Identity('acme', 'nuevo')));
    }

    public function testCallReplyIsAtomicAndOnlyForTheCalledConnection(): void
    {
        $calls = new PdoCallStore($this->pdo, self::PREFIX);
        $ana = new Identity('acme', 'ana');
        $calls->create('c1', $ana, 'client-1', 100);
        $this->assertFalse($calls->reply('c1', $ana, 'client-2', 'x', 50));
        $this->assertFalse($calls->reply('c1', new Identity('acme', 'beto'), 'client-1', 'x', 50));
        $this->assertNull($calls->result('c1', $ana));
        $this->assertTrue($calls->reply('c1', $ana, 'client-1', ['ok' => 1], 50));
        $this->assertFalse($calls->reply('c1', $ana, 'client-1', 'otra', 50));
        $this->assertSame(['result' => ['ok' => 1]], $calls->result('c1', $ana));
    }

    public function testCallReplyAfterTheDeadlineIsRejectedAndPurgeRemovesIt(): void
    {
        $calls = new PdoCallStore($this->pdo, self::PREFIX);
        $ana = new Identity('acme', 'ana');
        $calls->create('c1', $ana, 'client-1', 100);
        $this->assertFalse($calls->reply('c1', $ana, 'client-1', 'x', 101));
        $calls->purge(200);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . self::PREFIX . 'calls')->fetchColumn());
    }

    public function testAnOutboxMessageAddedInARolledBackTransactionNeverExists(): void
    {
        $outbox = new PdoOutbox($this->pdo, self::PREFIX);
        $this->pdo->beginTransaction();
        $outbox->add('tenant:acme', ['a' => 1], 100);
        $this->pdo->rollBack();
        $this->assertSame([], $outbox->reserve(10, 100, 60));

        $this->pdo->beginTransaction();
        $outbox->add('tenant:acme', ['a' => 2], 100);
        $this->pdo->commit();
        $this->assertCount(1, $outbox->reserve(10, 100, 60));
    }

    public function testOutboxReservesOnceRetriesAndDeletes(): void
    {
        $outbox = new PdoOutbox($this->pdo, self::PREFIX);
        $outbox->add('tenant:acme', ['a' => 1], 100);
        $first = $outbox->reserve(10, 100, 60);
        $this->assertSame([1], array_map(static fn ($m): int => $m->attempts, $first));
        $this->assertSame([], $outbox->reserve(10, 100, 60), 'otro worker no lo ve mientras está reservado');
        $outbox->retryAt($first[0]->id, 130);
        $this->assertSame([], $outbox->reserve(10, 129, 60));
        $again = $outbox->reserve(10, 130, 60);
        $this->assertSame(2, $again[0]->attempts);
        $outbox->done($again[0]->id);
        $this->assertSame([], $outbox->reserve(10, 10_000, 60));
    }

    public function testPublisherEndToEndOverMysql(): void
    {
        $server = new FakeServer();
        $clock = new FixedClock();
        $publisher = new Publisher($server, new PdoOutbox($this->pdo, self::PREFIX), $clock);
        $server->down = true;
        $publisher->publish('tenant:acme', ['a' => 1]);
        $this->assertSame(0, $publisher->flush());
        $server->down = false;
        $clock->advance(5);
        $this->assertSame(1, $publisher->flush());
        $this->assertSame(['tenant:acme', 1], [$server->published[0][0], $server->published[0][1]['a']]);
    }
    public function testReleaseIfOnlyReleasesTheVersionTheSessionRemembers(): void
    {
        $leases = new PdoLeaseStore($this->pdo, self::PREFIX);
        $ana = new Identity('acme', 'ana');
        $old = $leases->claim($ana, 'device-aaaa');
        $current = $leases->claim($ana, 'device-bbbb');

        $this->assertFalse($leases->releaseIf($ana, $old->version), 'una sesión reemplazada no libera la del dispositivo vigente');
        $this->assertSame($current->version, $leases->version($ana));
        $this->assertTrue($leases->releaseIf($ana, $current->version));
        $this->assertGreaterThan($current->version, $leases->version($ana));
    }

    public function testAnotherUserCannotReadACallResult(): void
    {
        $calls = new PdoCallStore($this->pdo, self::PREFIX);
        $ana = new Identity('acme', 'ana');
        $calls->create('c1', $ana, 'client-1', 100);
        $calls->reply('c1', $ana, 'client-1', 'privado', 50);
        $this->assertSame(['result' => 'privado'], $calls->result('c1', $ana));
        $this->assertNull($calls->result('c1', new Identity('globex', 'ana')));
    }

    public function testUsedTicketsAreAcceptedOnceEvenFromTwoConnections(): void
    {
        $used = new \ExhaustWebsocket\Pdo\PdoUsedTickets($this->pdo, self::PREFIX);
        $other = new \ExhaustWebsocket\Pdo\PdoUsedTickets($this->pdo, self::PREFIX);
        $this->assertTrue($used->consume('aaaaaaaaaaaaaaaaaaaaaaaa', 100));
        $this->assertFalse($other->consume('aaaaaaaaaaaaaaaaaaaaaaaa', 100), 'la clave primaria lo hace atómico');
        $this->assertTrue($used->consume('bbbbbbbbbbbbbbbbbbbbbbbb', 200));
        $this->assertSame(1, $used->purge(150));
        $this->assertTrue($used->consume('aaaaaaaaaaaaaaaaaaaaaaaa', 300));
        $this->assertFalse($used->consume('bbbbbbbbbbbbbbbbbbbbbbbb', 200));
    }

    public function testOutboxStatsMatchTheInMemoryQueueAndSeeNoMessageContent(): void
    {
        $outbox = new PdoOutbox($this->pdo, self::PREFIX);
        $memory = new \ExhaustWebsocket\Outbox\InMemoryOutbox();
        $this->assertSame(['pending' => 0, 'due' => 0, 'retrying' => 0, 'overdue_seconds' => 0], $outbox->stats(1000));
        foreach ([$outbox, $memory] as $queue) {
            $queue->add('tenant:acme', ['a' => 1], 900);
            $queue->add('tenant:acme', ['a' => 2], 950);
            $queue->add('tenant:acme', ['a' => 3], 5000);   // aún no toca
            $first = $queue->reserve(1, 1000, 60)[0];        // un intento en curso
            $queue->retryAt($first->id, 1010);                // y vuelve a la cola, ya vencido
        }

        // a las 1030: el de 1010 (con un intento) y el de 950 están vencidos; el de 5000 no; el más viejo espera desde 950
        $expected = ['pending' => 3, 'due' => 2, 'retrying' => 1, 'overdue_seconds' => 80];
        $this->assertSame($expected, $memory->stats(1030), 'referencia en memoria');
        $this->assertSame($expected, $outbox->stats(1030));
    }

    public function testTabRegistryCountsTabsSeenSinceAMoment(): void
    {
        $registry = new \ExhaustWebsocket\Pdo\PdoTabRegistry($this->pdo, self::PREFIX);
        $registry->touch(new Identity('acme', 'ana'), 'tab-1', 'device-aaaa', 100);
        $registry->touch(new Identity('acme', 'ana'), 'tab-2', 'device-aaaa', 200);
        $registry->touch(new Identity('globex', 'ana'), 'tab-1', 'device-bbbb', 300);

        $this->assertSame(3, $registry->count(0));
        $this->assertSame(2, $registry->count(150));
        $this->assertSame(1, $registry->count(300));
        $this->assertSame(0, $registry->count(301));
    }

    public function testTabRegistryKeepsTheLatestSightingPerUserAndTab(): void
    {
        $registry = new \ExhaustWebsocket\Pdo\PdoTabRegistry($this->pdo, self::PREFIX);
        $ana = new Identity('acme', 'ana');
        $this->assertNull($registry->lastActivity());
        $registry->touch($ana, 'tab-1', 'device-aaaa', 100);
        $registry->touch($ana, 'tab-1', 'device-aaaa', 90);
        $registry->touch($ana, 'tab-2', 'device-aaaa', 120);
        $registry->touch(new Identity('globex', 'ana'), 'tab-1', 'device-bbbb', 50);

        $this->assertSame(100, $registry->lastSeen($ana, 'tab-1'), 'una renovación tardía no retrocede la hora');
        $this->assertSame(['tab-1' => 100, 'tab-2' => 120], $registry->tabsOf($ana));
        $this->assertSame(50, $registry->lastSeen(new Identity('globex', 'ana'), 'tab-1'));
        $this->assertSame(120, $registry->lastActivity());

        $this->assertSame(1, $registry->purge(60));
        $registry->forget($ana, 'tab-1');
        $this->assertSame(['tab-2' => 120], $registry->tabsOf($ana));
    }
}
