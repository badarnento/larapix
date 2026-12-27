<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

final class EnvFileWriter
{
    public static function writeKey(
        string $basePath,
        string $envKey,
        string $value,
        bool $force,
        OutputInterface $output,
    ): int {
        $envPath = rtrim($basePath, '/') . '/.env';
        $examplePath = rtrim($basePath, '/') . '/.env.example';

        if (! is_file($envPath)) {
            if (is_file($examplePath)) {
                copy($examplePath, $envPath);
            } else {
                file_put_contents($envPath, '');
            }
        }

        $contents = file_get_contents($envPath);

        if ($contents === false) {
            $output->writeln(sprintf('<error>Unable to read "%s".</error>', $envPath));

            return Command::FAILURE;
        }

        $pattern = '/^' . preg_quote($envKey, '/') . '=(.*)$/m';

        if (preg_match($pattern, $contents, $matches) === 1) {
            $existing = trim($matches[1]);

            if ($existing !== '' && ! $force) {
                $output->writeln(sprintf('<comment>%s is already set in .env. Use --force to overwrite.</comment>', $envKey));

                return Command::SUCCESS;
            }

            $updated = preg_replace($pattern, $envKey . '=' . $value, $contents, 1);

            if (! is_string($updated)) {
                $output->writeln(sprintf('<error>Failed to update %s in .env.</error>', $envKey));

                return Command::FAILURE;
            }

            file_put_contents($envPath, $updated, LOCK_EX);
        } else {
            $suffix = ($contents !== '' && ! str_ends_with($contents, "\n")) ? "\n" : '';
            file_put_contents($envPath, $contents . $suffix . $envKey . '=' . $value . "\n", LOCK_EX);
        }

        $output->writeln(sprintf('<info>%s set successfully in .env.</info>', $envKey));

        return Command::SUCCESS;
    }
}
