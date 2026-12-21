<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Call;

use ExhaustWebsocket\Contracts\CallStore;
use ExhaustWebsocket\Identity;

/** Llamadas pendientes en memoria del proceso: para pruebas. En producción usar PdoCallStore. */
final class InMemoryCallStore implements CallStore
{
    /** @var array<string, array{key: string, client: string, exp: int, replied: bool, result: mixed}> */
    private array $calls = [];

    /** {@inheritDoc} */
    public function create(string $id, Identity $who, string $client, int $expiresAt): void
    {
        $this->calls[$id] = ['key' => $who->key(), 'client' => $client, 'exp' => $expiresAt, 'replied' => false, 'result' => null];
    }

    /** {@inheritDoc} */
    public function reply(string $id, Identity $who, string $client, mixed $result, int $now): bool
    {
        $call = $this->calls[$id] ?? null;
        if ($call === null || $call['key'] !== $who->key() || $call['client'] !== $client || $call['replied'] || $call['exp'] < $now) {
            return false;
        }
        $this->calls[$id]['replied'] = true;
        $this->calls[$id]['result'] = $result;
        return true;
    }

    /** {@inheritDoc} */
    public function result(string $id, Identity $who): ?array
    {
        $call = $this->calls[$id] ?? null;
        return $call !== null && $call['key'] === $who->key() && $call['replied'] ? ['result' => $call['result']] : null;
    }

    /** {@inheritDoc} */
    public function purge(int $before): void
    {
        $this->calls = array_filter($this->calls, static fn (array $c): bool => $c['exp'] >= $before);
    }
}
