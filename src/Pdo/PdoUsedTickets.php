<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Pdo;

use ExhaustWebsocket\Contracts\UsedTickets;

/** Tickets usados en MySQL/MariaDB. La clave primaria hace atómico el «solo una vez», también entre procesos. */
final class PdoUsedTickets implements UsedTickets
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
    public function consume(string $id, int $expiresAt): bool
    {
        $insert = $this->pdo()->prepare("INSERT IGNORE INTO {$this->prefix}used_tickets (id, expires_at) VALUES (?, ?)");
        $insert->execute([$id, $expiresAt]);
        return $insert->rowCount() === 1;
    }

    /** {@inheritDoc} */
    public function purge(int $now): int
    {
        $delete = $this->pdo()->prepare("DELETE FROM {$this->prefix}used_tickets WHERE expires_at < ?");
        $delete->execute([$now]);
        return $delete->rowCount();
    }
}
