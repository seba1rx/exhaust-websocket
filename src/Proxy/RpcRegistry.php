<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Proxy;

/** Lista cerrada de métodos que el navegador puede invocar en PHP. Lo que no esté registrado responde 404. */
final class RpcRegistry
{
    /** @var array<string, callable(RpcContext, array<string, mixed>): mixed> */
    private array $methods = [];

    /**
     * @param string $name Nombre del método.
     * @param callable(RpcContext, array<string, mixed>): mixed $handler Recibe el contexto verificado y los datos
     *        (no confiables); lo que devuelve se envía al navegador.
     * @return $this
     */
    public function register(string $name, callable $handler): self
    {
        $this->methods[$name] = $handler;
        return $this;
    }

    /**
     * @param string $name Nombre del método.
     * @return callable(RpcContext, array<string, mixed>): mixed|null
     */
    public function find(string $name): ?callable
    {
        return $this->methods[$name] ?? null;
    }
}
