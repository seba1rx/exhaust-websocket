<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Ticket;

use ExhaustWebsocket\Contracts\UsedTickets;

/** Registro en memoria del proceso: para pruebas. En producción usar PdoUsedTickets. */
final class InMemoryUsedTickets implements UsedTickets
{
    /** @var array<string, int> id => vencimiento */
    private array $used = [];

    /** {@inheritDoc} */
    public function consume(string $id, int $expiresAt): bool
    {
        if (isset($this->used[$id])) {
            return false;
        }
        $this->used[$id] = $expiresAt;
        return true;
    }

    /** {@inheritDoc} */
    public function purge(int $now): int
    {
        $before = count($this->used);
        $this->used = array_filter($this->used, static fn (int $exp): bool => $exp >= $now);
        return $before - count($this->used);
    }
}
