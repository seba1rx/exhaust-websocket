import { defineConfig } from '@playwright/test';
import path from 'node:path';

// puertos y estado propios: no toca una demo que esté corriendo
const env = {
    APP_PORT: '8190',
    WS_PORT: '8543',
    WS_INTERNAL_PORT: '8544',
    WS_VAR_DIR: path.resolve('var/test'),
    WS_PING_INTERVAL: '3s',
    WS_PONG_TIMEOUT: '2s',
    WS_REFRESH_SECONDS: '4',
};
Object.assign(process.env, env);

export default defineConfig({
    testDir: 'tests/e2e',
    // tabmanager y php-fpm: solo la demo sobre el package
    testIgnore: ['**/tabmanager.spec.js', '**/flush-after-response.spec.js'],
    workers: 1,
    timeout: 60_000,
    use: { baseURL: 'http://localhost:8190', ignoreHTTPSErrors: true },
    webServer: {
        command: 'rm -f var/test/state.json && bin/start.sh',
        url: 'http://localhost:8190/',
        env,
        reuseExistingServer: false,
        gracefulShutdown: { signal: 'SIGTERM', timeout: 3000 },
    },
});
