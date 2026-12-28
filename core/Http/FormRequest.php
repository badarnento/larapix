<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

use JsonException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base class for module HTTP Form Request validation.
 *
 * Non-GET/HEAD requests validate strictly against the request body (never merging URL
 * query strings so credentials/secrets cannot be accepted via URLs) and reject malformed
 * JSON payloads with 400 Bad Request.
 */
abstract class FormRequest
{
    public function __construct(
        protected readonly Request $request,
        private readonly ValidatorFactory $validator,
    ) {}

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    abstract public function rules(): array;

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function validated(): array
    {
        if (! $this->authorize()) {
            throw new HttpException(Response::HTTP_FORBIDDEN, 'This action is unauthorized.');
        }

        $input = $this->extractInput();

        return $this->validator->validate(
            $input,
            $this->rules(),
            $this->messages(),
            $this->attributes(),
        );
    }

    public function request(): Request
    {
        return $this->request;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractInput(): array
    {
        $method = strtoupper($this->request->getMethod());

        if ($method === 'GET' || $method === 'HEAD') {
            /** @var array<string, mixed> $query */
            $query = $this->request->query->all();

            return $query;
        }

        if ($this->request->isJson()) {
            $raw = $this->request->getContent();

            if (trim($raw) === '') {
                return [];
            }

            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new HttpException(Response::HTTP_BAD_REQUEST, 'Malformed JSON request body.');
            }

            if (! is_array($decoded)) {
                throw new HttpException(Response::HTTP_BAD_REQUEST, 'JSON request body must be an object or array.');
            }

            /** @var array<string, mixed> $decoded */
            return $decoded;
        }

        /** @var array<string, mixed> $body */
        $body = array_replace_recursive(
            $this->request->request->all(),
            $this->request->allFiles(),
        );

        return $body;
    }
}
