<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation;

use Rzt\Formstudio\Validation\Rules\AcceptedRule;
use Rzt\Formstudio\Validation\Rules\ConfirmRule;
use Rzt\Formstudio\Validation\Rules\DateRule;
use Rzt\Formstudio\Validation\Rules\EmailRule;
use Rzt\Formstudio\Validation\Rules\FileMimeRule;
use Rzt\Formstudio\Validation\Rules\LengthRule;
use Rzt\Formstudio\Validation\Rules\OptionsInRule;
use Rzt\Formstudio\Validation\Rules\RegexRule;
use Rzt\Formstudio\Validation\Rules\RequiredRule;
use Rzt\Formstudio\Validation\Rules\ValidationRuleInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class SchemaValidator
{
    /**
     * @var list<ValidationRuleInterface>
     */
    private array $rules;

    /**
     * @param iterable<ValidationRuleInterface>|null $rules
     */
    public function __construct(
        #[AutowireIterator('formstudio.validation_rule')]
        ?iterable $rules = null,
    ) {
        if ($rules !== null) {
            $ruleList = iterator_to_array($rules, false);
            if ($ruleList !== []) {
                $this->rules = $ruleList;
                return;
            }
        }

        $this->rules = [
            new RequiredRule(),
            new EmailRule(),
            new LengthRule(),
            new RegexRule(),
            new AcceptedRule(),
            new FileMimeRule(),
            new OptionsInRule(),
            new ConfirmRule(),
            new DateRule(),
        ];
    }

    /**
     * Traverses the stored schema recursively and validates the submitted payload.
     *
     * @param array<int, mixed> $schema
     * @param array<string, mixed> $payload
     */
    public function validate(
        array $schema,
        array $payload,
        string $locale = 'en',
        bool $deferAltchaConsume = false,
    ): ValidationResult {
        /** @var array<string, list<string>> $errors */
        $errors = [];

        $normalizedLocale = ValidationTranslator::normalizeLocale($locale);
        $payload = $this->pruneHiddenFields($schema, $payload);
        $this->traverseNodes($schema, $payload, $payload, '', $errors, $normalizedLocale, $deferAltchaConsume);

        return new ValidationResult($errors);
    }

    /**
     * Collects submitted ALTCHA tokens for all active altcha fields in the schema.
     *
     * @param array<int, mixed> $schema
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    public function collectAltchaValues(array $schema, array $payload): array
    {
        $collected = [];
        $payload = $this->pruneHiddenFields($schema, $payload);
        $this->traverseAltchaValues($schema, $payload, $payload, '', $collected);
        return $collected;
    }

    /**
     * Filters a submitted payload down to active data-bearing fields defined in the schema,
     * stripping arbitrary attacker-injected keys and non-data nodes (e.g. altcha, submit).
     *
     * @param array<int, mixed> $schema
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function filterPayloadToSchema(array $schema, array $payload): array
    {
        $filtered = [];
        $payload = $this->pruneHiddenFields($schema, $payload);
        $this->traverseFilterPayload($schema, $payload, $payload, $filtered);
        return $filtered;
    }

    /**
     * Validates WCAG 2.2 AA / EAA accessibility guardrails on the schema before saving in Backend.
     *
     * @param array<int, mixed> $schema
     * @return array{valid: bool, errors: list<string>, warnings: list<string>}
     */
    public function validateAccessibilityGuardrails(array $schema): array
    {
        $errors = [];
        $warnings = [];

        $this->traverseAccessibility($schema, $errors, $warnings);

        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * Removes the values of fields hidden by an `if` condition. Conditions are evaluated against the already
     * cleaned values and re-evaluated until no further field is removed (a fixed point, capped at the number
     * of schema nodes), so a field depending on a hidden field is hidden as well and a crafted payload cannot
     * smuggle values past a broken chain of conditions. Keys that are not governed by a condition stay untouched.
     *
     * @param array<int, mixed> $schema
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function pruneHiddenFields(array $schema, array $payload): array
    {
        $maxPasses = $this->countNodes($schema) + 1;
        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $next = $this->pruneScope($schema, $payload, $payload);
            if ($next === $payload) {
                break;
            }
            $payload = $next;
        }

        return $payload;
    }

    /**
     * @param array<int, mixed> $nodes
     */
    private function countNodes(array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            ++$count;
            if (isset($node['children']) && is_array($node['children'])) {
                $count += $this->countNodes($node['children']);
            }
            if (isset($node['then']) && is_array($node['then'])) {
                $count += $this->countNodes(array_is_list($node['then']) ? $node['then'] : [$node['then']]);
            }
        }

        return $count;
    }

    /**
     * @param array<int, mixed> $nodes
     * @param array<string, mixed> $scope
     * @param array<string, mixed> $root
     * @return array<string, mixed>
     */
    private function pruneScope(array $nodes, array $scope, array $root): array
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $name = isset($node['name']) && is_string($node['name']) && $node['name'] !== '' ? $node['name'] : null;

            if (isset($node['if']) && is_string($node['if']) && trim($node['if']) !== ''
                && !$this->evaluateCondition($node['if'], $scope, $root)
            ) {
                $scope = $this->unsetNodeKeys($node, $scope);
                continue;
            }

            $type = isset($node['$formkit']) && is_string($node['$formkit']) ? $node['$formkit'] : null;
            $children = isset($node['children']) && is_array($node['children']) ? $node['children'] : [];
            if ($children !== [] && $name !== null && (in_array($type, ['group', 'multi-step', 'step'], true) || $type === 'repeater')) {
                if (!is_array($scope[$name] ?? null)) {
                    continue;
                }
                if ($type === 'repeater') {
                    foreach ($scope[$name] as $index => $item) {
                        if (is_array($item)) {
                            $scope[$name][$index] = $this->pruneScope($children, $item, $root);
                        }
                    }
                } else {
                    $scope[$name] = $this->pruneScope($children, $scope[$name], $root);
                }
                continue;
            }

            if ($children !== []) {
                $scope = $this->pruneScope($children, $scope, $root);
            }
            if (isset($node['then']) && is_array($node['then'])) {
                $scope = $this->pruneScope(array_is_list($node['then']) ? $node['then'] : [$node['then']], $scope, $root);
            }
        }

        return $scope;
    }

    /**
     * @param array<mixed> $node
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    private function unsetNodeKeys(array $node, array $scope): array
    {
        if (isset($node['name']) && is_string($node['name']) && $node['name'] !== '') {
            unset($scope[$node['name']]);

            return $scope;
        }
        foreach (['children', 'then'] as $key) {
            if (isset($node[$key]) && is_array($node[$key])) {
                $list = array_is_list($node[$key]) ? $node[$key] : [$node[$key]];
                foreach ($list as $child) {
                    if (is_array($child)) {
                        $scope = $this->unsetNodeKeys($child, $scope);
                    }
                }
            }
        }

        return $scope;
    }

    /**
     * @param array<int, mixed> $nodes
     * @param array<string, mixed> $scopePayload
     * @param array<string, mixed> $rootPayload
     * @param array<string, list<string>> $errors
     */
    private function traverseNodes(
        array $nodes,
        array $scopePayload,
        array $rootPayload,
        string $pathPrefix,
        array &$errors,
        string $locale = 'en',
        bool $deferAltchaConsume = false,
    ): void {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            if (isset($node['if']) && is_string($node['if']) && trim($node['if']) !== '') {
                if (!$this->evaluateCondition($node['if'], $scopePayload, $rootPayload)) {
                    continue;
                }
            }

            $formkitType = isset($node['$formkit']) && is_string($node['$formkit'])
                ? $node['$formkit']
                : null;
            if (in_array($formkitType, ['submit', 'reset', 'html', 'contentElement', 'formkit_summary'], true)) {
                continue;
            }
            $name = isset($node['name']) && is_string($node['name']) && $node['name'] !== ''
                ? $node['name']
                : null;

            $fieldPath = $name !== null
                ? ($pathPrefix !== '' ? $pathPrefix . '.' . $name : $name)
                : $pathPrefix;

            if (in_array($formkitType, ['group', 'multi-step', 'step'], true)) {
                if (isset($node['children']) && is_array($node['children'])) {
                    if ($name !== null) {
                        $nestedScope = is_array($scopePayload[$name] ?? null) ? $scopePayload[$name] : [];
                        $this->traverseNodes($node['children'], $nestedScope, $rootPayload, $fieldPath, $errors, $locale, $deferAltchaConsume);
                    } else {
                        $this->traverseNodes($node['children'], $scopePayload, $rootPayload, $pathPrefix, $errors, $locale, $deferAltchaConsume);
                    }
                }
                continue;
            }

            if ($formkitType === 'repeater' && $name !== null) {
                $items = is_array($scopePayload[$name] ?? null) ? $scopePayload[$name] : [];
                $this->validateSingleNode($node, $fieldPath, $items, $rootPayload, $errors, $locale, $deferAltchaConsume);

                if (isset($node['children']) && is_array($node['children'])) {
                    foreach ($items as $index => $itemPayload) {
                        if (is_array($itemPayload)) {
                            $itemPath = $fieldPath . '.' . (string)$index;
                            $this->traverseNodes($node['children'], $itemPayload, $rootPayload, $itemPath, $errors, $locale, $deferAltchaConsume);
                        }
                    }
                }
                continue;
            }

            if ($formkitType !== null && $name !== null) {
                $value = $scopePayload[$name] ?? null;
                $this->validateSingleNode($node, $fieldPath, $value, $rootPayload, $errors, $locale, $deferAltchaConsume);
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $this->traverseNodes($node['children'], $scopePayload, $rootPayload, $pathPrefix, $errors, $locale, $deferAltchaConsume);
            }

            if (isset($node['then']) && is_array($node['then'])) {
                $this->traverseNodes(
                    array_is_list($node['then']) ? $node['then'] : [$node['then']],
                    $scopePayload,
                    $rootPayload,
                    $pathPrefix,
                    $errors,
                    $locale,
                    $deferAltchaConsume
                );
            }
        }
    }

    /**
     * @param array<int, mixed> $nodes
     * @param array<string, mixed> $scopePayload
     * @param array<string, mixed> $rootPayload
     * @param array<string, string> $collected
     */
    private function traverseAltchaValues(
        array $nodes,
        array $scopePayload,
        array $rootPayload,
        string $pathPrefix,
        array &$collected,
    ): void {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            if (isset($node['if']) && is_string($node['if']) && trim($node['if']) !== '') {
                if (!$this->evaluateCondition($node['if'], $scopePayload, $rootPayload)) {
                    continue;
                }
            }

            $formkitType = isset($node['$formkit']) && is_string($node['$formkit'])
                ? $node['$formkit']
                : null;
            if (in_array($formkitType, ['submit', 'reset', 'html', 'contentElement', 'formkit_summary'], true)) {
                continue;
            }

            $name = isset($node['name']) && is_string($node['name']) && $node['name'] !== ''
                ? $node['name']
                : null;

            $fieldPath = $name !== null
                ? ($pathPrefix !== '' ? $pathPrefix . '.' . $name : $name)
                : $pathPrefix;

            if (in_array($formkitType, ['group', 'multi-step', 'step'], true)) {
                if (isset($node['children']) && is_array($node['children'])) {
                    if ($name !== null) {
                        $nestedScope = is_array($scopePayload[$name] ?? null) ? $scopePayload[$name] : [];
                        $this->traverseAltchaValues($node['children'], $nestedScope, $rootPayload, $fieldPath, $collected);
                    } else {
                        $this->traverseAltchaValues($node['children'], $scopePayload, $rootPayload, $pathPrefix, $collected);
                    }
                }
                continue;
            }

            if ($formkitType === 'repeater' && $name !== null) {
                $items = is_array($scopePayload[$name] ?? null) ? $scopePayload[$name] : [];
                if (isset($node['children']) && is_array($node['children'])) {
                    foreach ($items as $index => $itemPayload) {
                        if (is_array($itemPayload)) {
                            $itemPath = $fieldPath . '.' . (string)$index;
                            $this->traverseAltchaValues($node['children'], $itemPayload, $rootPayload, $itemPath, $collected);
                        }
                    }
                }
                continue;
            }

            if ($formkitType === 'altcha' && $name !== null) {
                $value = $scopePayload[$name] ?? null;
                if (is_string($value) && trim($value) !== '') {
                    $collected[$fieldPath] = $value;
                }
                continue;
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $this->traverseAltchaValues($node['children'], $scopePayload, $rootPayload, $pathPrefix, $collected);
            }

            if (isset($node['then']) && is_array($node['then'])) {
                $this->traverseAltchaValues(
                    array_is_list($node['then']) ? $node['then'] : [$node['then']],
                    $scopePayload,
                    $rootPayload,
                    $pathPrefix,
                    $collected
                );
            }
        }
    }

    /**
     * @param array<int, mixed> $nodes
     * @param array<string, mixed> $scopePayload
     * @param array<string, mixed> $rootPayload
     * @param array<string, mixed> $filtered
     */
    private function traverseFilterPayload(
        array $nodes,
        array $scopePayload,
        array $rootPayload,
        array &$filtered,
    ): void {
        $excludedTypes = ['altcha', 'submit', 'reset', 'html', 'contentElement', 'formkit_summary'];

        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            if (isset($node['if']) && is_string($node['if']) && trim($node['if']) !== '') {
                if (!$this->evaluateCondition($node['if'], $scopePayload, $rootPayload)) {
                    continue;
                }
            }

            $formkitType = isset($node['$formkit']) && is_string($node['$formkit'])
                ? $node['$formkit']
                : null;
            if (in_array($formkitType, $excludedTypes, true)) {
                continue;
            }

            $name = isset($node['name']) && is_string($node['name']) && $node['name'] !== ''
                ? $node['name']
                : null;

            if (in_array($formkitType, ['group', 'multi-step', 'step'], true)) {
                if (isset($node['children']) && is_array($node['children'])) {
                    if ($name !== null) {
                        if (array_key_exists($name, $scopePayload) && is_array($scopePayload[$name])) {
                            $nestedFiltered = is_array($filtered[$name] ?? null) ? $filtered[$name] : [];
                            $this->traverseFilterPayload($node['children'], $scopePayload[$name], $rootPayload, $nestedFiltered);
                            $filtered[$name] = $nestedFiltered;
                        }
                    } else {
                        $this->traverseFilterPayload($node['children'], $scopePayload, $rootPayload, $filtered);
                    }
                }
                continue;
            }

            if ($formkitType === 'repeater' && $name !== null) {
                if (array_key_exists($name, $scopePayload) && is_array($scopePayload[$name])) {
                    $filteredItems = [];
                    foreach ($scopePayload[$name] as $index => $itemPayload) {
                        if (is_array($itemPayload)) {
                            $itemFiltered = [];
                            if (isset($node['children']) && is_array($node['children'])) {
                                $this->traverseFilterPayload($node['children'], $itemPayload, $rootPayload, $itemFiltered);
                            }
                            $filteredItems[$index] = $itemFiltered;
                        }
                    }
                    $filtered[$name] = $filteredItems;
                }
                continue;
            }

            if ($formkitType !== null && $name !== null && array_key_exists($name, $scopePayload)) {
                $filtered[$name] = $scopePayload[$name];
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $this->traverseFilterPayload($node['children'], $scopePayload, $rootPayload, $filtered);
            }

            if (isset($node['then']) && is_array($node['then'])) {
                $this->traverseFilterPayload(
                    array_is_list($node['then']) ? $node['then'] : [$node['then']],
                    $scopePayload,
                    $rootPayload,
                    $filtered
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $rootPayload
     * @param array<string, list<string>> $errors
     */
    private function validateSingleNode(
        array $node,
        string $fieldPath,
        mixed $value,
        array $rootPayload,
        array &$errors,
        string $locale = 'en',
        bool $deferAltchaConsume = false,
    ): void {
        $parsedRules = $this->parseValidationRules($node['validation'] ?? null);

        // Enforce strict FileMimeRule automatically on file inputs even if not explicitly in validation string
        if (($node['$formkit'] ?? '') === 'file' && $value !== null && $value !== '' && $value !== []) {
            $hasMimeRule = false;
            foreach ($parsedRules as $ruleDef) {
                if (in_array($ruleDef['name'], ['mime', 'file_mime'], true)) {
                    $hasMimeRule = true;
                    break;
                }
            }
            if (!$hasMimeRule) {
                $parsedRules[] = ['name' => 'mime', 'args' => []];
            }
        }

        // Enforce cryptographic AltchaRule automatically on altcha inputs
        if (($node['$formkit'] ?? '') === 'altcha') {
            $hasAltchaRule = false;
            foreach ($parsedRules as $ruleDef) {
                if ($ruleDef['name'] === 'altcha') {
                    $hasAltchaRule = true;
                    break;
                }
            }
            if (!$hasAltchaRule) {
                $parsedRules[] = ['name' => 'altcha', 'args' => []];
            }
        }

        // Enforce OptionsInRule automatically on select/radio/multi-checkbox inputs with defined options
        if (
            in_array($node['$formkit'] ?? '', ['select', 'radio', 'checkbox'], true)
            && isset($node['options'])
            && is_array($node['options'])
            && $node['options'] !== []
            && $value !== null
            && $value !== ''
            && $value !== []
        ) {
            $hasInRule = false;
            foreach ($parsedRules as $ruleDef) {
                if (in_array($ruleDef['name'], ['in', 'options_in'], true)) {
                    $hasInRule = true;
                    break;
                }
            }
            if (!$hasInRule) {
                $parsedRules[] = ['name' => 'options_in', 'args' => []];
            }
        }

        foreach ($parsedRules as $ruleDef) {
            $ruleName = $ruleDef['name'];
            $ruleArgs = $ruleDef['args'];
            $nodeWithRuleContext = $node;
            $nodeWithRuleContext['_activeRuleName'] = $ruleName;
            $nodeWithRuleContext['_locale'] = $locale;
            $nodeWithRuleContext['_deferAltchaConsume'] = $deferAltchaConsume;

            foreach ($this->rules as $evaluator) {
                if ($evaluator->supports($ruleName)) {
                    $errorMessage = $evaluator->validate(
                        $fieldPath,
                        $value,
                        $ruleArgs,
                        $nodeWithRuleContext,
                        $rootPayload
                    );
                    if ($errorMessage !== null) {
                        $errors[$fieldPath] ??= [];
                        $errors[$fieldPath][] = $errorMessage;
                    }
                    break;
                }
            }
        }
    }

    /**
     * Parses FormKit validation rules from either string ("required|email|length:5,120")
     * or array format ([['required'], ['length', 5, 120]]).
     *
     * @return list<array{name: string, args: list<string>}>
     */
    public function parseValidationRules(mixed $validation): array
    {
        if (is_string($validation)) {
            $trimmed = trim($validation);
            if ($trimmed === '') {
                return [];
            }

            $segments = $this->splitValidationRuleSegments($trimmed);
            $result = [];
            foreach ($segments as $segment) {
                $segment = trim($segment);
                if ($segment === '') {
                    continue;
                }
                // Strip FormKit rule hints like (200) or +required or ?optional
                $segment = ltrim($segment, '+?*');
                $segmentClean = preg_replace('/^\(\d+\)/', '', $segment) ?? $segment;

                $parts = explode(':', $segmentClean, 2);
                $ruleName = trim($parts[0]);
                $args = [];
                if (isset($parts[1]) && $parts[1] !== '') {
                    $rawArgs = trim($parts[1]);
                    if (in_array(strtolower($ruleName), ['matches', 'regex'], true) && str_starts_with($rawArgs, '/')) {
                        $args = [$rawArgs];
                    } else {
                        $args = array_map(static fn(string $arg): string => trim($arg), explode(',', $parts[1]));
                    }
                }
                if ($ruleName !== '') {
                    $result[] = [
                        'name' => $ruleName,
                        'args' => array_values($args),
                    ];
                }
            }
            return $result;
        }

        if (is_array($validation)) {
            $result = [];
            foreach ($validation as $entry) {
                if (is_string($entry)) {
                    $result = [...$result, ...$this->parseValidationRules($entry)];
                } elseif (is_array($entry) && isset($entry[0]) && is_string($entry[0])) {
                    $ruleName = ltrim(trim($entry[0]), '+?*');
                    $rawArgs = array_slice($entry, 1);
                    $args = [];
                    foreach ($rawArgs as $arg) {
                        if (is_scalar($arg)) {
                            $args[] = (string)$arg;
                        }
                    }
                    if ($ruleName !== '') {
                        $result[] = [
                            'name' => $ruleName,
                            'args' => $args,
                        ];
                    }
                }
            }
            return $result;
        }

        return [];
    }

    /**
     * Splits a validation string by '|' only when outside a /.../ regex literal
     * inside matches/regex rules (respecting \/ escapes).
     *
     * @return list<string>
     */
    private function splitValidationRuleSegments(string $validation): array
    {
        $segments = [];
        $current = '';
        $length = strlen($validation);
        $inRegex = false;
        $escaped = false;

        for ($i = 0; $i < $length; $i++) {
            $ch = $validation[$i];

            if ($inRegex) {
                $current .= $ch;
                if ($escaped) {
                    $escaped = false;
                    continue;
                }
                if ($ch === '\\') {
                    $escaped = true;
                    continue;
                }
                if ($ch === '/') {
                    $inRegex = false;
                }
                continue;
            }

            if ($ch === '|') {
                $segments[] = $current;
                $current = '';
                continue;
            }

            if ($ch === '/') {
                $colonPos = strpos($current, ':');
                if ($colonPos !== false) {
                    $rulePrefix = ltrim(trim(substr($current, 0, $colonPos)), '+?*');
                    $rulePrefix = preg_replace('/^\(\d+\)/', '', $rulePrefix) ?? $rulePrefix;
                    $afterColon = trim(substr($current, $colonPos + 1));
                    if ($afterColon === '' && in_array(strtolower(trim($rulePrefix)), ['matches', 'regex'], true)) {
                        $inRegex = true;
                    }
                }
            }

            $current .= $ch;
        }

        $segments[] = $current;
        return $segments;
    }

    /**
     * Evaluates FormKit conditional expressions including compound AND/OR clauses,
     * comparisons (==, !=, ===, !==, >, >=, <, <=), truthy checks, and unary negation:
     * "$value.newsletter == true", "$value.country == 'DE' && $value.age >= 18", "!$value.skip"
     *
     * @param array<string, mixed> $scopePayload
     * @param array<string, mixed> $rootPayload
     */
    public function evaluateCondition(
        string $expression,
        array $scopePayload,
        array $rootPayload,
        bool $failClosed = false,
    ): bool {
        $expr = trim($expression);
        if ($expr === '') {
            return true;
        }

        // Split OR clauses first (lower precedence than AND)
        $orParts = $this->splitLogicalClauses($expr, '||');
        if (count($orParts) > 1) {
            foreach ($orParts as $orPart) {
                if ($this->evaluateCondition($orPart, $scopePayload, $rootPayload, $failClosed)) {
                    return true;
                }
            }
            return false;
        }

        // Split AND clauses
        $andParts = $this->splitLogicalClauses($expr, '&&');
        if (count($andParts) > 1) {
            foreach ($andParts as $andPart) {
                if (!$this->evaluateCondition($andPart, $scopePayload, $rootPayload, $failClosed)) {
                    return false;
                }
            }
            return true;
        }

        // Strip wrapping parentheses only when the opening '(' matches the final ')'
        if ($this->hasBalancedOuterParens($expr)) {
            $inner = trim(substr($expr, 1, -1));
            if ($inner !== '') {
                return $this->evaluateCondition($inner, $scopePayload, $rootPayload, $failClosed);
            }
        }

        // Unary negation for truthy checks: !$value.field or !$get(field).value
        if (str_starts_with($expr, '!')) {
            $inner = trim(substr($expr, 1));
            if ($inner !== '') {
                return !$this->evaluateCondition($inner, $scopePayload, $rootPayload, $failClosed);
            }
        }

        // Pattern: $get(fieldName).value / $value.field.path / fieldName with optional comparison operator
        if (preg_match('/^\$?(?:get\(([a-zA-Z0-9_.-]+)\)\.value|value\.([a-zA-Z0-9_.-]+)|([a-zA-Z0-9_.-]+))\s*(?:(===|!==|==|!=|>=|<=|>|<)\s*(.+))?$/', $expr, $matches) === 1) {
            $m1 = $matches[1] ?? '';
            $m2 = $matches[2] ?? '';
            $m3 = $matches[3] ?? '';
            $fieldKey = $m1 !== '' ? $m1 : ($m2 !== '' ? $m2 : $m3);
            $actualValue = $this->resolveConditionValue($fieldKey, $scopePayload, $rootPayload);

            $operator = $matches[4] ?? '';
            if ($operator === '') {
                return $this->isTruthyConditionValue($actualValue);
            }

            $rawExpected = trim($matches[5] ?? '');
            $expectedValue = $this->parseLiteralValue($rawExpected);

            return match ($operator) {
                '===' => $actualValue === $expectedValue,
                '!==' => $actualValue !== $expectedValue,
                '==' => $this->safeLooseEquals($actualValue, $expectedValue),
                '!=' => !$this->safeLooseEquals($actualValue, $expectedValue),
                '>' => is_numeric($actualValue) && is_numeric($expectedValue)
                    ? (float)$actualValue > (float)$expectedValue
                    : (is_scalar($actualValue) && is_scalar($expectedValue) && (string)$actualValue > (string)$expectedValue),
                '>=' => is_numeric($actualValue) && is_numeric($expectedValue)
                    ? (float)$actualValue >= (float)$expectedValue
                    : (is_scalar($actualValue) && is_scalar($expectedValue) && (string)$actualValue >= (string)$expectedValue),
                '<' => is_numeric($actualValue) && is_numeric($expectedValue)
                    ? (float)$actualValue < (float)$expectedValue
                    : (is_scalar($actualValue) && is_scalar($expectedValue) && (string)$actualValue < (string)$expectedValue),
                '<=' => is_numeric($actualValue) && is_numeric($expectedValue)
                    ? (float)$actualValue <= (float)$expectedValue
                    : (is_scalar($actualValue) && is_scalar($expectedValue) && (string)$actualValue <= (string)$expectedValue),
            };
        }

        return !$failClosed;
    }

    private function hasBalancedOuterParens(string $expr): bool
    {
        if (!str_starts_with($expr, '(') || !str_ends_with($expr, ')')) {
            return false;
        }
        $length = strlen($expr);
        $depth = 0;
        $inSingle = false;
        $inDouble = false;
        for ($i = 0; $i < $length; $i++) {
            $ch = $expr[$i];
            if ($ch === "'" && !$inDouble && ($i === 0 || $expr[$i - 1] !== '\\')) {
                $inSingle = !$inSingle;
            } elseif ($ch === '"' && !$inSingle && ($i === 0 || $expr[$i - 1] !== '\\')) {
                $inDouble = !$inDouble;
            } elseif (!$inSingle && !$inDouble) {
                if ($ch === '(') {
                    $depth++;
                } elseif ($ch === ')') {
                    $depth--;
                    if ($depth === 0 && $i < $length - 1) {
                        return false;
                    }
                }
            }
        }
        return $depth === 0;
    }

    /**
     * Type-aware equality check that avoids PHP magic-hash loose '==' pitfalls.
     */
    private function safeLooseEquals(mixed $actual, mixed $expected): bool
    {
        if (is_bool($expected)) {
            return $this->isTruthyConditionValue($actual) === $expected;
        }
        if (is_bool($actual)) {
            return $actual === $this->isTruthyConditionValue($expected);
        }
        if ($actual === null || $expected === null) {
            return $actual === $expected;
        }
        if (
            (is_int($expected) || is_float($expected)) && is_numeric($actual)
            || (is_int($actual) || is_float($actual)) && is_numeric($expected)
        ) {
            return (float)$actual === (float)$expected;
        }
        if (is_scalar($actual) && is_scalar($expected)) {
            return (string)$actual === (string)$expected;
        }

        return $actual === $expected;
    }

    /**
     * Splits an expression by '&&' or '||' outside of single/double-quoted string literals.
     *
     * @return list<string>
     */
    private function splitLogicalClauses(string $expr, string $delimiter): array
    {
        $parts = [];
        $current = '';
        $length = strlen($expr);
        $delimLen = strlen($delimiter);
        $inSingle = false;
        $inDouble = false;
        $depth = 0;

        for ($i = 0; $i < $length; $i++) {
            $ch = $expr[$i];
            if ($ch === "'" && !$inDouble && ($i === 0 || $expr[$i - 1] !== '\\')) {
                $inSingle = !$inSingle;
            } elseif ($ch === '"' && !$inSingle && ($i === 0 || $expr[$i - 1] !== '\\')) {
                $inDouble = !$inDouble;
            } elseif (!$inSingle && !$inDouble) {
                if ($ch === '(') {
                    $depth++;
                } elseif ($ch === ')' && $depth > 0) {
                    $depth--;
                } elseif ($depth === 0 && substr($expr, $i, $delimLen) === $delimiter) {
                    $parts[] = trim($current);
                    $current = '';
                    $i += $delimLen - 1;
                    continue;
                }
            }
            $current .= $ch;
        }

        $parts[] = trim($current);
        return array_values(array_filter($parts, static fn(string $part): bool => $part !== ''));
    }

    /**
     * Resolves flat or dot-notated field paths from scope/root payloads.
     *
     * @param array<string, mixed> $scopePayload
     * @param array<string, mixed> $rootPayload
     */
    private function resolveConditionValue(string $fieldKey, array $scopePayload, array $rootPayload): mixed
    {
        if (array_key_exists($fieldKey, $scopePayload)) {
            return $scopePayload[$fieldKey];
        }
        if (array_key_exists($fieldKey, $rootPayload)) {
            return $rootPayload[$fieldKey];
        }

        if (str_contains($fieldKey, '.')) {
            $segments = explode('.', $fieldKey);
            foreach ([$rootPayload, $scopePayload] as $source) {
                $cursor = $source;
                $found = true;
                foreach ($segments as $segment) {
                    if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                        $found = false;
                        break;
                    }
                    $cursor = $cursor[$segment];
                }
                if ($found) {
                    return $cursor;
                }
            }
        }

        return null;
    }

    private function isTruthyConditionValue(mixed $value): bool
    {
        if (is_array($value)) {
            return $value !== [];
        }
        if (is_string($value)) {
            return trim($value) !== '' && $value !== '0' && strtolower($value) !== 'false';
        }
        return (bool)$value;
    }

    private function parseLiteralValue(string $raw): mixed
    {
        if ($raw === 'true') {
            return true;
        }
        if ($raw === 'false') {
            return false;
        }
        if ($raw === 'null') {
            return null;
        }
        if (is_numeric($raw)) {
            return str_contains($raw, '.') ? (float)$raw : (int)$raw;
        }
        return trim($raw, "'\"");
    }

    /**
     * @param array<int, mixed> $nodes
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private function traverseAccessibility(array $nodes, array &$errors, array &$warnings): void
    {
        $nonInteractiveTypes = ['hidden', 'group', 'step', 'multi-step', 'submit', 'reset', 'html', 'contentElement', 'formkit_summary'];

        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            $formkitType = isset($node['$formkit']) && is_string($node['$formkit'])
                ? $node['$formkit']
                : null;

            if ($formkitType !== null && !in_array($formkitType, $nonInteractiveTypes, true)) {
                $name = isset($node['name']) && is_string($node['name']) && $node['name'] !== ''
                    ? $node['name']
                    : 'unnamed_' . $formkitType;

                $label = isset($node['label']) && is_string($node['label']) ? trim($node['label']) : '';
                $labelHtmlText = isset($node['labelHtml']) && is_string($node['labelHtml'])
                    ? trim(strip_tags($node['labelHtml']))
                    : '';
                $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
                $ariaLabel = isset($attrs['aria-label']) && is_string($attrs['aria-label'])
                    ? trim($attrs['aria-label'])
                    : (isset($node['aria-label']) && is_string($node['aria-label']) ? trim($node['aria-label']) : '');
                $ariaLabelledBy = isset($attrs['aria-labelledby']) && is_string($attrs['aria-labelledby'])
                    ? trim($attrs['aria-labelledby'])
                    : '';

                if ($label === '' && $labelHtmlText === '' && $ariaLabel === '' && $ariaLabelledBy === '') {
                    $errors[] = ValidationTranslator::translateBackend(
                        'formstudio.a11y.missing_label',
                        [$name, $formkitType]
                    );
                }

                $placeholder = isset($node['placeholder']) && is_string($node['placeholder'])
                    ? trim($node['placeholder'])
                    : (isset($attrs['placeholder']) && is_string($attrs['placeholder']) ? trim($attrs['placeholder']) : '');

                if ($placeholder !== '' && $label === '') {
                    $warnings[] = ValidationTranslator::translateBackend(
                        'formstudio.a11y.placeholder_without_label',
                        [$name]
                    );
                }
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $this->traverseAccessibility($node['children'], $errors, $warnings);
            }
        }
    }
}
