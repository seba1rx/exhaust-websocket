<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use Exhaust\App;
use Exhaust\Http\Pipeline;
use Exhaust\Routing\Route;
use Exhaust\Routing\Router;
use Exhaust\Security\CredentialVersion;
use Exhaust\Tenancy\Tenant;
use Exhaust\Testing\InteractsWithHttp;
use ExhaustWebsocket\Access\AccessService;
use ExhaustWebsocket\Call\CallService;
use ExhaustWebsocket\Call\InMemoryCallStore;
use ExhaustWebsocket\Exhaust\CredentialVersionResolver;
use ExhaustWebsocket\Exhaust\Routes;
use ExhaustWebsocket\Exhaust\Services;
use ExhaustWebsocket\Exhaust\Session;
use ExhaustWebsocket\Exhaust\Websocket;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Lease\InMemoryLeaseStore;
use ExhaustWebsocket\Outbox\InMemoryOutbox;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Proxy\ProxyHandler;
use ExhaustWebsocket\Proxy\RpcContext;
use ExhaustWebsocket\Proxy\RpcRegistry;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;
use PHPUnit\Framework\TestCase;

/** Rutas, middlewares y sesión del package dentro de exhaust, sin servidor web ni Centrifugo. */
final class ExhaustIntegrationTest extends TestCase
{
    use InteractsWithHttp;

    private const SECRET = 'secreto-compartido-de-prueba';
    private FakeServer $server;
    private InMemoryLeaseStore $leases;
    private HmacTicketIssuer $tickets;
    private RpcRegistry $rpc;
    /** @var list<string|int|null> */
    private array $tenantSeenByRpc = [];

    protected function setUp(): void
    {
        $app = App::getInstance();
        $app->conf = (object) ['debug' => (object) ['backend' => false], 'exception' => (object) ['show_trace' => false]];
        $app->sessionManager = null;
        $this->server = new FakeServer();
        $this->leases = new InMemoryLeaseStore();
        $this->tickets = new HmacTicketIssuer(str_repeat('k', 32));
        $this->rpc = new RpcRegistry();
        $calls = new InMemoryCallStore();
        Websocket::use(new Services(
            $this->tickets,
            $this->leases,
            $calls,
            $this->server,
            new Publisher($this->server, new InMemoryOutbox()),
            new AccessService($this->leases, $this->server),
            new CallService($this->server, $calls),
            new ProxyHandler($this->tickets, $this->leases, $calls, $this->rpc, 60, static fn (string $t, callable $fn): mixed => Tenant::run($t, $fn)),
            $this->rpc,
            self::SECRET,
        ));
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        Websocket::reset();
        Tenant::clear();
        Tenant::forgetListeners();
        Pipeline::resetAliases();
        $_SESSION = [];
    }

    protected function router(): Router
    {
        $routes = new Route();
        Routes::register($routes, []);
        return new Router($routes->all());
    }

    /** @return array<string, string> */
    private function secret(): array
    {
        return ['X-Proxy-Secret' => self::SECRET];
    }

    private function loginAs(string $tenant, string $user, string $device): bool
    {
        Tenant::set($tenant);
        $_SESSION['sessionadmin'] = ['isUser' => true, 'id_user' => $user];
        return Session::begin($device);
    }

    public function testProxyRoutesRefuseAnyoneWithoutTheSharedSecret(): void
    {
        foreach (['/centrifugo/connect', '/centrifugo/refresh', '/centrifugo/rpc'] as $path) {
            $this->http('POST', $path, [], ['user' => 'globex.carla'])->assertStatus(403);
            $this->http('POST', $path, ['X-Proxy-Secret' => 'adivinado'], ['user' => 'globex.carla'])->assertStatus(403);
        }
    }

    public function testConnectKeepsNumericLookingIdsAsStrings(): void
    {
        $this->loginAs('acme', '42', 'dispositivo-1');
        $ticket = $this->tickets->issue(new Identity('acme', '42'), '12345678', 'dispositivo-1', Session::version() ?? 0);
        $reply = $this->http('POST', '/centrifugo/connect', $this->secret(), ['data' => ['ticket' => $ticket]]);
        $reply->assertStatus(200);
        $body = $reply->json();
        $this->assertSame('acme.42', $body['result']['user']);
        $this->assertSame(['tenant:acme', 'user:acme.42', 'tab:acme.42.12345678'], $body['result']['channels']);
    }

