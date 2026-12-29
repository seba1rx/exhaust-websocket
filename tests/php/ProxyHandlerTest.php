<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Call\InMemoryCallStore;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Lease\InMemoryLeaseStore;
use ExhaustWebsocket\Proxy\ProxyHandler;
use ExhaustWebsocket\Proxy\RpcContext;
use ExhaustWebsocket\Proxy\RpcRegistry;
use ExhaustWebsocket\Support\FixedClock;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;
use PHPUnit\Framework\TestCase;

final class ProxyHandlerTest extends TestCase
{
    private FixedClock $clock;
    private HmacTicketIssuer $tickets;
    private InMemoryLeaseStore $leases;
    private InMemoryCallStore $calls;
    private RpcRegistry $rpc;
    private ProxyHandler $proxy;
    /** @var list<string> */
    private array $tenantsRun = [];
    private Identity $ana;

    protected function setUp(): void
    {
        $this->clock = new FixedClock();
        $this->tickets = new HmacTicketIssuer(str_repeat('k', 32), 30, $this->clock);
        $this->leases = new InMemoryLeaseStore();
        $this->calls = new InMemoryCallStore();
        $this->rpc = new RpcRegistry();
        $this->ana = new Identity('acme', 'ana');
        $this->proxy = new ProxyHandler(
            $this->tickets,
            $this->leases,
            $this->calls,
            $this->rpc,
            60,
            function (string $tenant, callable $fn): mixed {
                $this->tenantsRun[] = $tenant;
                return $fn();
            },
            $this->clock,
        );
    }

    /** @return array<string, mixed> */
    private function connect(Identity $who, int $version): array
    {
        $ticket = $this->tickets->issue($who, 'tab-12345', 'dev-12345', $version);
        return $this->proxy->handle('connect', ['data' => ['ticket' => $ticket]]) ?? [];
    }

    public function testConnectAssignsChannelsFromTheTicketAndNeverFromTheBody(): void
    {
        $lease = $this->leases->claim($this->ana, 'dev-12345');
        $ticket = $this->tickets->issue($this->ana, 'tab-12345', 'dev-12345', $lease->version);
        $reply = $this->proxy->handle('connect', ['data' => ['ticket' => $ticket, 'channels' => ['tenant:globex'], 'tenant' => 'globex']]);
        $this->assertSame('acme.ana', $reply['result']['user']);
        $this->assertSame(['tenant:acme', 'user:acme.ana', 'tab:acme.ana.tab-12345'], $reply['result']['channels']);
        $this->assertSame($this->clock->now() + 60, $reply['result']['expire_at']);
    }

    public function testConnectWithoutAValidTicketDisconnectsForGood(): void
    {
        foreach ([[], ['data' => []], ['data' => ['ticket' => 'x.y']], ['data' => ['ticket' => ['array']]]] as $body) {
            $this->assertSame(ProxyHandler::SESSION_REPLACED, $this->proxy->handle('connect', $body)['disconnect']['code']);
        }
    }

    public function testConnectWithAReplacedCredentialDisconnectsEvenWithAFreshTicket(): void
    {
        $old = $this->leases->claim($this->ana, 'dev-aaaaaa');
        $this->leases->claim($this->ana, 'dev-bbbbbb');
        $this->assertArrayHasKey('disconnect', $this->connect($this->ana, $old->version));
    }

    public function testRefreshExpiresAConnectionWhoseVersionIsStale(): void
    {
        $lease = $this->leases->claim($this->ana, 'dev-aaaaaa');
        $body = ['user' => 'acme.ana', 'meta' => ['ver' => $lease->version]];
        $this->assertArrayHasKey('expire_at', $this->proxy->handle('refresh', $body)['result']);
        $this->leases->claim($this->ana, 'dev-bbbbbb');
        $this->assertSame(['expired' => true], $this->proxy->handle('refresh', $body)['result']);
    }

    public function testRpcRunsInsideTheTenantOfTheAuthenticatedConnection(): void
    {
        $lease = $this->leases->claim($this->ana, 'dev-aaaaaa');
        $this->rpc->register('whoami', static fn (RpcContext $c, array $data): array => ['tenant' => $c->who->tenant, 'asked' => $data['tenant'] ?? null]);
        $reply = $this->proxy->handle('rpc', [
            'user' => 'acme.ana', 'client' => 'c1', 'method' => 'whoami',
            'meta' => ['ver' => $lease->version, 'tab' => 'tab-12345'], 'data' => ['tenant' => 'globex'],
        ]);
        $this->assertSame(['tenant' => 'acme', 'asked' => 'globex'], $reply['result']['data']);
        $this->assertSame(['acme'], $this->tenantsRun);
    }

