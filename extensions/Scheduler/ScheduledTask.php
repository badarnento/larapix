<?php

declare(strict_types=1);

namespace Larapix\Extensions\Scheduler;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class ScheduledTask
{
    /**
     * @param  Closure(): void  $callback
     */
    public function __construct(
        public string $name,
        public string $expression,
        private Closure $callback,
    ) {}

    public function isDue(DateTimeImmutable $now): bool
    {
        $parts = preg_split('/\s+/', trim($this->expression));

        if (! is_array($parts) || count($parts) !== 5) {
            throw new InvalidArgumentException(sprintf(
                'Invalid 5-field cron expression "%s" for task "%s".',
                $this->expression,
                $this->name,
            ));
        }

        $values = [
            (int) $now->format('i'), // minute 0-59
            (int) $now->format('G'), // hour 0-23
            (int) $now->format('j'), // day of month 1-31
            (int) $now->format('n'), // month 1-12
            (int) $now->format('w'), // day of week 0-6
        ];

        foreach ($parts as $index => $field) {
            if (! $this->fieldMatches($field, $values[$index])) {
                return false;
            }
        }

        return true;
    }

    public function run(): void
    {
        ($this->callback)();
    }

    private function fieldMatches(string $field, int $value): bool
    {
        if ($field === '*') {
            return true;
        }

        foreach (explode(',', $field) as $segment) {
            if (str_starts_with($segment, '*/')) {
                $step = (int) substr($segment, 2);

                if ($step > 0 && $value % $step === 0) {
                    return true;
                }

                continue;
            }

            if (str_contains($segment, '-')) {
                [$start, $end] = explode('-', $segment, 2);

                if (is_numeric($start) && is_numeric($end) && $value >= (int) $start && $value <= (int) $end) {
                    return true;
                }

                continue;
            }

            if (is_numeric($segment) && (int) $segment === $value) {
                return true;
            }
        }

        return false;
    }
}
