<?php

declare(strict_types=1);

namespace Larapix\Extensions\Scheduler;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class ScheduledTask
{
    /** @var list<array{0: int, 1: int}> */
    private const BOUNDS = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 6]];

    /** @var list<string> */
    private array $fields;

    /**
     * @param  Closure(): void  $callback
     */
    public function __construct(
        public string $name,
        public string $expression,
        private Closure $callback,
    ) {
        $parts = preg_split('/\s+/', trim($expression));

        if (! is_array($parts) || count($parts) !== 5) {
            throw new InvalidArgumentException(sprintf(
                'Invalid 5-field cron expression "%s" for task "%s".',
                $this->expression,
                $this->name,
            ));
        }

        foreach ($parts as $index => $field) {
            if ($field === '*') {
                continue;
            }

            [$min, $max] = self::BOUNDS[$index];
            foreach (explode(',', $field) as $segment) {
                if (preg_match('~^\*/([1-9][0-9]*)$~D', $segment, $stepMatch)) {
                    $step = (int) $stepMatch[1];
                    if ($step <= $max) {
                        continue;
                    }
                }
                if (preg_match('/^([0-9]+)(?:-([0-9]+))?$/D', $segment, $range)) {
                    $start = (int) $range[1];
                    $end = (int) ($range[2] ?? $start);
                    if ($start >= $min && $end <= $max && $start <= $end) {
                        continue;
                    }
                }
                throw new InvalidArgumentException(sprintf('Unsupported cron field "%s" for task "%s".', $field, $name));
            }
        }
        $this->fields = $parts;
    }

    public function isDue(DateTimeImmutable $now): bool
    {
        $values = [
            (int) $now->format('i'), // minute 0-59
            (int) $now->format('G'), // hour 0-23
            (int) $now->format('j'), // day of month 1-31
            (int) $now->format('n'), // month 1-12
            (int) $now->format('w'), // day of week 0-6
        ];

        foreach ($this->fields as $index => $field) {
            if (! $this->fieldMatches($field, $values[$index], self::BOUNDS[$index][0])) {
                return false;
            }
        }

        return true;
    }

    public function run(): void
    {
        ($this->callback)();
    }

    private function fieldMatches(string $field, int $value, int $min): bool
    {
        if ($field === '*') {
            return true;
        }

        foreach (explode(',', $field) as $segment) {
            if (str_starts_with($segment, '*/')) {
                $step = (int) substr($segment, 2);

                if (($value - $min) % $step === 0) {
                    return true;
                }

                continue;
            }

            if (str_contains($segment, '-')) {
                [$start, $end] = explode('-', $segment, 2);

                if ($value >= (int) $start && $value <= (int) $end) {
                    return true;
                }

                continue;
            }

            if ((int) $segment === $value) {
                return true;
            }
        }

        return false;
    }
}
