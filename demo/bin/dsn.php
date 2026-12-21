<?php

declare(strict_types=1);

/**
 * Nombre de la base de un DSN de PDO, o null si no hay exactamente una clave `dbname`.
 * Un DSN con `dbname` repetido es ambiguo (PDO usaría la última) y se rechaza.
 */
function dsnDatabase(string $dsn): ?string
{
    $names = [];
    foreach (explode(';', substr($dsn, (int) strpos($dsn, ':') + 1)) as $pair) {
        [$key, $value] = explode('=', $pair, 2) + [1 => ''];
        if (strtolower(trim($key)) === 'dbname') {
            $names[] = trim($value);
        }
    }
    return count($names) === 1 ? $names[0] : null;
}
