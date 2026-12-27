<?php

declare(strict_types=1);

namespace Tests\Fixtures;

final class LifecycleTracker
{
    /** @var list<string> */
    public static array $events = [];
}
