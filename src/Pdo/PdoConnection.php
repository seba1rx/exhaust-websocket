<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Pdo;

/**
 * Lo que comparten los almacenes PDO: la conexión se abre en el primer uso, así que un connect con un ticket falso (que se
 * rechaza antes de tocar la base) no abre ninguna. Quien lo use declara `private readonly \PDO|\Closure $source`.
 * Cada almacén memoiza por su cuenta: con un closure suelto, cada uno abre su conexión; para compartir una (el outbox
 * transaccional la necesita) pase el closure por `Services::create`, que la memoiza, o la misma `\PDO`.
 *
 * @property-read \PDO|\Closure $source
 */
trait PdoConnection
{
    private ?\PDO $resolved = null;

    /** @return \PDO La conexión, abierta si hacía falta. */
    private function pdo(): \PDO
    {
        return $this->resolved ??= $this->source instanceof \Closure ? ($this->source)() : $this->source;
    }
}