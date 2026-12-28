<?php

declare(strict_types=1);

use Larapix\Core\Application\Application;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\ResponseEmitter;
use Larapix\Core\Runtime\FrankenPhpWorkerRuntime;

require dirname(__DIR__) . '/vendor/autoload.php';

$basePath = dirname(__DIR__);
$coldIterations = 50;
$workerIterations = 1000;

/**
 * @param  list<float>  $samplesMs
 * @return array{mean_ms: float, p50_ms: float, p95_ms: float, p99_ms: float, min_ms: float, max_ms: float}
 */
function summarize(array $samplesMs): array
{
    sort($samplesMs);
    $count = count($samplesMs);

    return [
        'mean_ms' => round(array_sum($samplesMs) / $count, 3),
        'p50_ms' => round($samplesMs[(int) floor(($count - 1) * 0.50)], 3),
        'p95_ms' => round($samplesMs[(int) floor(($count - 1) * 0.95)], 3),
        'p99_ms' => round($samplesMs[(int) floor(($count - 1) * 0.99)], 3),
        'min_ms' => round($samplesMs[0], 3),
        'max_ms' => round($samplesMs[$count - 1], 3),
    ];
}

// Fresh Application instances in one CLI process. Only the first sample pays initial class loading.
$coldSamples = [];

for ($i = 0; $i < $coldIterations; $i++) {
    $start = hrtime(true);

    /** @var Application $app */
    $app = require $basePath . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Http);

    $kernel = $app->container()->make(HttpKernel::class);
    $request = Request::create('/api/v1/health', 'GET');
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    if ($response->getStatusCode() !== 200) {
        throw new RuntimeException('Unexpected cold benchmark status: ' . $response->getStatusCode());
    }

    $coldSamples[] = (hrtime(true) - $start) / 1_000_000;
}

$firstSample = array_shift($coldSamples);
$coldStats = summarize($coldSamples);

// 2. Warm persistent worker loop (FrankenPhpWorkerRuntime) over 1,000 sequential requests
/** @var Application $workerApp */
$workerApp = require $basePath . '/bootstrap/app.php';
$workerApp->withoutEnvLoading()->boot(RuntimeMode::Http);

$workerKernel = $workerApp->container()->make(HttpKernel::class);

// Warmup 10 requests so initial lazy singletons settle before memory delta measurement
for ($w = 0; $w < 10; $w++) {
    $req = Request::create('/api/v1/health', 'GET');
    $res = $workerKernel->handle($req);
    $workerKernel->terminate($req, $res);
}

gc_collect_cycles();
$memoryBeforeBytes = memory_get_usage(false);

$workerSamples = [];
$workerTotalStart = hrtime(true);

$workerRuntime = new FrankenPhpWorkerRuntime(
    kernel: $workerKernel,
    emitter: new ResponseEmitter(),
    maxRequests: $workerIterations,
    loopRunner: static function (Closure $handler) use (&$workerSamples): bool {
        $reqStart = hrtime(true);
        ob_start();
        try {
            $handler();
        } finally {
            ob_end_clean();
        }
        $workerSamples[] = (hrtime(true) - $reqStart) / 1_000_000;

        return true;
    },
    requestFactory: static fn(): Request => Request::create('/api/v1/health', 'GET'),
);

$workerRuntime->run();
$workerTotalSeconds = (hrtime(true) - $workerTotalStart) / 1_000_000_000;

gc_collect_cycles();
$memoryAfterBytes = memory_get_usage(false);
$peakMemoryBytes = memory_get_peak_usage(true);

$workerStats = summarize($workerSamples);
$throughputRps = round($workerIterations / max(0.0001, $workerTotalSeconds), 1);

$report = [
    'php_version' => PHP_VERSION,
    'os' => PHP_OS_FAMILY,
    'cache_files_present' => [
        'config' => is_file($workerApp->cachePath('config.php')),
        'modules' => is_file($workerApp->moduleCachePath()),
        'routes' => is_file($workerApp->cachePath('routes.php')),
    ],
    'first_app_and_health_ms' => round($firstSample, 3),
    'repeated_app_boot_and_health' => [
        'iterations' => count($coldSamples),
        ...$coldStats,
    ],
    'warm_worker_loop' => [
        'iterations' => $workerIterations,
        'throughput_rps' => $throughputRps,
        'memory_before_kb' => round($memoryBeforeBytes / 1024, 1),
        'memory_after_kb' => round($memoryAfterBytes / 1024, 1),
        'memory_delta_kb' => round(($memoryAfterBytes - $memoryBeforeBytes) / 1024, 1),
        'peak_memory_mb' => round($peakMemoryBytes / (1024 * 1024), 2),
        ...$workerStats,
    ],
];

echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
