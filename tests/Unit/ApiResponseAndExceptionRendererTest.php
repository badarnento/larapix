<?php

declare(strict_types=1);

use Larapix\Core\Extension\ExtensionNotEnabledException;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\ExceptionRenderer;
use Larapix\Core\Http\HttpException;
use Larapix\Core\Http\RequestContext;
use Psr\Log\NullLogger;

it('builds standardized JSON envelopes, RFC-compliant empty 204, and raw responses', function (): void {
    $ok = ApiResponse::success(['id' => 1], 'User retrieved', 200, 'req-123');
    $okBody = json_decode((string) $ok->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($ok->getStatusCode())->toBe(200)
        ->and($ok->headers->get('X-Request-Id'))->toBe('req-123')
        ->and($okBody)->toBe([
            'success' => true,
            'message' => 'User retrieved',
            'data' => ['id' => 1],
        ]);

    $err = ApiResponse::unauthorized('Invalid credentials', 'req-123');
    $errBody = json_decode((string) $err->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($err->getStatusCode())->toBe(401)
        ->and($err->headers->get('X-Request-Id'))->toBe('req-123')
        ->and($errBody['meta']['request_id'])->toBe('req-123');

    $noContent = ApiResponse::noContent('req-123');

    expect($noContent->getStatusCode())->toBe(204)
        ->and($noContent->getContent())->toBe('')
        ->and($noContent->headers->get('X-Request-Id'))->toBe('req-123');

    $raw = ApiResponse::raw('plain-webhook-ack', 200, ['Content-Type' => 'text/plain'], 'req-123');

    expect($raw->getContent())->toBe('plain-webhook-ack')
        ->and($raw->headers->get('Content-Type'))->toBe('text/plain');

    $page = \Larapix\Core\Http\PageParams::fromRequest(\Larapix\Core\Http\Request::create('/items?page=2&per_page=10', 'GET'));
    $paginated = ApiResponse::paginated([['id' => 11]], total: 25, page: $page, message: 'Items', requestId: 'req-123');
    $paginatedBody = json_decode((string) $paginated->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($paginated->getStatusCode())->toBe(200)
        ->and($paginatedBody['data'])->toBe([['id' => 11]])
        ->and($paginatedBody['meta']['pagination'])->toBe([
            'page' => 2,
            'per_page' => 10,
            'total' => 25,
            'last_page' => 3,
            'has_more' => true,
        ]);
});

it('sanitizes unexpected exceptions in production mode without leaking secrets or internals', function (): void {
    $context = new RequestContext('01944c44-0000-7000-8000-000000000001');
    $renderer = new ExceptionRenderer($context, new NullLogger(), debug: false);

    $response = $renderer->render(new RuntimeException('SQLSTATE[28P01]: password authentication failed for user "secret_db"'));
    $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($response->getStatusCode())->toBe(500)
        ->and($body['success'])->toBeFalse()
        ->and($body['message'])->toBe('Internal server error')
        ->and($body['meta']['request_id'])->toBe('01944c44-0000-7000-8000-000000000001')
        ->and(array_key_exists('errors', $body))->toBeFalse();
});

it('renders HttpException and ExtensionNotEnabledException with accurate statuses', function (): void {
    $context = new RequestContext('01944c44-0000-7000-8000-000000000002');
    $prodRenderer = new ExceptionRenderer($context, new NullLogger(), debug: false);
    $debugRenderer = new ExceptionRenderer($context, new NullLogger(), debug: true);

    $httpRes = $prodRenderer->render(new HttpException(404, 'User not found'));
    $httpBody = json_decode((string) $httpRes->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($httpRes->getStatusCode())->toBe(404)
        ->and($httpBody['message'])->toBe('User not found');

    $extProd = $prodRenderer->render(new ExtensionNotEnabledException('redis'));
    $extDebug = $debugRenderer->render(new ExtensionNotEnabledException('redis'));

    expect($extProd->getStatusCode())->toBe(503)
        ->and(json_decode((string) $extProd->getContent(), true, 512, JSON_THROW_ON_ERROR)['message'])->toBe('Service unavailable')
        ->and(json_decode((string) $extDebug->getContent(), true, 512, JSON_THROW_ON_ERROR)['message'])->toContain('Extension "redis" is not enabled');
});
