<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Exhaust\Services;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Pdo\Schema;
use ExhaustWebsocket\Proxy\ProxyHandler;
use PHPUnit\Framework\TestCase;

final class LazyConnectionTest extends TestCase
{
    private int $opened = 0;

    /** @return array<string, mixed> */
    private function config(): array
    {
        return ['centrifugo_url' => 'http://127.0.0.1:1', 'api_key' => str_repeat('a', 24), 'ticket_key' => str_repeat('k', 32), 'proxy_secret' => str_repeat('p', 24)];
    }

    private function services(): Services
    {
        return Services::create($this->config(), function (): \PDO {
            $this->opened++;
            throw new \RuntimeException('base abierta');
        });
    }

    public function testAForgedTicketIsRejectedWithoutOpeningTheDatabase(): void
    {
        $proxy = $this->services()->proxy;
        foreach ([[], ['data' => ['ticket' => 'x.y']], ['data' => ['ticket' => str_repeat('a', 40) . '.' . str_repeat('0', 64)]]] as $body) {
            $this->assertSame(ProxyHandler::SESSION_REPLACED, $proxy->handle('connect', $body)['disconnect']['code']);
        }
        $this->assertSame(0, $this->opened);
    }

    public function testASignedTicketOpensTheConnectionOnlyWhenTheStoreIsNeeded(): void
    {
        $services = $this->services();
        $ticket = $services->tickets->issue(new Identity('acme', 'ana'), 'tab-12345', 'dev-12345', 1);
        try {
            $services->proxy->handle('connect', ['data' => ['ticket' => $ticket]]);
            $this->fail('Expected the connection to be opened');
        } catch (\RuntimeException $e) {
            $this->assertSame('base abierta', $e->getMessage());
        }
        $this->assertSame(1, $this->opened);
    }

    public function testAnInvalidTablePrefixIsRefusedEverywhere(): void
    {
        foreach (['', 'WS_', '1ws_', 'ws-', 'ws_; DROP TABLE x', "ws_\n", str_repeat('a', 32)] as $bad) {
            foreach ([
                static fn () => Schema::create($bad),
                static fn () => Schema::drop($bad),
                fn () => Services::create(['table_prefix' => $bad] + $this->config(), static fn (): \PDO => throw new \LogicException()),
                static fn () => new \ExhaustWebsocket\Pdo\PdoOutbox(static fn (): \PDO => throw new \LogicException(), $bad),
                static fn () => new \ExhaustWebsocket\Pdo\PdoCallStore(static fn (): \PDO => throw new \LogicException(), $bad),
                static fn () => new \ExhaustWebsocket\Pdo\PdoLeaseStore(static fn (): \PDO => throw new \LogicException(), $bad),
                static fn () => new \ExhaustWebsocket\Pdo\PdoTabRegistry(static fn (): \PDO => throw new \LogicException(), $bad),
                static fn () => new \ExhaustWebsocket\Pdo\PdoUsedTickets(static fn (): \PDO => throw new \LogicException(), $bad),
            ] as $call) {
                try {
                    $call();
                    $this->fail("se aceptó el prefijo «{$bad}»");
                } catch (\InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
        $this->assertCount(5, Schema::drop('wst_'));
    }
}
