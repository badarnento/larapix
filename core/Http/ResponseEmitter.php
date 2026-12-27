<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

use Symfony\Component\HttpFoundation\Response;

final class ResponseEmitter
{
    public function emit(Response $response): void
    {
        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        $response->send();
    }
}
