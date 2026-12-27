<?php

declare(strict_types=1);

namespace Larapix\Core\Services;

use Larapix\Core\Http\RequestContext;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

final class RequestContextProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly RequestContext $context,
    ) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $extra = $record->extra;
        $extra['request_id'] = $this->context->requestId();

        $user = $this->context->user();

        if ($user !== null) {
            $extra['user_id'] = $user->getAuthIdentifier();
        }

        return $record->with(extra: $extra);
    }
}
