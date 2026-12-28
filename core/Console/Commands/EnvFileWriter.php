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

        $contents = '';

        if (is_file($envPath)) {
            $read = file_get_contents($envPath);

            if ($read === false) {
                $output->writeln(sprintf('<error>Unable to read "%s".</error>', $envPath));

                return Command::FAILURE;
            }

            $contents = $read;
        } elseif (is_file($examplePath)) {
            $read = file_get_contents($examplePath);

            if ($read === false) {
                $output->writeln(sprintf('<error>Unable to read "%s".</error>', $examplePath));

                return Command::FAILURE;
            }

            $contents = $read;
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

            $nextContents = $updated;
        } else {
            $suffix = ($contents !== '' && ! str_ends_with($contents, "\n")) ? "\n" : '';
            $nextContents = $contents . $suffix . $envKey . '=' . $value . "\n";
        }

        if (! self::writeAtomically($envPath, $nextContents)) {
            $output->writeln(sprintf('<error>Failed to securely write "%s".</error>', $envPath));

            return Command::FAILURE;
        }

        $output->writeln(sprintf('<info>%s set successfully in .env.</info>', $envKey));

        return Command::SUCCESS;
    }

    private static function writeAtomically(string $envPath, string $contents): bool
    {
        $temp = $envPath . '.tmp.' . bin2hex(random_bytes(8));
        $handle = @fopen($temp, 'xb');

        if ($handle === false) {
            return false;
        }

        $ok = false;

        try {
            if (! @chmod($temp, 0600)) {
                return false;
            }

            $written = fwrite($handle, $contents);

            if ($written === false || $written !== strlen($contents) || ! fflush($handle)) {
                return false;
            }

            $ok = true;
        } finally {
            fclose($handle);

            if (! $ok) {
                @unlink($temp);
            }
        }

        if (! @rename($temp, $envPath)) {
            @unlink($temp);

            return false;
        }

        @chmod($envPath, 0600);

        return true;
    }
}
