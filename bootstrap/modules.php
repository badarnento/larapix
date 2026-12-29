<?php

declare(strict_types=1);

$basePath = dirname(__DIR__);

return [
    $basePath . '/app/Modules/Health/module.php',
    $basePath . '/app/Modules/Auth/module.php',
    $basePath . '/app/Modules/User/module.php',
    $basePath . '/app/Modules/AuditTrails/module.php',
    $basePath . '/app/Modules/Codebook/module.php',
    $basePath . '/app/Modules/SystemSettings/module.php',
];
