<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Lease;

use ExhaustWebsocket\Contracts\LeaseStore;
use ExhaustWebsocket\Identity;

/** Reserva en memoria del proceso: para pruebas. En producción PHP muere cada petición; usar PdoLeaseStore. */
final class InMemoryLeaseStore implements LeaseStore
{
    /** @var array<string, array{version: int, device: string|null}> */
    private array $leases = [];

    /** {@inheritDoc} */
    public function claim(Identity $who, string $device): Lease
    {
        $lease = $this->leases[$who->key()] ?? ['version' => 0, 'device' => null];
        $replaced = $lease['device'] !== null && $lease['device'] !== $device;
        $version = $lease['version'] + ($replaced ? 1 : 0);
        $this->leases[$who->key()] = ['version' => $version, 'device' => $device];
        return new Lease($version, $replaced);
    }

    /** {@inheritDoc} */
    public function release(Identity $who): int
    {
        $version = ($this->leases[$who->key()]['version'] ?? 0) + 1;
        $this->leases[$who->key()] = ['version' => $version, 'device' => null];
        return $version;
    }

    /** {@inheritDoc} */
    public function releaseIf(Identity $who, int $version): bool
    {
        if ($this->version($who) !== $version) {
            return false;
        }
        $this->release($who);
        return true;
    }

    /** {@inheritDoc} */
    public function version(Identity $who): int
    {
        return $this->leases[$who->key()]['version'] ?? 0;
    }
}
