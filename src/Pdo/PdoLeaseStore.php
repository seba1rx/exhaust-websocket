<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Pdo;

use ExhaustWebsocket\Contracts\LeaseStore;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Lease\Lease;

/** Reserva de credencial en MySQL/MariaDB: sobrevive a las peticiones y es atómica entre workers. */
final class PdoLeaseStore implements LeaseStore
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
    public function claim(Identity $who, string $device): Lease
    {
        $own = !$this->pdo()->inTransaction();
        // Fuera de la transacción: dentro, un INSERT IGNORE sobre una fila existente deja un bloqueo compartido y
        // varios logins simultáneos se bloquean entre sí al subirlo a FOR UPDATE (deadlock 1213).
        $own && $this->insertRow($who);
        $own && $this->pdo()->beginTransaction();
        try {
            $own || $this->insertRow($who);
            $select = $this->pdo()->prepare("SELECT version, device FROM {$this->prefix}leases WHERE user_key = ? FOR UPDATE");
            $select->execute([$who->key()]);
            $row = $select->fetch(\PDO::FETCH_ASSOC);
            $replaced = $row['device'] !== null && $row['device'] !== $device;
            $version = (int) $row['version'] + ($replaced ? 1 : 0);
            $this->pdo()->prepare("UPDATE {$this->prefix}leases SET version = ?, device = ? WHERE user_key = ?")->execute([$version, $device, $who->key()]);
            $own && $this->pdo()->commit();
        } catch (\Throwable $e) {
            $own && $this->pdo()->inTransaction() && $this->pdo()->rollBack();
            throw $e;
        }
        return new Lease($version, $replaced);
    }

    /** Crea la fila del usuario si no existe; no hace nada si ya está. */
    private function insertRow(Identity $who): void
    {
        $this->pdo()->prepare("INSERT IGNORE INTO {$this->prefix}leases (user_key, version, device) VALUES (?, 0, NULL)")->execute([$who->key()]);
    }

    /** {@inheritDoc} */
    public function release(Identity $who): int
    {
        $this->pdo()->prepare(
            "INSERT INTO {$this->prefix}leases (user_key, version, device) VALUES (?, 1, NULL)
             ON DUPLICATE KEY UPDATE version = version + 1, device = NULL"
        )->execute([$who->key()]);
        return $this->version($who);
    }

    /** {@inheritDoc} */
    public function releaseIf(Identity $who, int $version): bool
    {
        $update = $this->pdo()->prepare("UPDATE {$this->prefix}leases SET version = version + 1, device = NULL WHERE user_key = ? AND version = ?");
        $update->execute([$who->key(), $version]);
        return $update->rowCount() === 1;
    }

    /** {@inheritDoc} */
    public function version(Identity $who): int
    {
        $select = $this->pdo()->prepare("SELECT version FROM {$this->prefix}leases WHERE user_key = ?");
        $select->execute([$who->key()]);
        return (int) ($select->fetchColumn() ?: 0);
    }
}
