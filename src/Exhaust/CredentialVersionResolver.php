<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Tenancy\Tenant;
use ExhaustWebsocket\Identity;

/**
 * Resolutor para `RequireCredentialVersion`: la versión vigente de la credencial del usuario en su tenant.
 *
 *   ->middleware('credentials:ExhaustWebsocket\Exhaust\CredentialVersionResolver')
 *
 * Ponerlo después de `ResolveTenant`, que fija el tenant desde la sesión.
 */
final class CredentialVersionResolver
{
    /**
     * @param int|string $userId Id del usuario de la sesión.
     * @return int|null La versión vigente, o null si no hay tenant o el id no es válido (la sesión se cierra).
     */
    public function __invoke(int|string $userId): ?int
    {
        $who = Tenant::has() ? Identity::tryFrom(Tenant::id(), $userId) : null;
        return $who === null ? null : Websocket::services()->leases->version($who);
    }
}
