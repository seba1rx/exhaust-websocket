<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Ticket;

use ExhaustWebsocket\Contracts\TicketIssuer;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Support\Clock;
use ExhaustWebsocket\Support\SystemClock;

/** Ticket `base64url(json).hmac-sha256`, con el tenant dentro de lo firmado. */
final class HmacTicketIssuer implements TicketIssuer
{
    /**
     * @param string $key Secreto de firma (32 bytes o más).
     * @param int $ttl Vida del ticket en segundos.
     * @param Clock $clock Fuente de la hora.
     * @throws \InvalidArgumentException si la clave es demasiado corta.
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $key,
        private readonly int $ttl = 30,
        private readonly Clock $clock = new SystemClock(),
    ) {
        if (strlen($key) < 32) {
            throw new \InvalidArgumentException('The ticket key must have at least 32 bytes');
        }
    }

    /**
     * El id de tab va dentro del nombre del canal, así que no puede llevar `.` ni `:`.
     *
     * @param mixed $id Valor a comprobar.
     * @return bool true si son 8-64 letras, números o guiones.
     */
    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-zA-Z0-9-]{8,64}$/', $id) === 1;
    }

    /**
     * {@inheritDoc}
     *
     * @throws \InvalidArgumentException si el tab o el dispositivo no tienen un id válido.
     */
    public function issue(Identity $who, string $tab, string $device, int $version): string
    {
        if (!self::validId($tab) || !self::validId($device)) {
            throw new \InvalidArgumentException('Tab and device ids must be 8-64 letters, digits or "-"');
        }
        $body = json_encode([
            'tenant' => $who->tenant,
            'user' => $who->user,
            'tab' => $tab,
            'device' => $device,
            'ver' => $version,
            'exp' => $this->clock->now() + $this->ttl,
            'jti' => bin2hex(random_bytes(12)),
        ], JSON_THROW_ON_ERROR);
        $body = rtrim(strtr(base64_encode($body), '+/', '-_'), '=');
        return $body . '.' . hash_hmac('sha256', $body, $this->key);
    }

    /** {@inheritDoc} */
    public function verify(string $ticket): ?Claims
    {
        [$body, $mac] = explode('.', $ticket, 2) + [1 => ''];
        if (!hash_equals(hash_hmac('sha256', $body, $this->key), $mac)) {
            return null;
        }
        $data = json_decode((string) base64_decode(strtr($body, '-_', '+/'), true), true);
        if (!is_array($data)) {
            return null;
        }
        $who = Identity::tryFrom($data['tenant'] ?? null, $data['user'] ?? null);
        if ($who === null || !self::validId($data['tab'] ?? null) || !self::validId($data['device'] ?? null)
            || !is_int($data['ver'] ?? null) || !is_int($data['exp'] ?? null) || !is_string($data['jti'] ?? null)
            || $data['exp'] < $this->clock->now()) {
            return null;
        }
        return new Claims($who, $data['tab'], $data['device'], $data['ver'], $data['exp'], $data['jti']);
    }
}
