<?php

declare(strict_types=1);

namespace Larapix\Core\Extension;

use RuntimeException;

final class ExtensionNotEnabledException extends RuntimeException
{
    public function __construct(
        private readonly string $extensionName,
        ?string $message = null,
    ) {
        parent::__construct(
            $message ?? sprintf(
                'Extension "%s" is not enabled. Enable it in config/features.php before resolving its services.',
                $extensionName,
            ),
        );
    }

    public function extensionName(): string
    {
        return $this->extensionName;
    }
}
