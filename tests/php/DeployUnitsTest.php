<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use PHPUnit\Framework\TestCase;

/** Las unidades de `deploy/systemd/`: las garantías que no deben perderse al editarlas, y que `systemd` las acepte. */
final class DeployUnitsTest extends TestCase
{
    private const DIR = __DIR__ . '/../../deploy/systemd';

    /**
     * @param string $file Nombre del archivo.
     * @return array<string, array<string, list<string>>> Sección => clave => valores (una clave puede repetirse).
     */
    private function unit(string $file): array
    {
        $out = [];
        $section = '';
        foreach (file(self::DIR . '/' . $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (preg_match('/^\[(\w+)\]$/', $line, $m)) {
                $section = $m[1];
                continue;
            }
            [$key, $value] = explode('=', $line, 2) + [1 => ''];
            $out[$section][$key][] = $value;
        }
        return $out;
    }

    public function testCentrifugoRestartsItselfAndHasRoomForEveryConnection(): void
    {
        $s = $this->unit('centrifugo.service')['Service'];

        $this->assertSame(['always'], $s['Restart'], 'se levanta solo tras una muerte brusca');
        $this->assertGreaterThanOrEqual(2, (int) $s['RestartSec'][0]);
        // una conexión es un descriptor de archivo; 5.000 conexiones (P1) piden ~10.000 con los de la API
        $this->assertGreaterThanOrEqual(20_000, (int) $s['LimitNOFILE'][0]);
        $this->assertSame(['centrifugo'], $s['User'], 'nunca como root');
        $unit = $this->unit('centrifugo.service')['Unit'];
        $this->assertNotEmpty($unit['StartLimitBurst'], 'una configuración rota no se reinicia para siempre');
        $this->assertNotEmpty($unit['StartLimitIntervalSec']);
    }

    public function testCentrifugoDoesNotStartWithAnInvalidConfigurationAndKeepsSecretsOffTheCommandLine(): void
    {
        $s = $this->unit('centrifugo.service')['Service'];

        $config = preg_replace('/^.* -c /', '', $s['ExecStart'][0]);
        $this->assertStringContainsString("checkconfig -c {$config}", $s['ExecStartPre'][0], 'comprueba el mismo archivo que usa');
        // los secretos viven en el archivo de configuración (0640), no en `ps` ni en el journal
        $this->assertDoesNotMatchRegularExpression('/key|secret|token|password/i', $s['ExecStart'][0]);
        $this->assertArrayNotHasKey('Environment', $s);
        $this->assertArrayNotHasKey('EnvironmentFile', $s);
    }

    public function testCentrifugoIsSandboxed(): void
    {
        $s = $this->unit('centrifugo.service')['Service'];

        $this->assertSame(['yes'], $s['NoNewPrivileges']);
        $this->assertSame([''], $s['CapabilityBoundingSet'], 'sin capacidades: usa un puerto alto');
        $this->assertSame(['strict'], $s['ProtectSystem']);
        $this->assertSame(['yes'], $s['ProtectHome']);
        $this->assertSame(['yes'], $s['PrivateTmp']);
        $this->assertSame('AF_INET AF_INET6 AF_UNIX', $s['RestrictAddressFamilies'][0]);
        $this->assertSame(['0077'], $s['UMask']);
    }

    public function testTheMaintenanceTimerRunsEveryMinuteAndAPassCannotOverlapTheNext(): void
    {
        $timer = $this->unit('exhaust-websocket-maintain.timer');
        $service = $this->unit('exhaust-websocket-maintain.service')['Service'];

        $this->assertSame(['minutely'], $timer['Timer']['OnCalendar']);
        $this->assertSame(['exhaust-websocket-maintain.service'], $timer['Timer']['Unit']);
        $this->assertSame(['oneshot'], $service['Type'], 'un oneshot activo no se vuelve a lanzar: no se solapa');
        $this->assertLessThan(60, (int) $service['TimeoutStartSec'][0]);
        $this->assertStringEndsWith('websocket:maintain', $service['ExecStart'][0]);
        $this->assertNotSame(['root'], $service['User'] ?? ['root']);
        $this->assertSame(['timers.target'], $timer['Install']['WantedBy']);
    }

    public function testSystemdAcceptsEveryDirectiveOfTheUnits(): void
    {
        $analyze = trim((string) shell_exec('command -v systemd-analyze 2>/dev/null'));
        if ($analyze === '') {
            $this->markTestSkipped('systemd-analyze is not installed: unit syntax not verified');
        }
        // copia con rutas y usuario que existen aquí: se validan las directivas, no la instalación
        $dir = sys_get_temp_dir() . '/ws-units-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $me = trim((string) shell_exec('id -un'));
        $group = trim((string) shell_exec('id -gn'));
        $files = [];
        foreach (glob(self::DIR . '/*') ?: [] as $path) {
            $text = (string) file_get_contents($path);
            $text = str_replace(['/usr/local/bin/centrifugo', '/usr/bin/php', 'WorkingDirectory=/var/www/app'], ['/usr/bin/true', '/usr/bin/true', 'WorkingDirectory=/tmp'], $text);
            $text = (string) preg_replace(['/^User=.*$/m', '/^Group=.*$/m'], ["User={$me}", "Group={$group}"], $text);
            file_put_contents($files[] = $dir . '/' . basename($path), $text);
        }

        try {
            exec($analyze . ' verify ' . implode(' ', array_map('escapeshellarg', $files)) . ' 2>&1', $output, $code);
            $this->assertSame([], $output, implode("\n", $output));
            $this->assertSame(0, $code);
        } finally {
            array_map('unlink', $files);
            rmdir($dir);
        }
    }
}
