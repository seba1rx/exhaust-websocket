<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Outbox;

use ExhaustWebsocket\Contracts\Outbox;

/** Cola en memoria del proceso: para pruebas. En producción usar PdoOutbox. */
final class InMemoryOutbox implements Outbox
{
    /** @var array<int, array{channel: string, data: array<string, mixed>, attempts: int, at: int}> */
    private array $rows = [];
    private int $next = 1;

    /** {@inheritDoc} */
    public function add(string $channel, array $data, int $now): void
    {
        $this->rows[$this->next++] = ['channel' => $channel, 'data' => $data, 'attempts' => 0, 'at' => $now];
    }

    /** {@inheritDoc} */
    public function reserve(int $limit, int $now, int $hold): array
    {
        $taken = [];
        foreach ($this->rows as $id => &$row) {
            if (count($taken) >= $limit) {
                break;
            }
            if ($row['at'] <= $now) {
                $row['attempts']++;
                $row['at'] = $now + $hold;
                $taken[] = new OutboxMessage($id, $row['channel'], $row['data'], $row['attempts']);
            }
        }
        return $taken;
    }

    /** {@inheritDoc} */
    public function done(int $id): void
    {
        unset($this->rows[$id]);
    }

    /** {@inheritDoc} */
    public function retryAt(int $id, int $at): void
    {
        if (isset($this->rows[$id])) {
            $this->rows[$id]['at'] = $at;
        }
    }

    /**
     * @return int Mensajes que siguen en la cola.
     */
    public function count(): int
    {
        return count($this->rows);
    }
}
