import { defineConfig } from '@playwright/test';
import path from 'node:path';

// La demo sobre el package, con puertos y estado propios. Necesita WS_DB_DSN, WS_DB_USER y WS_DB_PASSWORD
// (solo las bases exhaust_websocket_test o engeen_test: las pruebas vacían las tablas).
const env = {
    E2E_TARGET: 'demo',
    APP_PORT: '8195',
    WS_PORT: '8548',
    WS_INTERNAL_PORT: '8549',
    WS_VAR_DIR: path.resolve('var/demo-test'),
    WS_PING_INTERVAL: '3s',
    WS_PONG_TIMEOUT: '2s',
    WS_REFRESH_SECONDS: '4',
    WS_TAB_GRACE_SECONDS: '16',
    // plazo de la limpieza de tabmanager (autoCleanupTabs): corto para las pruebas
    WS_DEMO_TAB_CLEANUP: '3',
};
Object.assign(process.env, env);

export default defineConfig({
    testDir: 'tests/e2e',
    workers: 1,
    timeout: 60_000,
    use: { baseURL: 'http://localhost:8195', ignoreHTTPSErrors: true },
    webServer: {
        command: 'bin/start-demo.sh',
        url: 'http://localhost:8195/',
        env: { ...env, ...Object.fromEntries(['WS_DB_DSN', 'WS_DB_USER', 'WS_DB_PASSWORD'].map((k) => [k, process.env[k] ?? ''])) },
        reuseExistingServer: false,
        gracefulShutdown: { signal: 'SIGTERM', timeout: 3000 },
    },
});
