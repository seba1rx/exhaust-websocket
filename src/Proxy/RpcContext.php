<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Proxy;

use ExhaustWebsocket\Identity;

/** Quién llama a un método RPC. Todo sale de la conexión ya autenticada, nunca del cuerpo de la llamada. */
final readonly class RpcContext
{
    /**
     * @param Identity $who Usuario de la conexión.
     * @param string $tab Id del tab.
     * @param string $client Id de la conexión.
     */
    public function __construct(public Identity $who, public string $tab, public string $client)
    {
    }
}
