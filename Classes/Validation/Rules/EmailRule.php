<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation\Rules;

use Rzt\Formstudio\Validation\ValidationTranslator;

final readonly class EmailRule implements ValidationRuleInterface
{
    public function supports(string $ruleName): bool
    {
        return $ruleName === 'email';
    }

    public function validate(string $fieldName, mixed $value, array $arguments, array $node = [], array $fullPayload = []): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $label = isset($node['label']) && is_string($node['label']) && $node['label'] !== ''
            ? $node['label']
            : $fieldName;

        if (!is_string($value) || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            return ValidationTranslator::translate('email', [$label], $node['_locale'] ?? 'en');
        }

        return null;
    }
}