    public function testRpcRunsInTheAuthenticatedTenantAndLeavesNoneBehind(): void
    {
        $this->loginAs('acme', 'ana', 'dispositivo-1');
        $version = Session::version() ?? 0;
        Tenant::clear();
        $this->rpc->register('tenant.who', function (RpcContext $c, array $data): array {
            $this->tenantSeenByRpc[] = Tenant::id();
            return ['tenant' => $c->who->tenant];
        });
        $reply = $this->http('POST', '/centrifugo/rpc', $this->secret(), [
            'user' => 'acme.ana', 'client' => 'c1', 'method' => 'tenant.who', 'meta' => ['ver' => $version, 'tab' => 'tab-12345'], 'data' => ['tenant' => 'globex'],
        ]);
        $reply->assertStatus(200);
        $this->assertSame('acme', $reply->json()['result']['data']['tenant']);
        $this->assertSame(['acme'], $this->tenantSeenByRpc);
        $this->assertFalse(Tenant::has(), 'el tenant del RPC no sobrevive a la petición');
    }

    public function testBeginStoresDeviceAndVersionInTheSessionAndEvictsTheOldDevice(): void
    {
        $this->assertFalse($this->loginAs('acme', 'ana', 'dispositivo-1'));
        $first = Session::version();
        $this->assertSame('dispositivo-1', Session::device());
        $this->assertSame($first, $_SESSION[CredentialVersion::SESSION_KEY]);

        $this->assertTrue($this->loginAs('acme', 'ana', 'dispositivo-2'));
        $this->assertGreaterThan($first, Session::version());
        $this->assertSame([['acme.ana', ProxyHandler::SESSION_REPLACED, 'session_replaced']], $this->server->disconnected);
    }

    public function testEndRaisesTheVersionSoTheOldSessionNoLongerGetsTickets(): void
    {
        $this->loginAs('acme', 'ana', 'dispositivo-1');
        $version = Session::version();
        Session::end();
        $this->assertGreaterThan($version, $this->leases->version(new Identity('acme', 'ana')));
    }

    public function testEndFromAReplacedSessionLeavesTheCurrentDeviceAlone(): void
    {
        $this->loginAs('acme', 'ana', 'dispositivo-1');
        $staleVersion = Session::version();
        $this->leases->claim(new Identity('acme', 'ana'), 'dispositivo-2');
        $current = $this->leases->version(new Identity('acme', 'ana'));

        Session::end();

        $this->assertNotNull($staleVersion);
        $this->assertSame($current, $this->leases->version(new Identity('acme', 'ana')));
    }

    public function testTicketNeedsASession(): void
    {
        $this->http('POST', '/websocket/ticket', [], ['tab' => 'tab-12345'])->assertStatus(401);
    }

    public function testTicketIsIssuedForTheSessionUserAndTheTenantComesFromTheSession(): void
    {
        $this->loginAs('acme', 'ana', 'dispositivo-1');
        $reply = $this->http('POST', '/websocket/ticket', [], ['tab' => 'tab-12345', 'tenant' => 'globex', 'user' => 'otro']);
        $reply->assertStatus(200);
        $claims = $this->tickets->verify($reply->json()['ticket']);
        $this->assertSame('acme.ana', $claims?->who->key());
        $this->assertSame('dispositivo-1', $claims->device);
    }

    public function testTicketRefusesABadTabAndAReplacedDevice(): void
    {
        $this->loginAs('acme', 'ana', 'dispositivo-1');
        $this->http('POST', '/websocket/ticket', [], ['tab' => 'x.y'])->assertStatus(422);
        $this->http('POST', '/websocket/ticket', [], [])->assertStatus(422);

        $this->leases->claim(new Identity('acme', 'ana'), 'otro-dispositivo');
        $this->http('POST', '/websocket/ticket', [], ['tab' => 'tab-12345'])->assertStatus(401);
    }

    public function testCredentialVersionResolverReadsTheVersionOfTheUserInTheirTenant(): void
    {
        $this->leases->claim(new Identity('acme', 'ana'), 'a');
        $this->leases->claim(new Identity('acme', 'ana'), 'b');
        $resolver = new CredentialVersionResolver();
        $this->assertNull($resolver('ana'), 'sin tenant no hay versión: la sesión se cierra');
        Tenant::set('acme');
        $this->assertSame(1, $resolver('ana'));
        Tenant::set('globex');
        $this->assertSame(0, $resolver('ana'));
        $this->assertNull($resolver('a.b'));
    }

    public function testNothingWorksUntilTheAppConfiguresTheServices(): void
    {
        Websocket::reset();
        $this->expectException(\LogicException::class);
        Websocket::services();
    }
}
