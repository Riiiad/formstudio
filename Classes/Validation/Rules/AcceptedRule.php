<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation\Rules;

use Rzt\Formstudio\Validation\ValidationTranslator;

final readonly class AcceptedRule implements ValidationRuleInterface
{
    public function supports(string $ruleName): bool
    {
        return $ruleName === 'accepted';
    }

    public function validate(string $fieldName, mixed $value, array $arguments, array $node = [], array $fullPayload = []): ?string
    {
        $label = isset($node['label']) && is_string($node['label']) && $node['label'] !== ''
            ? $node['label']
            : $fieldName;

        $acceptedValues = ['yes', 'on', '1', 1, true, 'true'];
        if (!in_array($value, $acceptedValues, true)) {
            return ValidationTranslator::translate('accepted', [$label], $node['_locale'] ?? 'en');
        }

        return null;
    }
}
