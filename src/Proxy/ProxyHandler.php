<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Proxy;

use ExhaustWebsocket\Channels;
use ExhaustWebsocket\Contracts\CallStore;
use ExhaustWebsocket\Contracts\LeaseStore;
use ExhaustWebsocket\Contracts\TicketIssuer;
use ExhaustWebsocket\Contracts\UsedTickets;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Support\Clock;
use ExhaustWebsocket\Support\SystemClock;
use ExhaustWebsocket\Tabs\TabRegistry;
use ExhaustWebsocket\Ticket\Claims;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;
use ExhaustWebsocket\Ticket\InMemoryUsedTickets;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Lógica de las tres rutas que llama Centrifugo (connect, refresh, rpc). Recibe el cuerpo ya decodificado y
 * devuelve la respuesta como arreglo; la verificación del secreto compartido y el HTTP son de la capa de rutas.
 */
final class ProxyHandler
{
    /** Código de desconexión definitivo: el cliente oficial no reconecta con 4500-4999. */
    public const SESSION_REPLACED = 4501;

    /** @var \Closure(string, callable): mixed */
    private readonly \Closure $tenantRunner;

    /**
     * @param TicketIssuer $tickets Verifica el ticket de conexión.
     * @param LeaseStore $leases Versión de credencial vigente.
     * @param CallStore $calls Respuestas a llamadas del servidor.
     * @param RpcRegistry $rpc Métodos permitidos.
     * @param int $refreshSeconds Cada cuánto debe renovarse una conexión (la renovación pasa por PHP).
     * @param callable(string, callable): mixed|null $tenantRunner Ejecuta un callback con el tenant fijado
     *        (en exhaust, `Tenant::run`); por defecto lo ejecuta sin más.
     * @param Clock $clock Fuente de la hora.
     * @param LoggerInterface $logger Registro; nunca recibe tickets ni datos de RPC.
     * @param TabRegistry|null $tabs Registro de tabs: connect y refresh anotan que el tab está vivo.
     * @param UsedTickets $usedTickets Tickets ya usados: un ticket vale para una sola conexión. El valor por defecto vive
     *        en la memoria del proceso (no protege entre peticiones): en producción pasar `PdoUsedTickets`, como hace `Services`.
     */
    public function __construct(
        private readonly TicketIssuer $tickets,
        private readonly LeaseStore $leases,
        private readonly CallStore $calls,
        private readonly RpcRegistry $rpc,
        private readonly int $refreshSeconds = 60,
        ?callable $tenantRunner = null,
        private readonly Clock $clock = new SystemClock(),
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?TabRegistry $tabs = null,
        private readonly UsedTickets $usedTickets = new InMemoryUsedTickets(),
    ) {
        $this->tenantRunner = $tenantRunner !== null
            ? \Closure::fromCallable($tenantRunner)
            : static fn (string $tenant, callable $fn): mixed => $fn();
    }

    /**
     * Anota que el tab está vivo. Es un registro auxiliar: si falla, la conexión no debe fallar con él.
     *
     * @param Identity $who Usuario.
     * @param string $tab Id del tab.
     * @param string $device Id del dispositivo.
     * @return void
     */
    private function record(Identity $who, string $tab, string $device): void
    {
        try {
            $this->tabs?->touch($who, $tab, $device, $this->clock->now());
        } catch (\Throwable) {
            // sin registro el tab solo queda como desconocido y manda tabmanager; no se loguea nada del tab
        }
    }

