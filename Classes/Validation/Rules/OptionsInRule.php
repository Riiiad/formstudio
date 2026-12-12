<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation\Rules;

use Rzt\Formstudio\Validation\ValidationTranslator;

final readonly class OptionsInRule implements ValidationRuleInterface
{
    public function supports(string $ruleName): bool
    {
        return in_array($ruleName, ['in', 'options_in'], true);
    }

    public function validate(string $fieldName, mixed $value, array $arguments, array $node = [], array $fullPayload = []): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        $allowed = $arguments !== [] ? $arguments : $this->extractNodeOptionValues($node);
        if ($allowed === []) {
            return null;
        }

        $label = isset($node['label']) && is_string($node['label']) && $node['label'] !== ''
            ? $node['label']
            : $fieldName;
        $locale = $node['_locale'] ?? 'en';

        $valuesToCheck = is_array($value) ? $value : [$value];
        foreach ($valuesToCheck as $candidate) {
            if (!is_scalar($candidate) || !in_array((string)$candidate, $allowed, true)) {
                return ValidationTranslator::translate('in', [$label], $locale);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $node
     * @return list<string>
     */
    private function extractNodeOptionValues(array $node): array
    {
        if (!isset($node['options']) || !is_array($node['options'])) {
            return [];
        }

        $values = [];
        foreach ($node['options'] as $key => $option) {
            if (is_array($option) && array_key_exists('value', $option) && is_scalar($option['value'])) {
                $values[] = (string)$option['value'];
            } elseif (is_string($option)) {
                $values[] = is_string($key) ? $key : $option;
            }
        }
        return $values;
    }
}
