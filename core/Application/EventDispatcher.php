<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

use Closure;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Str;

/**
 * Illuminate Dispatcher extension supporting priority-prepended wildcard listeners
 * that execute before model-specific or standard listeners (preventing halting
 * observers from bypassing framework preconditions or lifecycle hooks).
 */
final class EventDispatcher extends Dispatcher
{
    /** @var array<string, list<Closure>> */
    private array $prependedWildcards = [];

    /** @var array<string, list<Closure>> */
    private array $prependedWildcardsCache = [];

    public function prependWildcard(string $pattern, Closure $listener): void
    {
        $this->prependedWildcards[$pattern][] = $listener;
        $this->prependedWildcardsCache = [];
    }

    /**
     * @return array<int, Closure>
     */
    public function getListeners($eventName): array
    {
        $prepended = $this->prependedWildcardsCache[$eventName] ?? $this->resolvePrependedWildcards($eventName);
        $standard = parent::getListeners($eventName);

        return $prepended === [] ? $standard : [...$prepended, ...$standard];
    }

    public function hasWildcardListeners($eventName): bool
    {
        foreach (array_keys($this->prependedWildcards) as $pattern) {
            if (Str::is($pattern, $eventName)) {
                return true;
            }
        }

        return parent::hasWildcardListeners($eventName);
    }

    public function forget($event): void
    {
        parent::forget($event);

        if (str_contains($event, '*')) {
            unset($this->prependedWildcards[$event]);
        }

        $this->prependedWildcardsCache = [];
    }

    /**
     * @return list<Closure>
     */
    private function resolvePrependedWildcards(string $eventName): array
    {
        $matched = [];

        foreach ($this->prependedWildcards as $pattern => $listeners) {
            if (Str::is($pattern, $eventName)) {
                foreach ($listeners as $listener) {
                    $matched[] = $this->makeListener($listener, true);
                }
            }
        }

        return $this->prependedWildcardsCache[$eventName] = $matched;
    }
}
