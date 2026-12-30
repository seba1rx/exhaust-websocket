<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Outbox;

use ExhaustWebsocket\Contracts\Outbox;
use ExhaustWebsocket\Contracts\Server;
use ExhaustWebsocket\Exceptions\ServerUnavailable;
use ExhaustWebsocket\Support\Clock;
use ExhaustWebsocket\Support\SystemClock;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Publica sin que una caída de Centrifugo rompa la petición: `publish()` solo encola; `flush()` envía lo
 * pendiente y reintenta con espera creciente. La app llama a `flush()` después de confirmar la transacción y desde un
 * worker o tarea programada para lo que haya quedado.
 */
final class Publisher
{
    /** @var bool Si este proceso encoló algo desde el último `flush()` (ver `hasQueued()`). */
    private bool $queued = false;

    /**
     * @param Server $server Servidor de destino.
     * @param Outbox $outbox Cola de pendientes.
     * @param Clock $clock Fuente de la hora.
     * @param LoggerInterface $logger Registro; nunca recibe el contenido de los mensajes.
     * @param int $maxAttempts Intentos antes de descartar un mensaje.
     */
    public function __construct(
        private readonly Server $server,
        private readonly Outbox $outbox,
        private readonly Clock $clock = new SystemClock(),
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly int $maxAttempts = 8,
    ) {
    }

    /**
     * El canal debe armarse con `Channels`, nunca con un nombre que venga del navegador: publicar donde él diga
     * rompería el aislamiento entre tenants.
     *
     * @param string $channel Canal destino, armado con `Channels`.
     * @param array<string, mixed> $data Contenido.
     * @throws \InvalidArgumentException Si el canal no tiene la forma de los de `Channels`.
     * @return void Solo encola: no habla con Centrifugo. Entrega «al menos una vez»: cada mensaje lleva `_mid` para que
     *         el cliente descarte un duplicado.
     */
    public function publish(string $channel, array $data): void
    {
        // solo los tres canales que arma `Channels`: un nombre salido de otra parte (el navegador, por ejemplo) no se publica
        if (preg_match('/^(?:tenant:[a-zA-Z0-9_-]{1,64}|user:[a-zA-Z0-9_-]{1,64}\.[a-zA-Z0-9_-]{1,64}|tab:[a-zA-Z0-9_-]{1,64}\.[a-zA-Z0-9_-]{1,64}\.[a-zA-Z0-9-]{8,64})$/D', $channel) !== 1) {
            throw new \InvalidArgumentException('The channel is not one of tenant:, user: or tab: built with Channels.');
        }
        // un timeout no dice si Centrifugo llegó a publicar: el reintento puede duplicar, y el cliente descarta por `_mid`
        $data['_mid'] ??= bin2hex(random_bytes(8));
        $this->outbox->add($channel, $data, $this->clock->now());
        $this->queued = true;
    }

    /**
     * Para publicar al final de una petición solo si ella encoló: una petición que no publicó nada (un `/health`, un
     * `connect` del proxy) no abre la base de datos ni espera a Centrifugo. Lo pendiente de otras lo envía
     * `websocket:maintain`.
     *
     * @return bool Si este proceso llamó a `publish()` desde el último `flush()`.
     */
    public function hasQueued(): bool
    {
        return $this->queued;
    }

    /**
     * @return array{pending: int, due: int, retrying: int, overdue_seconds: int} Estado de la cola (ver `Outbox::stats`).
     */
    public function backlog(): array
    {
        return $this->outbox->stats($this->clock->now());
    }

    /**
     * Envía lo pendiente. Un fallo deja el mensaje para más tarde y no lanza.
     *
     * @param int $limit Máximo de mensajes por pasada.
     * @return int Mensajes enviados.
     */
    public function flush(int $limit = 100): int
    {
        $this->queued = false;
        $sent = 0;
        // de uno en uno: tras un fallo no quedan mensajes reservados (y ocultos) a la espera de un Centrifugo caído
        while ($sent < $limit && ($message = $this->outbox->reserve(1, $this->clock->now(), 60)[0] ?? null) !== null) {
            try {
                $this->server->publish($message->channel, $message->data);
                $this->outbox->done($message->id);
                $sent++;
            } catch (ServerUnavailable $e) {
                if ($message->attempts >= $this->maxAttempts) {
                    $this->logger->error('Publication dropped after repeated failures', ['message' => $message->id, 'attempts' => $message->attempts]);
                    $this->outbox->done($message->id);
                    break;
                }
                $this->logger->warning('Publication failed, will retry', ['attempts' => $message->attempts, 'error' => $e->getMessage()]);
                $this->outbox->retryAt($message->id, $this->clock->now() + min(300, 2 ** $message->attempts));
                // con el servidor caído, los demás también fallarían: no se gasta un timeout por mensaje
                break;
            }
        }
        return $sent;
    }
}
