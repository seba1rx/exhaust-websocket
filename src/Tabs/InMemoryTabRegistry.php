<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tabs;

use ExhaustWebsocket\Identity;

/** Registro en memoria del proceso: para pruebas. En producción usar PdoTabRegistry. */
final class InMemoryTabRegistry implements TabRegistry
{
    /** @var array<string, array<string, int>> user_key => tab => última vez */
    private array $seen = [];

    /** {@inheritDoc} */
    public function touch(Identity $who, string $tab, string $device, int $now): void
    {
        $this->seen[$who->key()][$tab] = $now;
    }

    /** {@inheritDoc} */
    public function lastSeen(Identity $who, string $tab): ?int
    {
        return $this->seen[$who->key()][$tab] ?? null;
    }

    /** {@inheritDoc} */
    public function tabsOf(Identity $who): array
    {
        return $this->seen[$who->key()] ?? [];
    }

    /** {@inheritDoc} */
    public function lastActivity(): ?int
    {
        $all = array_merge(...array_values(array_map('array_values', $this->seen)) ?: [[]]);
        return $all === [] ? null : max($all);
    }

    /** {@inheritDoc} */
    public function count(int $since): int
    {
        $n = 0;
        foreach ($this->seen as $tabs) {
            $n += count(array_filter($tabs, static fn (int $at): bool => $at >= $since));
        }
        return $n;
    }

    /** {@inheritDoc} */
    public function forget(Identity $who, string $tab): void
    {
        unset($this->seen[$who->key()][$tab]);
    }

    /** {@inheritDoc} */
    public function purge(int $before): int
    {
        $removed = 0;
        foreach ($this->seen as $user => $tabs) {
            foreach ($tabs as $tab => $at) {
                if ($at < $before) {
                    unset($this->seen[$user][$tab]);
                    $removed++;
                }
            }
        }
        return $removed;
    }
}
