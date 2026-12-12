<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation\Rules;

use Rzt\Formstudio\Validation\ValidationTranslator;

final readonly class LengthRule implements ValidationRuleInterface
{
    public function supports(string $ruleName): bool
    {
        return in_array($ruleName, ['length', 'min', 'max', 'between'], true);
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

        $ruleType = isset($node['_activeRuleName']) && is_string($node['_activeRuleName'])
            ? $node['_activeRuleName']
            : 'length';

        if ($ruleType === 'min') {
            $min = isset($arguments[0]) ? (float)$arguments[0] : 0.0;
            $numericVal = is_numeric($value) ? (float)$value : (float)mb_strlen((string)$value);
            if ($numericVal < $min) {
                return ValidationTranslator::translate('min', [$label, (string)$min], $locale);
            }
            return null;
        }

        if ($ruleType === 'max') {
            $max = isset($arguments[0]) ? (float)$arguments[0] : PHP_FLOAT_MAX;
            $numericVal = is_numeric($value) ? (float)$value : (float)mb_strlen((string)$value);
            if ($numericVal > $max) {
                return ValidationTranslator::translate('max', [$label, (string)$max], $locale);
            }
            return null;
        }

        if ($ruleType === 'between') {
            $min = isset($arguments[0]) ? (float)$arguments[0] : 0.0;
            $max = isset($arguments[1]) ? (float)$arguments[1] : PHP_FLOAT_MAX;
            $numericVal = is_numeric($value) ? (float)$value : 0.0;
            if ($numericVal < $min || $numericVal > $max) {
                return ValidationTranslator::translate('between', [$label, (string)$min, (string)$max], $locale);
            }
            return null;
        }

        // 'length:min,max'
        $minLength = isset($arguments[0]) ? (int)$arguments[0] : 0;
        $maxLength = isset($arguments[1]) ? (int)$arguments[1] : null;

        $length = is_array($value)
            ? count($value)
            : mb_strlen(is_scalar($value) ? (string)$value : '');

        if ($length < $minLength) {
            return ValidationTranslator::translate('length_min', [$label, $minLength], $locale);
        }

        if ($maxLength !== null && $length > $maxLength) {
            return ValidationTranslator::translate('length_max', [$label, $maxLength], $locale);
        }

        return null;
    }
}