    public function testUnregisteredMethodsAreNotFound(): void
    {
        $lease = $this->leases->claim($this->ana, 'dev-aaaaaa');
        $reply = $this->proxy->handle('rpc', ['user' => 'acme.ana', 'method' => 'exec', 'meta' => ['ver' => $lease->version]]);
        $this->assertSame(404, $reply['error']['code']);
    }

    public function testRpcFromAReplacedConnectionDisconnects(): void
    {
        $old = $this->leases->claim($this->ana, 'dev-aaaaaa');
        $this->leases->claim($this->ana, 'dev-bbbbbb');
        $this->rpc->register('x', static fn (): string => 'no debería ejecutarse');
        $reply = $this->proxy->handle('rpc', ['user' => 'acme.ana', 'method' => 'x', 'meta' => ['ver' => $old->version]]);
        $this->assertArrayHasKey('disconnect', $reply);
    }

    public function testAFailingHandlerAnswers500WithoutLeakingTheException(): void
    {
        $lease = $this->leases->claim($this->ana, 'dev-aaaaaa');
        $this->rpc->register('boom', static function (): never {
            throw new \RuntimeException('secreto-interno');
        });
        $reply = $this->proxy->handle('rpc', ['user' => 'acme.ana', 'method' => 'boom', 'meta' => ['ver' => $lease->version]]);
        $this->assertSame(500, $reply['error']['code']);
        $this->assertStringNotContainsString('secreto-interno', json_encode($reply));
    }

    public function testCallReplyIsAcceptedOnceFromTheCalledConnectionOnly(): void
    {
        $lease = $this->leases->claim($this->ana, 'dev-aaaaaa');
        $this->calls->create('call-1', $this->ana, 'client-1', $this->clock->now() + 5);
        $reply = static fn (string $client, mixed $result = 'ok'): array => [
            'user' => 'acme.ana', 'client' => $client, 'method' => 'call.reply',
            'meta' => ['ver' => $lease->version], 'data' => ['id' => 'call-1', 'result' => $result],
        ];
        $this->assertSame(403, $this->proxy->handle('rpc', $reply('client-2'))['error']['code']);
        $this->assertTrue($this->proxy->handle('rpc', $reply('client-1', ['x' => 1]))['result']['data']['ok']);
        $this->assertSame(403, $this->proxy->handle('rpc', $reply('client-1'))['error']['code']);
        $this->assertSame(['result' => ['x' => 1]], $this->calls->result('call-1', $this->ana));
    }

    public function testCallReplyAfterTheDeadlineIsRejected(): void
    {
        $lease = $this->leases->claim($this->ana, 'dev-aaaaaa');
        $this->calls->create('call-1', $this->ana, 'client-1', $this->clock->now() + 5);
        $this->clock->advance(6);
        $reply = $this->proxy->handle('rpc', [
            'user' => 'acme.ana', 'client' => 'client-1', 'method' => 'call.reply',
            'meta' => ['ver' => $lease->version], 'data' => ['id' => 'call-1', 'result' => 'tarde'],
        ]);
        $this->assertSame(403, $reply['error']['code']);
    }

    public function testAnotherUserCannotAnswerSomeoneElsesCall(): void
    {
        $beto = new Identity('acme', 'beto');
        $lease = $this->leases->claim($beto, 'dev-aaaaaa');
        $this->calls->create('call-1', $this->ana, 'client-1', $this->clock->now() + 5);
        $reply = $this->proxy->handle('rpc', [
            'user' => 'acme.beto', 'client' => 'client-1', 'method' => 'call.reply',
            'meta' => ['ver' => $lease->version], 'data' => ['id' => 'call-1', 'result' => 'x'],
        ]);
        $this->assertSame(403, $reply['error']['code']);
    }

