<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Console\Command;
use Exhaust\Console\Commands\MakeMigrationCommand;
use Exhaust\DB\Migrations\MigrationRunner;

/** `websocket:table`: escribe en la app una migración que crea (y en `down` borra) las tablas del package. */
final class TableCommand extends Command
{
    public string $signature = 'websocket:table [--path=] [--prefix=]';
    public string $description = 'Creates a migration for the websocket tables';
    public array $help = [
        '--path' => 'Migrations directory (defaults to database/migrations)',
        '--prefix' => 'Table prefix (defaults to ws_); it must match the one given to Services::create',
    ];

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $prefix = (string) ($this->option('prefix') ?: 'ws_');
        // el prefijo se escribe dentro del archivo generado y de las sentencias SQL: solo un identificador simple
        if (!preg_match('/^[a-z][a-z0-9_]{0,30}$/', $prefix)) {
            $this->error('The prefix must be lowercase letters, digits and _, starting with a letter (max 31).');
            return self::FAILURE;
        }
        $dir = $this->option('path') ?: MigrationRunner::defaultPath(function_exists('app') ? (app()->conf->migrations ?? null) : null);
        $file = MakeMigrationCommand::write((string) $dir, 'create_websocket_tables', self::migration($prefix));
        $this->info("Migration created: {$file}");
        return self::SUCCESS;
    }

    /**
     * @param string $prefix Prefijo ya validado.
     * @return string Código del archivo de migración.
     */
    public static function migration(string $prefix): string
    {
        return <<<PHP
<?php

use Exhaust\DB\Migrations\Migration;
use ExhaustWebsocket\Pdo\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (Schema::create('{$prefix}') as \$sql) {
            \$this->schema()->getConnection()->statement(\$sql);
        }
    }

    public function down(): void
    {
        foreach (Schema::drop('{$prefix}') as \$sql) {
            \$this->schema()->getConnection()->statement(\$sql);
        }
    }
};

PHP;
    }
}
