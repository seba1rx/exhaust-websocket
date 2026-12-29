<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Pdo;

/** Tablas del package (MySQL/MariaDB). Una migración de la app las ejecuta; el package no migra por su cuenta. */
final class Schema
{
    /**
     * El prefijo se interpola en el SQL: solo minúsculas, dígitos y `_`, empezando por letra (máx. 31).
     *
     * @param string $prefix Prefijo de las tablas.
     * @return void
     * @throws \InvalidArgumentException Si no cumple.
     */
    public static function checkPrefix(string $prefix): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,30}$/D', $prefix) !== 1) {
            throw new \InvalidArgumentException('The table prefix must be lowercase letters, digits and _, starting with a letter (max 31).');
        }
    }

    /**
     * @param string $prefix Prefijo de las tablas.
     * @return list<string> Sentencias `CREATE TABLE IF NOT EXISTS`, en orden.
     */
    public static function create(string $prefix = 'ws_'): array
    {
        self::checkPrefix($prefix);
        return [
            "CREATE TABLE IF NOT EXISTS {$prefix}leases (
                user_key VARCHAR(130) NOT NULL PRIMARY KEY,
                version INT UNSIGNED NOT NULL DEFAULT 0,
                device VARCHAR(64) NULL
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS {$prefix}calls (
                id CHAR(32) NOT NULL PRIMARY KEY,
                user_key VARCHAR(130) NOT NULL,
                client VARCHAR(100) NOT NULL,
                expires_at BIGINT UNSIGNED NOT NULL,
                replied TINYINT(1) NOT NULL DEFAULT 0,
                result MEDIUMTEXT NULL,
                INDEX {$prefix}calls_expires (expires_at)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS {$prefix}tabs (
                user_key VARCHAR(130) NOT NULL,
                tab VARCHAR(64) NOT NULL,
                device VARCHAR(64) NOT NULL,
                last_seen BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (user_key, tab),
                INDEX {$prefix}tabs_seen (last_seen)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS {$prefix}used_tickets (
                id CHAR(24) NOT NULL PRIMARY KEY,
                expires_at BIGINT UNSIGNED NOT NULL,
                INDEX {$prefix}used_tickets_expires (expires_at)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS {$prefix}outbox (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                channel VARCHAR(250) NOT NULL,
                payload MEDIUMTEXT NOT NULL,
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                available_at BIGINT UNSIGNED NOT NULL,
                INDEX {$prefix}outbox_due (available_at)
            ) ENGINE=InnoDB",
        ];
    }

    /**
     * @param string $prefix Prefijo de las tablas.
     * @return list<string> Sentencias `DROP TABLE IF EXISTS`.
     */
    public static function drop(string $prefix = 'ws_'): array
    {
        self::checkPrefix($prefix);
        return array_map(static fn (string $t): string => "DROP TABLE IF EXISTS {$prefix}{$t}", ['leases', 'calls', 'outbox', 'tabs', 'used_tickets']);
    }
}
