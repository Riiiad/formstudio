<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation\Rules;

interface ValidationRuleInterface
{
    public function supports(string $ruleName): bool;

    /**
     * @param list<string> $arguments
     * @param array<string, mixed> $node
     * @param array<string, mixed> $fullPayload
     * @return string|null Error message if invalid, or null if valid
     */
    public function validate(string $fieldName, mixed $value, array $arguments, array $node = [], array $fullPayload = []): ?string;
}
