<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

enum RuntimeMode: string
{
    case Http = 'http';
    case Console = 'console';
    case QueueWorker = 'queue_worker';
    case Scheduler = 'scheduler';
}
