<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Pdo;

use ExhaustWebsocket\Contracts\CallStore;
use ExhaustWebsocket\Identity;

/** Llamadas pendientes en MySQL/MariaDB. La respuesta se acepta con un único UPDATE condicionado: es atómica. */
final class PdoCallStore implements CallStore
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
    public function create(string $id, Identity $who, string $client, int $expiresAt): void
    {
        $this->pdo()->prepare("INSERT INTO {$this->prefix}calls (id, user_key, client, expires_at) VALUES (?, ?, ?, ?)")
            ->execute([$id, $who->key(), $client, $expiresAt]);
    }

    /** {@inheritDoc} */
    public function reply(string $id, Identity $who, string $client, mixed $result, int $now): bool
    {
        $update = $this->pdo()->prepare(
            "UPDATE {$this->prefix}calls SET replied = 1, result = ?
             WHERE id = ? AND user_key = ? AND client = ? AND replied = 0 AND expires_at >= ?"
        );
        $update->execute([json_encode($result), $id, $who->key(), $client, $now]);
        return $update->rowCount() === 1;
    }

    /** {@inheritDoc} */
    public function result(string $id, Identity $who): ?array
    {
        $select = $this->pdo()->prepare("SELECT result FROM {$this->prefix}calls WHERE id = ? AND user_key = ? AND replied = 1");
        $select->execute([$id, $who->key()]);
        $row = $select->fetch(\PDO::FETCH_NUM);
        return $row === false ? null : ['result' => json_decode((string) $row[0], true)];
    }

    /** {@inheritDoc} */
    public function purge(int $before): void
    {
        $this->pdo()->prepare("DELETE FROM {$this->prefix}calls WHERE expires_at < ?")->execute([$before]);
    }
}
