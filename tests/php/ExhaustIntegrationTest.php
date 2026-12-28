<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use Exhaust\App;
use Exhaust\Cache\ArrayCache;
use Exhaust\Cache\Cache;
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
    /** @var array<string, array{0: int, 1: int}|null> Límites que usa `router()`. */
    private array $limits = [];
    /** @var list<string> Middlewares del ticket que usa `router()`. */
    private array $ticketMiddleware = [];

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
        Cache::use(new ArrayCache());
    }

    protected function tearDown(): void
    {
        Cache::use(null);
        Websocket::reset();
        Tenant::clear();
        Tenant::forgetListeners();
        Pipeline::resetAliases();
        $_SESSION = [];
    }

    protected function router(): Router
    {
        $routes = new Route();
        Routes::register($routes, $this->ticketMiddleware, $this->limits);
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

    public function testTicketsAreLimitedPerUserAndOneUserDoesNotSpendAnothersBudget(): void
    {
        $this->loginAs('acme', 'ana', 'dispositivo-1');
        for ($i = 0; $i < 60; $i++) {
            $this->http('POST', '/websocket/ticket', [], ['tab' => 'tab-12345'])->assertStatus(200);
        }
        $over = $this->http('POST', '/websocket/ticket', [], ['tab' => 'tab-12345']);
        $over->assertStatus(429);
        $this->assertNotEmpty($over->header('Retry-After'));

        // otro usuario, aunque comparta la IP (aquí no hay IP: todos son iguales para un límite por IP), sigue entrando
        $this->loginAs('acme', 'beto', 'dispositivo-2');
        $this->http('POST', '/websocket/ticket', [], ['tab' => 'tab-12345'])->assertStatus(200);
        // y el mismo id de usuario en otro tenant es otro balde
        $this->loginAs('globex', 'ana', 'dispositivo-3');
        $this->http('POST', '/websocket/ticket', [], ['tab' => 'tab-12345'])->assertStatus(200);
    }

    public function testARequestTheAuthenticationRefusesDoesNotSpendTheUsersTicketBudget(): void
    {
        $this->ticketMiddleware = ['credentials:ExhaustWebsocket\Exhaust\CredentialVersionResolver'];   // como en una app real
        $this->loginAs('acme', 'ana', 'dispositivo-1');
        $this->leases->claim(new Identity('acme', 'ana'), 'otro-dispositivo');   // esta sesión quedó reemplazada
        for ($i = 0; $i < 100; $i++) {
            $this->http('POST', '/websocket/ticket', [], ['tab' => 'tab-12345'])->assertStatus(401);
        }
        $this->loginAs('acme', 'ana', 'dispositivo-1');
        $this->http('POST', '/websocket/ticket', [], ['tab' => 'tab-12345'])->assertStatus(200);
    }

    public function testInvalidTicketRequestsOfALoggedInUserDoCountAgainstTheirBudget(): void
    {
        $this->loginAs('acme', 'ana', 'dispositivo-1');
        for ($i = 0; $i < 60; $i++) {
            $this->http('POST', '/websocket/ticket', [], ['tab' => 'x.y'])->assertStatus(422);
        }
        $this->http('POST', '/websocket/ticket', [], ['tab' => 'x.y'])->assertStatus(429);
    }
    public function testRpcIsLimitedPerVerifiedUserWithATemporaryProxyError(): void
    {
        $this->loginAs('acme', 'ana', 'dispositivo-1');
        $version = Session::version() ?? 0;
        $body = ['user' => 'acme.ana', 'method' => 'tenant.data', 'data' => [], 'client' => 'c1', 'meta' => ['ver' => $version, 'tab' => 'tab-12345']];
        $this->rpc->register('tenant.data', static fn (RpcContext $c, array $d): array => ['ok' => true]);

        for ($i = 0; $i < 120; $i++) {
            $this->assertSame(['data' => ['ok' => true]], $this->http('POST', '/centrifugo/rpc', $this->secret(), $body)->json()['result']);
        }
        $limited = $this->http('POST', '/centrifugo/rpc', $this->secret(), $body);
        $limited->assertStatus(200);
        $this->assertSame(['code' => 429, 'message' => 'rate_limited', 'temporary' => true], $limited->json()['error']);

        $other = ['user' => 'acme.beto'] + $body;
        $this->assertArrayHasKey('result', $this->http('POST', '/centrifugo/rpc', $this->secret(), $other)->json(), 'otro usuario no queda limitado');
        // refresh no se limita: Centrifugo desconectaría al cliente si recibiera un error
        for ($i = 0; $i < 300; $i++) {
            $refresh = $this->http('POST', '/centrifugo/refresh', $this->secret(), ['user' => 'acme.ana', 'meta' => ['ver' => $version]]);
            $this->assertArrayHasKey('result', $refresh->json());
        }
    }

    public function testRequestsWithoutTheSharedSecretNeverSpendAUsersBudget(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->http('POST', '/centrifugo/rpc', [], ['user' => 'acme.ana', 'method' => 'x'])->assertStatus(403);
        }
        $this->loginAs('acme', 'ana', 'dispositivo-1');
        $reply = $this->http('POST', '/centrifugo/rpc', $this->secret(), ['user' => 'acme.ana', 'method' => 'nada', 'meta' => ['ver' => Session::version() ?? 0]]);
        $this->assertSame('method_not_found', $reply->json()['error']['message']);
    }

    public function testLimitsCanBeChangedOrSwitchedOffPerRoute(): void
    {
        $this->limits = ['ticket' => [2, 60], 'rpc' => null];
        $this->loginAs('acme', 'ana', 'dispositivo-1');

        $this->http('POST', '/websocket/ticket', [], ['tab' => 'tab-12345'])->assertStatus(200);
        $this->http('POST', '/websocket/ticket', [], ['tab' => 'tab-12345'])->assertStatus(200);
        $this->http('POST', '/websocket/ticket', [], ['tab' => 'tab-12345'])->assertStatus(429);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badLimits(): array
    {
        return [
            'ruta desconocida' => [['connect' => [1, 1]]],
            'refresh ya no se limita' => [['refresh' => [1, 1]]],
            'máximo cero' => [['ticket' => [0, 60]]],
            'sin ventana' => [['ticket' => [60]]],
            'texto' => [['rpc' => ['60', '60']]],
            'no es una lista' => [['rpc' => 60]],
        ];
    }

    /**
     * @param array<string, mixed> $limits
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badLimits')]
    public function testBadLimitsFailWhenTheRoutesAreRegisteredNotOnEveryRequest(array $limits): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Routes::register(new Route(), [], $limits);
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
