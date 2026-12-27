<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as IlluminateValidatorFactory;
use Illuminate\Validation\Validator;

/**
 * Integrates illuminate/validation and illuminate/translation without
 * requiring laravel/framework or filesystem locale scanning at boot.
 */
final class ValidatorFactory
{
    private readonly IlluminateValidatorFactory $factory;

    public function __construct(?string $locale = 'en')
    {
        $loader = new ArrayLoader();
        $loader->addMessages('en', 'validation', self::defaultMessages());

        $translator = new Translator($loader, $locale ?? 'en');
        $this->factory = new IlluminateValidatorFactory($translator);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     */
    public function make(
        array $data,
        array $rules,
        array $messages = [],
        array $attributes = [],
    ): Validator {
        return $this->factory->make($data, $rules, $messages, $attributes);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @return array<string, mixed>
     */
    public function validate(
        array $data,
        array $rules,
        array $messages = [],
        array $attributes = [],
    ): array {
        /** @var array<string, mixed> $validated */
        $validated = $this->make($data, $rules, $messages, $attributes)->validate();

        return $validated;
    }

    /**
     * @return array<string, string|array<string, string>>
     */
    private static function defaultMessages(): array
    {
        return [
            'accepted' => 'The :attribute field must be accepted.',
            'array' => 'The :attribute field must be an array.',
            'boolean' => 'The :attribute field must be true or false.',
            'confirmed' => 'The :attribute field confirmation does not match.',
            'email' => 'The :attribute field must be a valid email address.',
            'in' => 'The selected :attribute is invalid.',
            'integer' => 'The :attribute field must be an integer.',
            'max' => [
                'array' => 'The :attribute field must not have more than :max items.',
                'numeric' => 'The :attribute field must not be greater than :max.',
                'string' => 'The :attribute field must not be greater than :max characters.',
            ],
            'min' => [
                'array' => 'The :attribute field must have at least :min items.',
                'numeric' => 'The :attribute field must be at least :min.',
                'string' => 'The :attribute field must be at least :min characters.',
            ],
            'numeric' => 'The :attribute field must be a number.',
            'required' => 'The :attribute field is required.',
            'string' => 'The :attribute field must be a string.',
            'uuid' => 'The :attribute field must be a valid UUID.',
        ];
    }
}