    /**
     * @param string $action `connect`, `refresh` o `rpc`.
     * @param array<string, mixed> $body Cuerpo que envió Centrifugo.
     * @return array<string, mixed>|null La respuesta para Centrifugo, o null si la acción no existe (404).
     */
    public function handle(string $action, array $body): ?array
    {
        return match ($action) {
            'connect' => $this->connect($body),
            'refresh' => $this->refresh($body),
            'rpc' => $this->rpc($body),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $body Cuerpo de connect.
     * @return array<string, mixed>
     */
    private function connect(array $body): array
    {
        $data = $body['data'] ?? null;
        $ticket = is_array($data) && is_string($data['ticket'] ?? null) ? $data['ticket'] : '';
        $claims = $this->tickets->verify($ticket);
        if ($claims === null) {
            return $this->gone();
        }
        // el tenant sale del ticket firmado: todo lo que toca el almacén ya corre con él fijado
        return ($this->tenantRunner)($claims->who->tenant, fn (): array => $this->admit($claims));
    }

    /**
     * @param Claims $claims Ticket ya verificado (firma y vencimiento).
     * @return array<string, mixed>
     */
    private function admit(Claims $claims): array
    {
        if ($claims->version !== $this->leases->version($claims->who)) {
            return $this->gone();
        }
        // un ticket vale una vez: repetirlo (replay) no abre otra conexión. El error es temporal para que un cliente
        // legítimo reintente con un ticket nuevo en vez de darse por vencido
        if (!$this->usedTickets->consume($claims->id, $claims->expiresAt)) {
            return $this->error(403, 'ticket_reused', true);
        }
        $this->record($claims->who, $claims->tab, $claims->device);
        return ['result' => [
            'user' => $claims->who->key(),
            'expire_at' => $this->clock->now() + $this->refreshSeconds,
            'info' => ['tab' => $claims->tab, 'device' => $claims->device],
            'meta' => ['tab' => $claims->tab, 'device' => $claims->device, 'ver' => $claims->version],
            // el equivalente al realm: el navegador no elige canales
            'channels' => [
                Channels::tenant($claims->who->tenant),
                Channels::user($claims->who),
                Channels::tab($claims->who, $claims->tab),
            ],
        ]];
    }

    /**
     * @param array<string, mixed> $body Cuerpo de refresh.
     * @return array<string, mixed>
     */
    private function refresh(array $body): array
    {
        $who = $this->userOf($body);
        return $who === null ? ['result' => ['expired' => true]] : ($this->tenantRunner)($who->tenant, fn (): array => $this->renew($who, $body));
    }

    /**
     * @param Identity $who Usuario del cuerpo, con el tenant ya fijado.
     * @param array<string, mixed> $body Cuerpo de refresh.
     * @return array<string, mixed>
     */
    private function renew(Identity $who, array $body): array
    {
        $who = $this->current($who, $body);
        if ($who === null) {
            return ['result' => ['expired' => true]];
        }
        $tab = $body['meta']['tab'] ?? null;
        $device = $body['meta']['device'] ?? null;
        if (HmacTicketIssuer::validId($tab) && HmacTicketIssuer::validId($device)) {
            $this->record($who, $tab, $device);
        }
        return ['result' => ['expire_at' => $this->clock->now() + $this->refreshSeconds]];
    }

    /**
     * @param array<string, mixed> $body Cuerpo de rpc.
     * @return array<string, mixed>
     */
    private function rpc(array $body): array
    {
        $who = $this->userOf($body);
        return $who === null ? $this->gone() : ($this->tenantRunner)($who->tenant, fn (): array => $this->operate($who, $body));
    }

    /**
     * @param Identity $who Usuario del cuerpo, con el tenant ya fijado.
     * @param array<string, mixed> $body Cuerpo de rpc.
     * @return array<string, mixed>
     */
    private function operate(Identity $who, array $body): array
    {
        if ($this->current($who, $body) === null) {
            return $this->gone();
        }
        $client = is_string($body['client'] ?? null) ? $body['client'] : '';
        $tab = is_string($body['meta']['tab'] ?? null) ? $body['meta']['tab'] : '';
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $method = is_string($body['method'] ?? null) ? $body['method'] : '';

        if ($method === 'call.reply') {
            $accepted = $this->calls->reply(is_string($data['id'] ?? null) ? $data['id'] : '', $who, $client, $data['result'] ?? null, $this->clock->now());
            return $accepted ? ['result' => ['data' => ['ok' => true]]] : $this->error(403, 'call_rejected');
        }
        $handler = $this->rpc->find($method);
        if ($handler === null) {
            return $this->error(404, 'method_not_found');
        }
        try {
            // el tenant ya está fijado desde la identidad verificada; nada de lo que mande el navegador lo cambia
            $result = $handler(new RpcContext($who, $tab, $client), $data);
        } catch (\Throwable $e) {
            // sin datos de la llamada en el log ni en la respuesta
            $this->logger->error('RPC handler failed', ['method' => $method, 'exception' => $e::class]);
            return $this->error(500, 'internal');
        }
        return ['result' => ['data' => $result]];
    }

    /**
     * Identidad de una conexión ya establecida, o null si su credencial fue reemplazada.
     * Segunda barrera además de la desconexión por API: una conexión vieja no se renueva ni opera.
     *
     * @param array<string, mixed> $body Cuerpo de refresh o rpc.
     * @return Identity|null
     */
    private function current(Identity $who, array $body): ?Identity
    {
        $version = $body['meta']['ver'] ?? null;
        return is_int($version) && $version === $this->leases->version($who) ? $who : null;
    }

    /**
     * Usuario que Centrifugo dice haber autenticado (solo se acepta tras el secreto del proxy), sin tocar el almacén.
     *
     * @param array<string, mixed> $body Cuerpo de refresh o rpc.
     * @return Identity|null
     */
    private function userOf(array $body): ?Identity
    {
        return Identity::fromKey(is_string($body['user'] ?? null) ? $body['user'] : '');
    }

    /** @return array<string, mixed> */
    private function gone(): array
    {
        return ['disconnect' => ['code' => self::SESSION_REPLACED, 'reason' => 'session_replaced']];
    }

    /**
     * @param int $code Código de error.
     * @param string $message Mensaje corto.
     * @param bool $temporary Si es true, el cliente puede reintentar.
     * @return array<string, mixed>
     */
    private function error(int $code, string $message, bool $temporary = false): array
    {
        return ['error' => ['code' => $code, 'message' => $message] + ($temporary ? ['temporary' => true] : [])];
    }
}
