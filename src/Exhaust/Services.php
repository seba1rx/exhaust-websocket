<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Tenancy\Tenant;
use ExhaustWebsocket\Access\AccessService;
use ExhaustWebsocket\Call\CallService;
use ExhaustWebsocket\Contracts\CallStore;
use ExhaustWebsocket\Contracts\LeaseStore;
use ExhaustWebsocket\Contracts\Server;
use ExhaustWebsocket\Contracts\TicketIssuer;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Pdo\PdoCallStore;
use ExhaustWebsocket\Pdo\PdoLeaseStore;
use ExhaustWebsocket\Pdo\PdoOutbox;
use ExhaustWebsocket\Proxy\ProxyHandler;
use ExhaustWebsocket\Proxy\RpcRegistry;
use ExhaustWebsocket\Server\CentrifugoServer;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** Todo lo que el package necesita dentro de una app exhaust, ya armado. Se registra con `Websocket::use()`. */
final readonly class Services
{
    /**
     * @param TicketIssuer $tickets Emisor y verificador de tickets.
     * @param LeaseStore $leases Reserva de credencial.
     * @param CallStore $calls Llamadas pendientes.
     * @param Server $server Cliente de Centrifugo.
     * @param Publisher $publisher Publicación con cola y reintento.
     * @param AccessService $access Regla de un dispositivo.
     * @param CallService $callService Llamada del servidor al navegador.
     * @param ProxyHandler $proxy Lógica de connect, refresh y rpc.
     * @param RpcRegistry $rpc Métodos que el navegador puede invocar.
     * @param string $proxySecret Secreto que Centrifugo envía a las rutas proxy.
     */
    public function __construct(
        public TicketIssuer $tickets,
        public LeaseStore $leases,
        public CallStore $calls,
        public Server $server,
        public Publisher $publisher,
        public AccessService $access,
        public CallService $callService,
        public ProxyHandler $proxy,
        public RpcRegistry $rpc,
        #[\SensitiveParameter] public string $proxySecret,
    ) {
    }

    /**
     * Arma los servicios con MySQL/MariaDB como almacén y `Tenant::run` para fijar el tenant en cada RPC.
     *
     * @param array{centrifugo_url: string, api_key: string, ticket_key: string, proxy_secret: string, ticket_ttl?: int, refresh_seconds?: int, call_ttl?: int, table_prefix?: string} $config
     * @param \PDO $pdo Conexión de la app (la misma de sus transacciones: el outbox es transaccional).
     * @param RpcRegistry|null $rpc Métodos RPC; vacío por defecto.
     * @param LoggerInterface $logger Registro.
     * @return self
     */
    public static function create(array $config, \PDO $pdo, ?RpcRegistry $rpc = null, LoggerInterface $logger = new NullLogger()): self
    {
        $prefix = $config['table_prefix'] ?? 'ws_';
        $rpc ??= new RpcRegistry();
        $tickets = new HmacTicketIssuer($config['ticket_key'], $config['ticket_ttl'] ?? 30);
        $leases = new PdoLeaseStore($pdo, $prefix);
        $calls = new PdoCallStore($pdo, $prefix);
        $server = new CentrifugoServer($config['centrifugo_url'], $config['api_key']);
        $callTtl = $config['call_ttl'] ?? 5;

        return new self(
            $tickets,
            $leases,
            $calls,
            $server,
            new Publisher($server, new PdoOutbox($pdo, $prefix), logger: $logger),
            new AccessService($leases, $server, $logger),
            new CallService($server, $calls, $callTtl),
            new ProxyHandler($tickets, $leases, $calls, $rpc, $config['refresh_seconds'] ?? 60, static fn (string $tenant, callable $fn): mixed => Tenant::run($tenant, $fn), logger: $logger),
            $rpc,
            $config['proxy_secret'],
        );
    }
}
