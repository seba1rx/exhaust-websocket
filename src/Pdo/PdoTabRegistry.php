<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Pdo;

use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Tabs\TabRegistry;

/** Registro de tabs en MySQL/MariaDB. `touch` es un solo upsert: lo llaman todas las conexiones al renovarse. */
final class PdoTabRegistry implements TabRegistry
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
    public function touch(Identity $who, string $tab, string $device, int $now): void
    {
        $this->pdo()->prepare(
            "INSERT INTO {$this->prefix}tabs (user_key, tab, device, last_seen) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE device = VALUES(device), last_seen = GREATEST(last_seen, VALUES(last_seen))"
        )->execute([$who->key(), $tab, $device, $now]);
    }

    /** {@inheritDoc} */
    public function lastSeen(Identity $who, string $tab): ?int
    {
        $select = $this->pdo()->prepare("SELECT last_seen FROM {$this->prefix}tabs WHERE user_key = ? AND tab = ?");
        $select->execute([$who->key(), $tab]);
        $value = $select->fetchColumn();
        return $value === false ? null : (int) $value;
    }

    /** {@inheritDoc} */
    public function tabsOf(Identity $who): array
    {
        $select = $this->pdo()->prepare("SELECT tab, last_seen FROM {$this->prefix}tabs WHERE user_key = ?");
        $select->execute([$who->key()]);
        $tabs = [];
        foreach ($select->fetchAll(\PDO::FETCH_NUM) as [$tab, $seen]) {
            $tabs[(string) $tab] = (int) $seen;
        }
        return $tabs;
    }

    /** {@inheritDoc} */
    public function lastActivity(): ?int
    {
        $value = $this->pdo()->query("SELECT MAX(last_seen) FROM {$this->prefix}tabs")->fetchColumn();
        return $value === null || $value === false ? null : (int) $value;
    }

    /** {@inheritDoc} */
    public function count(int $since): int
    {
        $select = $this->pdo()->prepare("SELECT COUNT(*) FROM {$this->prefix}tabs WHERE last_seen >= ?");
        $select->execute([$since]);
        return (int) $select->fetchColumn();
    }

    /** {@inheritDoc} */
    public function forget(Identity $who, string $tab): void
    {
        $this->pdo()->prepare("DELETE FROM {$this->prefix}tabs WHERE user_key = ? AND tab = ?")->execute([$who->key(), $tab]);
    }

    /** {@inheritDoc} */
    public function purge(int $before): int
    {
        $delete = $this->pdo()->prepare("DELETE FROM {$this->prefix}tabs WHERE last_seen < ?");
        $delete->execute([$before]);
        return $delete->rowCount();
    }
}
