<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Outbox;

/** Una publicación pendiente. */
final readonly class OutboxMessage
{
    /**
     * @param int $id Id del mensaje en la cola.
     * @param string $channel Canal destino.
     * @param array<string, mixed> $data Contenido.
     * @param int $attempts Intentos de envío, contando el actual.
     */
    public function __construct(public int $id, public string $channel, public array $data, public int $attempts)
    {
    }
}
