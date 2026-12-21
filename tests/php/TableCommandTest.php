<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use Exhaust\Console\Kernel;
use Exhaust\DB\Migrations\MigrationRunner;
use ExhaustWebsocket\Exhaust\TableCommand;
use ExhaustWebsocket\Pdo\Schema;
use Illuminate\Database\MySqlConnection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/** `websocket:table`: el archivo que genera, y que el `MigrationRunner` de exhaust lo aplica y lo revierte en MySQL. */
final class TableCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/wstable-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*.php') ?: []);
        is_dir($this->dir) && rmdir($this->dir);
    }

    public function testItWritesAMigrationWithTheChosenPrefix(): void
    {
        $out = new BufferedOutput();
        $code = (new Kernel())->add(new TableCommand())->run(['console', 'websocket:table', "--path={$this->dir}", '--prefix=app_ws_'], $out);

        $this->assertSame(0, $code);
        $files = glob($this->dir . '/*_create_websocket_tables.php');
        $this->assertCount(1, $files);
        $this->assertStringContainsString("Schema::create('app_ws_')", (string) file_get_contents($files[0]));
        $this->assertStringContainsString("Schema::drop('app_ws_')", (string) file_get_contents($files[0]));
        $this->assertSame(0, (int) shell_exec('php -l ' . escapeshellarg($files[0]) . ' >/dev/null 2>&1; echo $?'));
    }

    public function testItRefusesAPrefixThatCouldInjectCode(): void
    {
        foreach (["x'; system('id'); //", 'Ws_', '1ws', 'a b', str_repeat('a', 40)] as $prefix) {
            $out = new BufferedOutput();
            $code = (new Kernel())->add(new TableCommand())->run(['console', 'websocket:table', "--path={$this->dir}", "--prefix={$prefix}"], $out);
            $this->assertNotSame(0, $code, $prefix);
        }
        $this->assertSame([], glob($this->dir . '/*.php') ?: []);
    }

    public function testTheGeneratedMigrationCreatesAndDropsTheTablesInMySql(): void
    {
        $dsn = getenv('EXHAUST_WEBSOCKET_TEST_DB_DSN');
        if ($dsn === false || $dsn === '') {
            $this->markTestSkipped('Set EXHAUST_WEBSOCKET_TEST_DB_DSN/_USER/_PASSWORD to run the MySQL tests');
        }
        require_once __DIR__ . '/../../demo/bin/dsn.php';
        $database = dsnDatabase($dsn);
        if (!in_array($database, ['exhaust_websocket_test', 'engeen_test'], true)) {
            $this->markTestSkipped('Only the exhaust_websocket_test or engeen_test databases are allowed');
        }
        $pdo = new \PDO($dsn, getenv('EXHAUST_WEBSOCKET_TEST_DB_USER') ?: null, getenv('EXHAUST_WEBSOCKET_TEST_DB_PASSWORD') ?: null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $tables = ['leases', 'calls', 'outbox', 'tabs', 'used_tickets'];
        $clean = static function () use ($pdo): void {
            foreach (Schema::drop('wsm_') as $sql) {
                $pdo->exec($sql);
            }
            $pdo->exec('DROP TABLE IF EXISTS wsm_migrations');
        };
        $exists = static fn (string $t): bool => $pdo->query("SHOW TABLES LIKE 'wsm\\_{$t}'")->fetchColumn() !== false;
        $clean();

        try {
            (new Kernel())->add(new TableCommand())->run(['console', 'websocket:table', "--path={$this->dir}", '--prefix=wsm_'], new BufferedOutput());
            $runner = new MigrationRunner($this->dir, new MySqlConnection($pdo, $database), 'wsm_migrations');

            $this->assertCount(1, $runner->migrate());
            foreach ($tables as $t) {
                $this->assertTrue($exists($t), "falta wsm_{$t}");
            }
            $this->assertCount(1, $runner->rollback());
            foreach ($tables as $t) {
                $this->assertFalse($exists($t), "quedó wsm_{$t}");
            }
        } finally {
            $clean();
        }
    }
}
