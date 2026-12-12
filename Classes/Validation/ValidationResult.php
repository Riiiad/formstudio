<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation;

final readonly class ValidationResult
{
    /**
     * @param array<string, list<string>> $errors
     */
    public function __construct(
        private array $errors = [],
    ) {}

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    /**
     * Returns flat associative array of errors formatted for FormKit's frontend node.setErrors() API.
     *
     * @return array<string, list<string>>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * @return list<string>
     */
    public function getFieldErrors(string $fieldName): array
    {
        return $this->errors[$fieldName] ?? [];
    }
}
