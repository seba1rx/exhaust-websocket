<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Pdo;

use ExhaustWebsocket\Contracts\Outbox;
use ExhaustWebsocket\Outbox\OutboxMessage;

/**
 * Cola en MySQL/MariaDB. Con la misma conexión que usa la app, `add()` dentro de una transacción se confirma o se
 * deshace con ella.
 */
final class PdoOutbox implements Outbox
{
    use PdoConnection;

    /**
     * @param \PDO|\Closure(): \PDO $source Conexión con `ERRMODE_EXCEPTION`, o función que la abre en el primer uso.
     * @param string $prefix Prefijo de las tablas.
     */
    public function __construct(private readonly \PDO|\Closure $source, private readonly string $prefix = 'ws_')
    {
        Schema::checkPrefix($prefix);
    }

    /** {@inheritDoc} */
    public function add(string $channel, array $data, int $now): void
    {
        $this->pdo()->prepare("INSERT INTO {$this->prefix}outbox (channel, payload, available_at) VALUES (?, ?, ?)")
            ->execute([$channel, json_encode($data, JSON_THROW_ON_ERROR), $now]);
    }

    /** {@inheritDoc} */
    public function reserve(int $limit, int $now, int $hold): array
    {
        $select = $this->pdo()->prepare("SELECT id FROM {$this->prefix}outbox WHERE available_at <= ? ORDER BY id LIMIT " . max(1, $limit));
        $select->execute([$now]);
        $taken = [];
        foreach ($select->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            // quien actualiza la fila primero es su dueño; un segundo worker ya no la ve vencida
            $claim = $this->pdo()->prepare("UPDATE {$this->prefix}outbox SET attempts = attempts + 1, available_at = ? WHERE id = ? AND available_at <= ?");
            $claim->execute([$now + $hold, $id, $now]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $row = $this->pdo()->prepare("SELECT channel, payload, attempts FROM {$this->prefix}outbox WHERE id = ?");
            $row->execute([$id]);
            $message = $row->fetch(\PDO::FETCH_ASSOC);
            $taken[] = new OutboxMessage((int) $id, $message['channel'], json_decode($message['payload'], true), (int) $message['attempts']);
        }
        return $taken;
    }

    /** {@inheritDoc} */
    public function done(int $id): void
    {
        $this->pdo()->prepare("DELETE FROM {$this->prefix}outbox WHERE id = ?")->execute([$id]);
    }

    /** {@inheritDoc} */
    public function stats(int $now): array
    {
        $select = $this->pdo()->prepare(
            "SELECT COUNT(*), COALESCE(SUM(available_at <= ?), 0), COALESCE(SUM(attempts > 0), 0),
                    MIN(CASE WHEN available_at <= ? THEN available_at END)
             FROM {$this->prefix}outbox"
        );
        $select->execute([$now, $now]);
        [$pending, $due, $retrying, $oldest] = $select->fetch(\PDO::FETCH_NUM);
        return ['pending' => (int) $pending, 'due' => (int) $due, 'retrying' => (int) $retrying, 'overdue_seconds' => $oldest === null ? 0 : max(0, $now - (int) $oldest)];
    }

    /** {@inheritDoc} */
    public function retryAt(int $id, int $at): void
    {
        $this->pdo()->prepare("UPDATE {$this->prefix}outbox SET available_at = ? WHERE id = ?")->execute([$at, $id]);
    }
}