    public function testEveryActionRunsWithTheTenantOfTheVerifiedIdentity(): void
    {
        $lease = $this->leases->claim($this->ana, 'dev-12345');
        $connect = $this->connect($this->ana, $lease->version);
        $meta = $connect['result']['meta'];
        $this->rpc->register('noop', static fn (): array => []);
        $this->tenantsRun = [];

        $this->proxy->handle('refresh', ['user' => 'acme.ana', 'meta' => $meta]);
        $this->proxy->handle('rpc', ['user' => 'acme.ana', 'client' => 'c', 'method' => 'call.reply', 'meta' => $meta, 'data' => ['id' => 'x']]);
        $this->proxy->handle('rpc', ['user' => 'acme.ana', 'client' => 'c', 'method' => 'noop', 'meta' => $meta, 'data' => []]);
        // sin identidad válida no se entra a ningún tenant
        $this->proxy->handle('refresh', ['user' => 'sin-formato', 'meta' => $meta]);
        $this->proxy->handle('connect', ['data' => ['ticket' => 'x.y']]);

        $this->assertSame(['acme', 'acme', 'acme'], $this->tenantsRun);
    }
    public function testConnectAndRefreshRecordTheTabAsSeen(): void
    {
        $registry = new \ExhaustWebsocket\Tabs\InMemoryTabRegistry();
        $proxy = new ProxyHandler($this->tickets, $this->leases, $this->calls, $this->rpc, 60, null, $this->clock, tabs: $registry);
        $lease = $this->leases->claim($this->ana, 'dev-12345');
        $ticket = $this->tickets->issue($this->ana, 'tab-12345', 'dev-12345', $lease->version);

        $connect = $proxy->handle('connect', ['data' => ['ticket' => $ticket]]);
        $this->assertSame($this->clock->now(), $registry->lastSeen($this->ana, 'tab-12345'));

        $this->clock->advance(60);
        $proxy->handle('refresh', ['user' => 'acme.ana', 'meta' => $connect['result']['meta']]);
        $this->assertSame($this->clock->now(), $registry->lastSeen($this->ana, 'tab-12345'));
    }

    public function testRefreshIgnoresATabOrDeviceIdThatIsNotValid(): void
    {
        $registry = new \ExhaustWebsocket\Tabs\InMemoryTabRegistry();
        $proxy = new ProxyHandler($this->tickets, $this->leases, $this->calls, $this->rpc, 60, null, $this->clock, tabs: $registry);
        $lease = $this->leases->claim($this->ana, 'dev-12345');
        $proxy->handle('refresh', ['user' => 'acme.ana', 'meta' => ['ver' => $lease->version, 'tab' => str_repeat('a', 80), 'device' => 'dev-12345']]);
        $this->assertSame([], $registry->tabsOf($this->ana));
    }

    public function testAFailingTabRegistryDoesNotBreakRefresh(): void
    {
        $registry = new class () implements \ExhaustWebsocket\Tabs\TabRegistry {
            public function touch(Identity $who, string $tab, string $device, int $now): void
            {
                throw new \RuntimeException('db caída');
            }
            public function lastSeen(Identity $who, string $tab): ?int
            {
                return null;
            }
            public function tabsOf(Identity $who): array
            {
                return [];
            }
            public function lastActivity(): ?int
            {
                return null;
            }
            public function forget(Identity $who, string $tab): void
            {
            }
            public function purge(int $before): int
            {
                return 0;
            }
            public function count(int $since): int
            {
                return 0;
            }
        };
        $proxy = new ProxyHandler($this->tickets, $this->leases, $this->calls, $this->rpc, 60, null, $this->clock, tabs: $registry);
        $lease = $this->leases->claim($this->ana, 'dev-12345');
        $out = $proxy->handle('refresh', ['user' => 'acme.ana', 'meta' => ['ver' => $lease->version, 'tab' => 'tab-12345', 'device' => 'dev-12345']]);
        $this->assertArrayHasKey('expire_at', $out['result']);
    }

    public function testAStaleConnectionIsNotRecordedAsSeen(): void
    {
        $registry = new \ExhaustWebsocket\Tabs\InMemoryTabRegistry();
        $proxy = new ProxyHandler($this->tickets, $this->leases, $this->calls, $this->rpc, 60, null, $this->clock, tabs: $registry);
        $old = $this->leases->claim($this->ana, 'dev-aaaaaa');
        $this->leases->claim($this->ana, 'dev-bbbbbb');
        $proxy->handle('connect', ['data' => ['ticket' => $this->tickets->issue($this->ana, 'tab-12345', 'dev-aaaaaa', $old->version)]]);
        $proxy->handle('refresh', ['user' => 'acme.ana', 'meta' => ['ver' => $old->version, 'tab' => 'tab-12345', 'device' => 'dev-aaaaaa']]);
        $this->assertNull($registry->lastSeen($this->ana, 'tab-12345'));
    }

    public function testUnknownActionsReturnNull(): void
    {
        $this->assertNull($this->proxy->handle('subscribe', []));
    }
}
