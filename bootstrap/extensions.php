<?php

declare(strict_types=1);

use Larapi\Extensions\Filesystem\FilesystemExtension;
use Larapi\Extensions\Queue\QueueExtension;
use Larapi\Extensions\Redis\RedisExtension;
use Larapi\Extensions\Scheduler\SchedulerExtension;

return [
    SchedulerExtension::class,
    FilesystemExtension::class,
    QueueExtension::class,
    RedisExtension::class,
];
