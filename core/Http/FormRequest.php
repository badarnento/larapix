<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

use Symfony\Component\HttpFoundation\Response;

/**
 * Base class for module HTTP Form Request validation.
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

        /** @var array<string, mixed> $input */
        $input = $this->request->all();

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
}
