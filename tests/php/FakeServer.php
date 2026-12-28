<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Contracts\Server;
use ExhaustWebsocket\Exceptions\ServerUnavailable;

/** Centrifugo falso: registra lo que recibe y puede simular que está caído. */
final class FakeServer implements Server
{
    public bool $down = false;
    /** @var list<array{string, array<string, mixed>}> */
    public array $published = [];
    /** @var list<array{string, int, string}> */
    public array $disconnected = [];
    /** @var array<string, array<string, array{tab: string, device: string}>> */
    public array $presence = [];

    /** {@inheritDoc} */
    public function publish(string $channel, array $data): void
    {
        $this->guard();
        $this->published[] = [$channel, $data];
    }

    /** {@inheritDoc} */
    public function presence(string $channel): array
    {
        $this->guard();
        return $this->presence[$channel] ?? [];
    }

    /** {@inheritDoc} */
    public function disconnect(string $user, int $code, string $reason): void
    {
        $this->guard();
        $this->disconnected[] = [$user, $code, $reason];
    }

    /** @var int Conexiones que informa `info()`. */
    public int $clients = 0;

    /** {@inheritDoc} */
    public function info(float $timeout = 3.0): array
    {
        $this->guard();
        return ['nodes' => 1, 'clients' => $this->clients];
    }

    /** @return void */
    private function guard(): void
    {
        if ($this->down) {
            throw new ServerUnavailable('Centrifugo down');
        }
    }
}
