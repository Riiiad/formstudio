<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation\Rules;

use Rzt\Formstudio\Validation\ValidationTranslator;

final readonly class DateRule implements ValidationRuleInterface
{
    public function supports(string $ruleName): bool
    {
        return in_array($ruleName, ['date_before', 'date_after', 'date_between'], true);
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
        $activeRule = isset($node['_activeRuleName']) && is_string($node['_activeRuleName'])
            ? $node['_activeRuleName']
            : 'date_before';

        if (!is_scalar($value)) {
            return ValidationTranslator::translate('date_invalid', [$label], $locale);
        }

        $valueTs = strtotime((string)$value);
        if ($valueTs === false) {
            return ValidationTranslator::translate('date_invalid', [$label], $locale);
        }

        if ($activeRule === 'date_before' && isset($arguments[0])) {
            $boundTs = strtotime($arguments[0]);
            if ($boundTs !== false && $valueTs >= $boundTs) {
                return ValidationTranslator::translate('date_before', [$label, $arguments[0]], $locale);
            }
            return null;
        }

        if ($activeRule === 'date_after' && isset($arguments[0])) {
            $boundTs = strtotime($arguments[0]);
            if ($boundTs !== false && $valueTs <= $boundTs) {
                return ValidationTranslator::translate('date_after', [$label, $arguments[0]], $locale);
            }
            return null;
        }

        if ($activeRule === 'date_between' && isset($arguments[0], $arguments[1])) {
            $startTs = strtotime($arguments[0]);
            $endTs = strtotime($arguments[1]);
            if ($startTs !== false && $endTs !== false && ($valueTs < $startTs || $valueTs > $endTs)) {
                return ValidationTranslator::translate('date_between', [$label, $arguments[0], $arguments[1]], $locale);
            }
        }

        return null;
    }
}
