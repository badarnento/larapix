<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Application\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class MakeMigrationCommand extends Command
{
    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct('make:migration');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new driver-aware database migration file under database/migrations/')
            ->addArgument('name', InputArgument::REQUIRED, 'Migration snake_case name (e.g. create_products_table)')
            ->addOption('table', null, InputOption::VALUE_REQUIRED, 'Optional table name for schema stub')
            ->addOption('schema', 's', InputOption::VALUE_REQUIRED, 'Logical database schema (master, credentials, system, or custom)', 'master');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawName = $input->getArgument('name');

        if (! is_string($rawName) || preg_match('/^[a-z][a-z0-9_]*$/', $rawName) !== 1) {
            $output->writeln('<error>Migration name must be snake_case starting with a letter (e.g. create_products_table).</error>');

            return Command::FAILURE;
        }

        $tableOpt = $input->getOption('table');
        $table = is_string($tableOpt) && $tableOpt !== ''
            ? $tableOpt
            : $this->inferTableName($rawName);

        $schemaOpt = $input->getOption('schema');
        $schema = is_string($schemaOpt) && trim($schemaOpt) !== '' ? trim($schemaOpt) : 'master';

        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $schema) !== 1) {
            $output->writeln('<error>Schema name must be a valid SQL identifier (letters, digits, underscores).</error>');

            return Command::FAILURE;
        }

        $schemaExpr = match ($schema) {
            'master' => 'SchemaResolver::MASTER',
            'credentials' => 'SchemaResolver::CREDENTIALS',
            'system' => 'SchemaResolver::SYSTEM',
            default => "'" . $schema . "'",
        };

        $migrationsDir = $this->app->basePath('database/migrations');

        if (! is_dir($migrationsDir)) {
            mkdir($migrationsDir, 0775, true);
        }

        $fileName = date('Y_m_d_His') . '_' . $rawName . '.php';
        $path = $migrationsDir . '/' . $fileName;

        $stub = <<<PHP
<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Larapix\Core\Database\Migration;
use Larapix\Core\Database\SchemaResolver;

return new class extends Migration {
    public function up(): void
    {
        \$this->ensureSchema({$schemaExpr});

        \$this->schema()->create(\$this->table({$schemaExpr}, '{$table}'), static function (Blueprint \$table): void {
            \$table->id();
            \$table->timestamps();
        });
    }

    public function down(): void
    {
        \$this->schema()->dropIfExists(\$this->table({$schemaExpr}, '{$table}'));
    }
};

PHP;

        file_put_contents($path, $stub);
        $output->writeln('<info>Created migration:</info> ' . $path);

        return Command::SUCCESS;
    }

    private function inferTableName(string $migrationName): string
    {
        if (preg_match('/^create_([a-z0-9_]+)_table$/', $migrationName, $matches) === 1) {
            return $matches[1];
        }

        return $migrationName;
    }
}
