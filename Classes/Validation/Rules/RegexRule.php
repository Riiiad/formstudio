<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation\Rules;

use Rzt\Formstudio\Validation\ValidationTranslator;

final readonly class RegexRule implements ValidationRuleInterface
{
    public function supports(string $ruleName): bool
    {
        return in_array($ruleName, ['matches', 'regex', 'alphanumeric', 'alpha', 'number', 'url'], true);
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

        $strValue = is_scalar($value) ? (string)$value : '';
        $ruleType = isset($node['_activeRuleName']) && is_string($node['_activeRuleName'])
            ? $node['_activeRuleName']
            : 'matches';

        if ($ruleType === 'number') {
            if (!is_numeric($value)) {
                return ValidationTranslator::translate('number', [$label], $locale);
            }
            return null;
        }

        if ($ruleType === 'url') {
            if (filter_var($strValue, FILTER_VALIDATE_URL) === false) {
                return ValidationTranslator::translate('url', [$label], $locale);
            }
            return null;
        }

        if ($ruleType === 'alpha') {
            if (preg_match('/^[\p{L}]+$/u', $strValue) !== 1) {
                return ValidationTranslator::translate('alpha', [$label], $locale);
            }
            return null;
        }

        if ($ruleType === 'alphanumeric') {
            if (preg_match('/^[\p{L}\p{N}]+$/u', $strValue) !== 1) {
                return ValidationTranslator::translate('alphanumeric', [$label], $locale);
            }
            return null;
        }

        $pattern = $arguments[0] ?? '';
        if ($pattern === '') {
            return null;
        }

        if (mb_strlen($strValue) > 10000) {
            return ValidationTranslator::translate('matches', [$label], $locale);
        }

        if (!str_starts_with($pattern, '/')) {
            $pattern = '/' . str_replace('/', '\/', $pattern) . '/u';
        }

        $matched = @preg_match($pattern, $strValue);
        if ($matched !== 1 || preg_last_error() !== PREG_NO_ERROR) {
            return ValidationTranslator::translate('matches', [$label], $locale);
        }

        return null;
    }
}
