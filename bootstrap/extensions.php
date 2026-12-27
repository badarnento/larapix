<?php

declare(strict_types=1);

use Larapix\Extensions\Filesystem\FilesystemExtension;
use Larapix\Extensions\Queue\QueueExtension;
use Larapix\Extensions\Redis\RedisExtension;
use Larapix\Extensions\Scheduler\SchedulerExtension;

return [
    SchedulerExtension::class,
    FilesystemExtension::class,
    QueueExtension::class,
    RedisExtension::class,
];
