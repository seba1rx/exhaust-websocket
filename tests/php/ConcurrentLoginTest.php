<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Pdo\PdoLeaseStore;
use ExhaustWebsocket\Pdo\Schema;
use PHPUnit\Framework\TestCase;

/**
 * Varios logins del mismo usuario a la vez, cada uno en un proceso PHP con su propia conexión a MySQL.
 * Sin `EXHAUST_WEBSOCKET_TEST_DB_DSN` se salta: queda "no verificado".
 */
final class ConcurrentLoginTest extends TestCase
{
    private \PDO $pdo;
    private const PREFIX = 'wsc_';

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

    public function testSimultaneousLoginsFromDifferentDevicesLeaveExactlyOneWinner(): void
    {
        $devices = ['device-aaaa', 'device-bbbb', 'device-cccc', 'device-dddd', 'device-eeee', 'device-ffff'];
        $leases = $this->race('acme', 'ana', $devices);

        $versions = array_column($leases, 'version');
        sort($versions);
        $this->assertSame(range(0, count($devices) - 1), $versions, 'cada login obtiene una versión distinta, sin huecos ni repetidas');
        $this->assertCount(1, array_filter($leases, static fn (array $l): bool => !$l['replaced']), 'solo el primero en entrar no reemplaza a nadie');

        $winner = array_search(count($devices) - 1, array_column($leases, 'version'), true);
        $row = $this->row(new Identity('acme', 'ana'));
        $this->assertSame(count($devices) - 1, $row['version']);
        $this->assertSame($devices[$winner], $row['device'], 'el dispositivo vigente es el del último login en serializarse');
        $this->assertSame($row['version'], (new PdoLeaseStore($this->pdo, self::PREFIX))->version(new Identity('acme', 'ana')));
    }

    public function testSimultaneousLoginsFromTheSameDeviceDoNotInvalidateEachOther(): void
    {
        $leases = $this->race('acme', 'ana', array_fill(0, 6, 'device-aaaa'));

        $this->assertSame([0], array_values(array_unique(array_column($leases, 'version'))));
        $this->assertSame([], array_filter($leases, static fn (array $l): bool => $l['replaced']));
        $this->assertSame(0, $this->row(new Identity('acme', 'ana'))['version']);
    }

    public function testSimultaneousLoginsOfDifferentUsersAndTenantsStayApart(): void
    {
        $start = (int) (microtime(true) * 1_000_000) + 1_500_000;
        $jobs = [['acme', 'ana', 'device-aaaa'], ['acme', 'ana', 'device-bbbb'], ['globex', 'ana', 'device-cccc'], ['acme', 'bruno', 'device-dddd']];
        $results = $this->spawn(array_map(static fn (array $j): array => [...$j, $start], $jobs));

        $this->assertSame(1, $this->row(new Identity('acme', 'ana'))['version']);
        $this->assertSame(0, $this->row(new Identity('globex', 'ana'))['version']);
        $this->assertSame(0, $this->row(new Identity('acme', 'bruno'))['version']);
        $this->assertFalse($results[2]['replaced']);
        $this->assertFalse($results[3]['replaced']);
    }

    /**
     * @param list<string> $devices Un proceso por cada uno.
     * @return list<array{version:int,replaced:bool}>
     */
    private function race(string $tenant, string $user, array $devices): array
    {
        $start = (int) (microtime(true) * 1_000_000) + 1_500_000;
        return $this->spawn(array_map(static fn (string $d): array => [$tenant, $user, $d, $start], $devices));
    }

    /**
     * Lanza todos los procesos a la vez y espera sus respuestas.
     *
     * @param list<array{0:string,1:string,2:string,3:int}> $jobs tenant, usuario, dispositivo, hora de salida.
     * @return list<array{version:int,replaced:bool}>
     */
    private function spawn(array $jobs): array
    {
        $procs = [];
        foreach ($jobs as $i => [$tenant, $user, $device, $start]) {
            $cmd = [PHP_BINARY, __DIR__ . '/lease_worker.php', self::PREFIX, $tenant, $user, $device, (string) $start];
            $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($procs[$i]);
            $procs[$i] = [$procs[$i], $pipes];
        }
        $out = [];
        foreach ($procs as $i => [$proc, $pipes]) {
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($proc), "worker {$i} falló: {$stderr}");
            $out[$i] = json_decode(trim($stdout), true, 8, JSON_THROW_ON_ERROR);
        }
        return $out;
    }

    /** @return array{version:int,device:?string} */
    private function row(Identity $who): array
    {
        $select = $this->pdo->prepare('SELECT version, device FROM ' . self::PREFIX . 'leases WHERE user_key = ?');
        $select->execute([$who->key()]);
        $row = $select->fetch(\PDO::FETCH_ASSOC);
        return ['version' => (int) $row['version'], 'device' => $row['device']];
    }
}
