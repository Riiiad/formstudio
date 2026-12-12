<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation\Rules;

use Rzt\Formstudio\Validation\ValidationTranslator;

final readonly class ConfirmRule implements ValidationRuleInterface
{
    public function supports(string $ruleName): bool
    {
        return $ruleName === 'confirm';
    }

    public function validate(string $fieldName, mixed $value, array $arguments, array $node = [], array $fullPayload = []): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $label = isset($node['label']) && is_string($node['label']) && $node['label'] !== ''
            ? $node['label']
            : $fieldName;
        $locale = $node['_locale'] ?? 'en';

        $targetField = isset($arguments[0]) && trim($arguments[0]) !== ''
            ? trim($arguments[0])
            : $this->inferTargetField($fieldName);

        if ($targetField === '') {
            return null;
        }

        $targetValue = $this->resolveNestedValue($fullPayload, $targetField);
        $actualStr = is_scalar($value) ? (string)$value : '';
        $targetStr = is_scalar($targetValue) ? (string)$targetValue : '';

        if ($actualStr !== $targetStr) {
            return ValidationTranslator::translate('confirm', [$label, $targetField], $locale);
        }

        return null;
    }

    private function inferTargetField(string $fieldName): string
    {
        if (str_ends_with($fieldName, '_confirm')) {
            return substr($fieldName, 0, -strlen('_confirm'));
        }
        return '';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolveNestedValue(array $payload, string $path): mixed
    {
        if (array_key_exists($path, $payload)) {
            return $payload[$path];
        }
        $current = $payload;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }
        return $current;
    }
}
