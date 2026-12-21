<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Access;

use ExhaustWebsocket\Contracts\LeaseStore;
use ExhaustWebsocket\Contracts\Server;
use ExhaustWebsocket\Exceptions\ServerUnavailable;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Lease\Lease;
use ExhaustWebsocket\Proxy\ProxyHandler;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Regla de acceso: una credencial en un solo dispositivo y el último login gana.
 * Cortar las conexiones es de mejor esfuerzo: lo que decide es la versión de la credencial, que PHP compara en
 * cada ticket, renovación y petición HTTP; así que una caída de Centrifugo no impide entrar ni salir.
 */
final class AccessService
{
    /**
     * @param LeaseStore $leases Reserva de credencial.
     * @param Server $server Para cortar las conexiones del dispositivo anterior.
     * @param LoggerInterface $logger Registro de fallos al desconectar.
     */
    public function __construct(
        private readonly LeaseStore $leases,
        private readonly Server $server,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param Identity $who Usuario que ya pasó la autenticación de la app.
     * @param string $device Id del dispositivo que entra.
     * @return Lease Versión que debe recordar la sesión, y si se reemplazó a otro dispositivo.
     */
    public function login(Identity $who, string $device): Lease
    {
        $lease = $this->leases->claim($who, $device);
        if ($lease->replaced) {
            $this->disconnect($who, 'session_replaced');
        }
        return $lease;
    }

    /**
     * @param Identity $who Usuario que sale.
     * @param int|null $version Versión que recuerda la sesión que sale. Si ya no es la vigente (otro dispositivo tomó
     *        la credencial), no se hace nada: esa sesión no puede botar al dispositivo que sí es el vigente.
     * @return void Sube la versión y corta sus conexiones.
     */
    public function logout(Identity $who, ?int $version = null): void
    {
        if ($version === null) {
            $this->leases->release($who);
        } elseif (!$this->leases->releaseIf($who, $version)) {
            return;
        }
        $this->disconnect($who, 'logout');
    }

    /**
     * @param Identity $who Usuario.
     * @param int $version Versión que recuerda la sesión HTTP.
     * @return bool false si otro dispositivo tomó la credencial o el usuario salió: la sesión HTTP ya no vale.
     */
    public function isCurrent(Identity $who, int $version): bool
    {
        return $version === $this->leases->version($who);
    }

    /**
     * @param Identity $who Usuario.
     * @param string $reason Motivo que recibe el cliente.
     * @return void
     */
    private function disconnect(Identity $who, string $reason): void
    {
        try {
            $this->server->disconnect($who->key(), ProxyHandler::SESSION_REPLACED, $reason);
        } catch (ServerUnavailable $e) {
            $this->logger->warning('Could not disconnect; the credential version already locks the old device out', ['error' => $e->getMessage()]);
        }
    }
}
