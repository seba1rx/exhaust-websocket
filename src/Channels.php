<?php

declare(strict_types=1);

namespace ExhaustWebsocket;

/** Nombres de canal. Los asigna el servidor al conectar; el navegador no elige ninguno. */
final class Channels
{
    /**
     * @param string $tenant Tenant.
     * @return string Canal que reciben todos los usuarios del tenant.
     */
    public static function tenant(string $tenant): string
    {
        return "tenant:{$tenant}";
    }

    /**
     * @param Identity $who Usuario.
     * @return string Canal de todas las conexiones del usuario.
     */
    public static function user(Identity $who): string
    {
        return 'user:' . $who->key();
    }

    /**
     * @param Identity $who Usuario.
     * @param string $tab Id del tab (sin punto: lo valida el emisor del ticket).
     * @return string Canal de un solo tab.
     */
    public static function tab(Identity $who, string $tab): string
    {
        return 'tab:' . $who->key() . ".{$tab}";
    }
}
