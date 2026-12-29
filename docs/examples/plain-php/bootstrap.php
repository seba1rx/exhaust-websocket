<?php

declare(strict_types=1);

/**
 * Ejemplo SIN framework: arma los servicios del package con PHP puro y PDO.
 * Copie y adapte: la app decide cómo guarda los secretos y de dónde sale la identidad.
 */

use ExhaustWebsocket\Access\AccessService;
use ExhaustWebsocket\Call\CallService;
use ExhaustWebsocket\Maintenance\Housekeeping;
use ExhaustWebsocket\Outbox\Publisher;
use ExhaustWebsocket\Pdo\PdoCallStore;
use ExhaustWebsocket\Pdo\PdoLeaseStore;
use ExhaustWebsocket\Pdo\PdoOutbox;
use ExhaustWebsocket\Pdo\PdoTabRegistry;
use ExhaustWebsocket\Pdo\PdoUsedTickets;
use ExhaustWebsocket\Proxy\ProxyHandler;
use ExhaustWebsocket\Proxy\RpcContext;
use ExhaustWebsocket\Proxy\RpcRegistry;
use ExhaustWebsocket\Server\CentrifugoServer;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;

require __DIR__ . '/../../../vendor/autoload.php';

/**
 * @param array{api_key: string, ticket_key: string, proxy_secret: string, centrifugo_url?: string, prefix?: string} $cfg
 *        Secretos (los mismos que `centrifugo.json`) y ajustes.
 * @param \PDO|\Closure $pdo Conexión (ERRMODE_EXCEPTION) o función que la abre al primer uso.
 * @return array<string, object|string> Los servicios que usan los endpoints.
 */
function websocketServices(array $cfg, \PDO|\Closure $pdo): array
{
    $prefix = $cfg['prefix'] ?? 'ws_';
    $tickets = new HmacTicketIssuer($cfg['ticket_key']);                 // >= 32 bytes
    $leases = new PdoLeaseStore($pdo, $prefix);
    $calls = new PdoCallStore($pdo, $prefix);
    $server = new CentrifugoServer($cfg['centrifugo_url'] ?? 'http://127.0.0.1:8444', $cfg['api_key']);
    $rpc = (new RpcRegistry())->register(
        'whoami',
        // la identidad sale de la conexión ya verificada; ignore cualquier tenant que venga en $data
        static fn (RpcContext $c, array $data): array => ['user' => $c->who->user, 'tenant' => $c->who->tenant],
    );
    $tabs = new PdoTabRegistry($pdo, $prefix);
    $usedTickets = new PdoUsedTickets($pdo, $prefix);               // sin esto un ticket se podría repetir
    $publisher = new Publisher($server, new PdoOutbox($pdo, $prefix));
    return [
        'tickets' => $tickets,
        'leases' => $leases,
        'access' => new AccessService($leases, $server),
        'calls' => new CallService($server, $calls),
        'publisher' => $publisher,
        'proxy' => new ProxyHandler($tickets, $leases, $calls, $rpc, tabs: $tabs, usedTickets: $usedTickets),
        // 3.600 s = plazo de gracia de un tab desconectado; los tabs se podan al doble
        'housekeeping' => new Housekeeping($publisher, $calls, $tabs, 7200, usedTickets: $usedTickets),
        'proxySecret' => $cfg['proxy_secret'],                           // >= 16 caracteres
    ];
}
