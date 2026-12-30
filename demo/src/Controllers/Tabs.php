<?php

declare(strict_types=1);

namespace Demo\Controllers;

use Exhaust\Response\Response;
use ExhaustWebsocket\Exhaust\TabManagerPresence;
use Seba1rx\TabManager\TabManager;

/**
 * Los endpoints del cliente de `seba1rx/tabmanager` sobre la sesión de exhaust. Los de tabmanager (`/tabmanager/*`)
 * abren su propia sesión de PHP, que no es la de exhaust; por eso la página de tabs los apunta aquí
 * (`window.TABMANAGER_*_URL`). Todos validan el id del tab (UUID v4) antes de tocar la sesión.
 */
final class Tabs
{
    /**
     * @return TabManager El gestor de tabs de la sesión (el `SessionAdminBridge` que arma `bootstrap.php`).
     */
    private function manager(): TabManager
    {
        return app()->sessionManager->tabHandler;
    }

    /**
     * @return string|null Id del tab del cuerpo (`sendBeacon` lo manda como texto, no como JSON), si es válido.
     */
    private function bodyTab(): ?string
    {
        $body = json_decode((string) file_get_contents('php://input'), true);
        $tab = is_array($body) ? ($body['tab_id'] ?? null) : null;
        return is_string($tab) && TabManager::isValidTabId($tab) ? $tab : null;
    }

    /**
     * @return string|null Id del tab de la cabecera `X-TabManager-TabId`, si es válido.
     */
    private function headerTab(): ?string
    {
        $tab = $_SERVER['HTTP_X_TABMANAGER_TABID'] ?? null;
        return is_string($tab) && TabManager::isValidTabId($tab) ? $tab : null;
    }

    /**
     * @return Response Indexa el tab nuevo.
     */
    public function newTab(): Response
    {
        $tab = $this->bodyTab();
        if ($tab !== null) {
            $this->manager()->indexNewTab($tab);
        }
        return Response::json(['status' => 'ok']);
    }

    /**
     * @return Response Latido: el tab sigue vivo.
     */
    public function heartbeat(): Response
    {
        $tab = $this->headerTab();
        if ($tab !== null) {
            $this->manager()->touchTab($tab);
        }
        return Response::json(['status' => 'ok']);
    }

    /**
     * @return Response `beforeunload`: marca el tab como inactivo (también en una recarga).
     */
    public function close(): Response
    {
        $tab = $this->bodyTab();
        if ($tab !== null) {
            $this->manager()->markInactiveTab($tab);
        }
        return Response::json(['status' => 'ok']);
    }

    /**
     * @return Response `{indexed}`: si el tab conserva sus datos en la sesión.
     */
    public function status(): Response
    {
        $tab = $this->headerTab();
        return Response::json(['indexed' => $tab !== null && $this->manager()->isTabIndexed($tab), 'tab_id' => $tab]);
    }

    /**
     * Lo que tabmanager tiene en esta sesión y si la presencia del websocket es confiable ahora (para la página y las
     * pruebas). Solo de la sesión propia.
     *
     * @return Response `{tabs: {id: {active}}, reliable}`
     */
    public function index(): Response
    {
        $tabs = array_map(static fn (array $t): array => ['active' => (bool) $t['is_active']], $this->manager()->debug());
        return Response::json(['tabs' => $tabs === [] ? new \stdClass() : $tabs, 'reliable' => TabManagerPresence::forSession()->isReliable()]);
    }
}
