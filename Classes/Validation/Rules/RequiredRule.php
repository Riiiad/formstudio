<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation\Rules;

use Rzt\Formstudio\Validation\ValidationTranslator;

final readonly class RequiredRule implements ValidationRuleInterface
{
    public function supports(string $ruleName): bool
    {
        return $ruleName === 'required';
    }

    public function validate(string $fieldName, mixed $value, array $arguments, array $node = [], array $fullPayload = []): ?string
    {
        $label = $this->resolveLabel($fieldName, $node);
        $locale = $node['_locale'] ?? 'en';
        $isTrim = in_array('trim', $arguments, true);

        if ($value === null) {
            return ValidationTranslator::translate('required', [$label], $locale);
        }

        if (is_string($value)) {
            $checkValue = $isTrim ? trim($value) : $value;
            if ($checkValue === '') {
                return ValidationTranslator::translate('required', [$label], $locale);
            }
        }

        if (is_array($value) && $value === []) {
            return ValidationTranslator::translate('required', [$label], $locale);
        }

        if ($value === false) {
            return ValidationTranslator::translate('required', [$label], $locale);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function resolveLabel(string $fieldName, array $node): string
    {
        return isset($node['label']) && is_string($node['label']) && $node['label'] !== ''
            ? $node['label']
            : $fieldName;
    }
}
