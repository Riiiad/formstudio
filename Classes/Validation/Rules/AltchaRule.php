<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation\Rules;

use Rzt\Formstudio\Security\AltchaService;
use Rzt\Formstudio\Validation\ValidationTranslator;

final readonly class AltchaRule implements ValidationRuleInterface
{
    public function __construct(
        private AltchaService $altchaService,
    ) {}

    public function supports(string $ruleName): bool
    {
        return $ruleName === 'altcha';
    }

    public function validate(string $fieldName, mixed $value, array $arguments, array $node = [], array $fullPayload = []): ?string
    {
        $label = isset($node['label']) && is_string($node['label']) && $node['label'] !== ''
            ? $node['label']
            : $fieldName;
        $locale = $node['_locale'] ?? 'en';

        if (!is_string($value) || trim($value) === '') {
            return ValidationTranslator::translate('altcha_missing', [$label], $locale);
        }

        $consume = empty($node['_deferAltchaConsume']);
        if (!$this->altchaService->verifyPayload($value, null, $consume)) {
            return ValidationTranslator::translate('altcha_invalid', [$label], $locale);
        }

        return null;
    }
}
