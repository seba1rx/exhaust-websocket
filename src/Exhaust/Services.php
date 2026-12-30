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
use ExhaustWebsocket\Maintenance\Housekeeping;
use ExhaustWebsocket\Maintenance\Metrics;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Pdo\PdoCallStore;
use ExhaustWebsocket\Pdo\Schema;
use ExhaustWebsocket\Pdo\PdoLeaseStore;
use ExhaustWebsocket\Pdo\PdoOutbox;
use ExhaustWebsocket\Proxy\ProxyHandler;
use ExhaustWebsocket\Proxy\RpcRegistry;
use ExhaustWebsocket\Pdo\PdoTabRegistry;
use ExhaustWebsocket\Pdo\PdoUsedTickets;
use ExhaustWebsocket\Server\CentrifugoServer;
use ExhaustWebsocket\Tabs\TabLiveness;
use ExhaustWebsocket\Tabs\TabReaper;
use ExhaustWebsocket\Tabs\TabRegistry;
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
     * @param TabRegistry|null $tabs Registro de tabs («visto por última vez»).
     * @param TabLiveness|null $liveness Estado de cada tab según el registro.
     * @param TabReaper|null $reaper Limpia los tabs del gestor de la app que el websocket sabe vencidos.
     * @param Housekeeping|null $housekeeping Tareas periódicas (outbox, llamadas vencidas, tabs viejos).
     * @param Metrics|null $metrics Métricas agregadas (formato Prometheus).
     * @param (\Closure(): bool)|null $rollBackOpenTransaction Revierte una transacción que la petición dejó abierta en la
     *        conexión de los almacenes, sin abrir la conexión si nadie la usó; true si revirtió. La usa
     *        `Websocket::flushAfterResponse()` antes de publicar: en esa misma conexión, `flush()` vería lo no confirmado.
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
        public ?TabRegistry $tabs = null,
        public ?TabLiveness $liveness = null,
        public ?TabReaper $reaper = null,
        public ?Housekeeping $housekeeping = null,
        public ?Metrics $metrics = null,
        public ?\Closure $rollBackOpenTransaction = null,
    ) {
    }

    /**
     * Arma los servicios con MySQL/MariaDB como almacén y `Tenant::run` para fijar el tenant en cada RPC.
     *
     * @param array{centrifugo_url: string, api_key: string, ticket_key: string, proxy_secret: string, ticket_ttl?: int, refresh_seconds?: int, call_ttl?: int, tab_grace_seconds?: int, table_prefix?: string} $config
     * @param \PDO|\Closure(): \PDO $pdo Conexión de la app (la misma de sus transacciones: el outbox es transaccional), o una
     *        función que la entrega: se llama como mucho una vez y solo cuando algo toca la base, así un connect con un
     *        ticket falso (que se rechaza por su firma) no abre ninguna conexión.
     * @param RpcRegistry|null $rpc Métodos RPC; vacío por defecto.
     * @param LoggerInterface $logger Registro.
     * @return self
     */
    public static function create(array $config, \PDO|\Closure $pdo, ?RpcRegistry $rpc = null, LoggerInterface $logger = new NullLogger()): self
    {
        $prefix = $config['table_prefix'] ?? 'ws_';
        Schema::checkPrefix($prefix);
        if ($pdo instanceof \Closure) {
            // una sola conexión para todos los almacenes, abierta cuando alguno la necesite
            $open = $pdo;
            $shared = null;
            $pdo = static function () use ($open, &$shared): \PDO {
                return $shared ??= $open();
            };
        } else {
            $shared = $pdo;
        }
        // mira la conexión solo si ya existe: una petición que no tocó la base no abre una para esto
        $rollBack = static function () use (&$shared): bool {
            if ($shared instanceof \PDO && $shared->inTransaction()) {
                $shared->rollBack();
                return true;
            }
            return false;
        };
        $rpc ??= new RpcRegistry();
        $tickets = new HmacTicketIssuer($config['ticket_key'], $config['ticket_ttl'] ?? 30);
        $leases = new PdoLeaseStore($pdo, $prefix);
        $calls = new PdoCallStore($pdo, $prefix);
        if (strlen($config['proxy_secret']) < 16) {
            throw new \InvalidArgumentException('The proxy secret must have at least 16 characters.');
        }
        $server = new CentrifugoServer($config['centrifugo_url'], $config['api_key']);
        $callTtl = $config['call_ttl'] ?? 5;
        $refresh = $config['refresh_seconds'] ?? 60;
        $tabs = new PdoTabRegistry($pdo, $prefix);
        $usedTickets = new PdoUsedTickets($pdo, $prefix);
        $grace = $config['tab_grace_seconds'] ?? 3600;
        $liveness = new TabLiveness($tabs, $refresh, $grace);
        $publisher = new Publisher($server, new PdoOutbox($pdo, $prefix), logger: $logger);

        return new self(
            $tickets,
            $leases,
            $calls,
            $server,
            $publisher,
            new AccessService($leases, $server, $logger),
            new CallService($server, $calls, $callTtl),
            new ProxyHandler($tickets, $leases, $calls, $rpc, $refresh, static fn (string $tenant, callable $fn): mixed => Tenant::run($tenant, $fn), logger: $logger, tabs: $tabs, usedTickets: $usedTickets),
            $rpc,
            $config['proxy_secret'],
            $tabs,
            $liveness,
            new TabReaper($liveness, $tabs),
            // se conserva el doble de la gracia: un tab podado ya no puede marcarse como vencido
            new Housekeeping($publisher, $calls, $tabs, 2 * $grace, usedTickets: $usedTickets),
            new Metrics($publisher, $server, $tabs, $liveness->connectedWithin()),
            $rollBack,
        );
    }
}
