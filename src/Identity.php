<?php

declare(strict_types=1);

namespace ExhaustWebsocket;

use ExhaustWebsocket\Exceptions\InvalidIdentity;

/**
 * Quién es el usuario conectado: su tenant y su id dentro del tenant.
 *
 * El id global es `tenant.usuario`. El punto separa, así que ninguna de las dos partes puede contenerlo: con
 * partes libres, `a.b`+`c` y `a`+`b.c` compartirían id, reserva de credencial y canales.
 */
final readonly class Identity
{
    /** Letras, números, guion y guion bajo; sin `.` ni `:` (separadores de id y de canal). */
    private const PART = '/^[a-zA-Z0-9_-]{1,64}$/';

    /**
     * @param string $tenant Tenant (empresa) del usuario.
     * @param string $user Id del usuario dentro del tenant.
     * @throws InvalidIdentity cuando alguna parte tiene caracteres no permitidos.
     */
    public function __construct(public string $tenant, public string $user)
    {
        if (preg_match(self::PART, $tenant) !== 1 || preg_match(self::PART, $user) !== 1) {
            throw new InvalidIdentity('Tenant and user may only hold letters, digits, "-" and "_" (1-64 characters)');
        }
    }

    /**
     * Construye desde valores no confiables (p. ej. un id numérico o lo que mande un formulario).
     *
     * @param mixed $tenant Valor del tenant.
     * @param mixed $user Valor del usuario.
     * @return self|null null si alguna parte no es texto o número válido.
     */
    public static function tryFrom(mixed $tenant, mixed $user): ?self
    {
        $text = static fn (mixed $v): ?string => is_string($v) || is_int($v) ? (string) $v : null;
        $tenant = $text($tenant);
        $user = $text($user);
        if ($tenant === null || $user === null) {
            return null;
        }
        try {
            return new self($tenant, $user);
        } catch (InvalidIdentity) {
            return null;
        }
    }

    /**
     * Reconstruye desde el id global `tenant.usuario`.
     *
     * @param string $key Id global.
     * @return self|null null si no tiene exactamente un punto o alguna parte no es válida.
     */
    public static function fromKey(string $key): ?self
    {
        $parts = explode('.', $key);
        return count($parts) === 2 ? self::tryFrom($parts[0], $parts[1]) : null;
    }

    /**
     * Id global, el que Centrifugo recibe como `user`.
     *
     * @return string `tenant.usuario`
     */
    public function key(): string
    {
        return "{$this->tenant}.{$this->user}";
    }
}
