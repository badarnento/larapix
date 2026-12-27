<?php

declare(strict_types=1);

use Larapix\Core\Application\Application;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\FormRequest;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;
use Larapix\Core\Http\Router;
use Larapix\Core\Http\ValidatorFactory;

it('dispatches grouped, prefixed, parameterized routes and exposes route metadata', function (): void {
    $app = (new Application(dirname(__DIR__, 2)))->withoutEnvLoading();
    $app->boot(RuntimeMode::Http);

    $router = $app->container()->make(Router::class);
    $router->prefix('api/v1/items')->name('items.')->group(static function (Router $router): void {
        $router->get('/{id}', static function (string $id, RequestContext $context) {
            return ApiResponse::success(
                ['id' => $id],
                'Item found',
                200,
                $context->requestId(),
            );
        })->name('show');
    });

    $kernel = $app->container()->make(HttpKernel::class);
    $request = Request::create('/api/v1/items/42', 'GET');
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $routes = $router->listRoutes();

    expect($response->getStatusCode())->toBe(200)
        ->and($body['data']['id'])->toBe('42')
        ->and(array_column($routes, 'name'))->toContain('items.show')
        ->and(array_column($routes, 'uri'))->toContain('/api/v1/items/{id}');
});

it('validates requests via ValidatorFactory and FormRequest and renders 422 JSON envelopes', function (): void {
    $app = (new Application(dirname(__DIR__, 2)))->withoutEnvLoading();
    $app->boot(RuntimeMode::Http);

    $router = $app->container()->make(Router::class);
    $router->post('/api/v1/register-demo', static function (Request $request, ValidatorFactory $validator, RequestContext $context) {
        $form = new class ($request, $validator) extends FormRequest {
            public function rules(): array
            {
                return [
                    'email' => ['required', 'email'],
                    'name' => ['required', 'string', 'min:3'],
                ];
            }
        };

        return ApiResponse::created($form->validated(), 'Created', $context->requestId());
    });

    $kernel = $app->container()->make(HttpKernel::class);

    // Invalid payload -> 422
    $invalidReq = Request::create('/api/v1/register-demo', 'POST', ['email' => 'not-an-email']);
    $invalidRes = $kernel->handle($invalidReq);
    $kernel->terminate($invalidReq, $invalidRes);
    $invalidBody = json_decode((string) $invalidRes->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($invalidRes->getStatusCode())->toBe(422)
        ->and($invalidBody['success'])->toBeFalse()
        ->and($invalidBody['message'])->toBe('Validation failed')
        ->and($invalidBody['errors'])->toHaveKeys(['email', 'name'])
        ->and($invalidBody['meta']['request_id'])->toBe($invalidRes->headers->get('X-Request-Id'));

    // Valid payload -> 201
    $validReq = Request::create('/api/v1/register-demo', 'POST', [
        'email' => 'alice@example.com',
        'name' => 'Alice',
    ]);
    $validRes = $kernel->handle($validReq);
    $kernel->terminate($validReq, $validRes);
    $validBody = json_decode((string) $validRes->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($validRes->getStatusCode())->toBe(201)
        ->and($validBody['success'])->toBeTrue()
        ->and($validBody['data'])->toBe(['email' => 'alice@example.com', 'name' => 'Alice']);
});

it('returns 403 when FormRequest authorize() returns false', function (): void {
    $app = (new Application(dirname(__DIR__, 2)))->withoutEnvLoading();
    $app->boot(RuntimeMode::Http);

    $router = $app->container()->make(Router::class);
    $router->post('/api/v1/forbidden-demo', static function (Request $request, ValidatorFactory $validator) {
        $form = new class ($request, $validator) extends FormRequest {
            public function authorize(): bool
            {
                return false;
            }

            public function rules(): array
            {
                return [];
            }
        };

        return ApiResponse::success($form->validated());
    });

    $kernel = $app->container()->make(HttpKernel::class);
    $req = Request::create('/api/v1/forbidden-demo', 'POST');
    $res = $kernel->handle($req);
    $kernel->terminate($req, $res);

    expect($res->getStatusCode())->toBe(403);
});
