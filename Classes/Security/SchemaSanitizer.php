<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Security;

use Rzt\Formstudio\Input\InputMetadataInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use TYPO3\HtmlSanitizer\Behavior;
use TYPO3\HtmlSanitizer\Behavior\Attr;
use TYPO3\HtmlSanitizer\Behavior\CdataSection;
use TYPO3\HtmlSanitizer\Behavior\Comment;
use TYPO3\HtmlSanitizer\Behavior\RegExpAttrValue;
use TYPO3\HtmlSanitizer\Behavior\Tag;
use TYPO3\HtmlSanitizer\Sanitizer;
use TYPO3\HtmlSanitizer\Visitor\CommonVisitor;

/**
 * Sanitizes and validates FormKit JSON schemas, styling configurations,
 * inline/block HTML snippets, and redirect URLs to prevent XSS, raw DOM
 * injection ($el/$cmp/slots/sectionsSchema), and open redirects.
 */
final readonly class SchemaSanitizer
{
    public const ALLOWED_FORMKIT_TYPES = [
        'text',
        'email',
        'tel',
        'url',
        'number',
        'textarea',
        'select',
        'checkbox',
        'radio',
        'date',
        'file',
        'hidden',
        'altcha',
        'group',
        'repeater',
        'multi-step',
        'step',
        'html',
        'contentElement',
        'submit',
        'reset',
        'formkit_summary',
    ];

    /**
     * Node types that stay available even when a site restricts allowedNodeTypes.
     */
    public const STRUCTURAL_TYPES = ['multi-step', 'step', 'group', 'submit', 'reset'];

    private const FORBIDDEN_NODE_KEYS = [
        '$el',
        '$cmp',
        'sectionsschema',
        'sections-schema',
        'section-schema',
        'slots',
        'plugins',
        'v-html',
        '__proto__',
        'constructor',
        'prototype',
    ];

    private const ALLOWED_ON_KEYS = [
        'onvalue',
        'on-value',
    ];

    private const ALLOWED_ATTR_KEYS = [
        'aria-label',
        'aria-labelledby',
        'aria-describedby',
        'aria-required',
        'aria-invalid',
        'placeholder',
        'autocomplete',
        'inputmode',
        'min',
        'max',
        'step',
        'accept',
        'multiple',
        'rows',
        'cols',
        'maxlength',
        'minlength',
        'readonly',
        'disabled',
        'class',
        'id',
        'title',
        'pattern',
        'challengeEndpoint',
    ];

    private const INLINE_TAGS = [
        'a',
        'strong',
        'b',
        'em',
        'i',
        'u',
        'br',
        'span',
        'small',
        'code',
    ];

    /**
     * Elements removed together with their whole subtree (DOMPurify-like FORBID_CONTENTS).
     * Any other element that is not allow-listed is unwrapped: its children are kept and sanitized.
     */
    private const DROP_WITH_CONTENT_TAGS = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'template',
        'noscript', 'noembed', 'noframes', 'svg', 'math', 'textarea', 'select', 'option', 'title',
        'xmp', 'plaintext', 'head', 'meta', 'link', 'base', 'form', 'input', 'button',
    ];

    private const BLOCK_TAGS = [
        'a',
        'strong',
        'b',
        'em',
        'i',
        'u',
        'br',
        'span',
        'small',
        'code',
        'p',
        'div',
        'h2',
        'h3',
        'h4',
        'h5',
        'ul',
        'ol',
        'li',
        'blockquote',
        'hr',
    ];

    /**
     * Strict pattern every custom (extension-registered) input type name must match.
     */
    public const CUSTOM_TYPE_PATTERN = '/^[a-z][a-z0-9_-]{1,63}$/';

    private Sanitizer $inlineSanitizer;
    private Sanitizer $blockSanitizer;

    /**
     * @var list<string>
     */
    private array $customTypes;

    /**
     * @param iterable<InputMetadataInterface> $customInputs Services tagged `formstudio.input_metadata`
     */
    public function __construct(
        #[AutowireIterator('formstudio.input_metadata')]
        iterable $customInputs = [],
    ) {
        $customTypes = [];
        foreach ($customInputs as $input) {
            if (!$input instanceof InputMetadataInterface) {
                continue;
            }
            $type = $input->getType();
            if (preg_match(self::CUSTOM_TYPE_PATTERN, $type) === 1 && !in_array($type, self::ALLOWED_FORMKIT_TYPES, true)) {
                $customTypes[$type] = $type;
            }
        }
        $this->customTypes = array_values($customTypes);
        $this->inlineSanitizer = $this->createHtmlSanitizer('formkit-inline', self::INLINE_TAGS);
        $this->blockSanitizer = $this->createHtmlSanitizer('formkit-block', self::BLOCK_TAGS);
    }

    /**
     * Built-in plus registered custom input types.
     *
     * @return list<string>
     */
    public function getAllowedTypes(): array
    {
        return [...self::ALLOWED_FORMKIT_TYPES, ...$this->customTypes];
    }

    public function isAllowedType(string $type): bool
    {
        return in_array($type, self::ALLOWED_FORMKIT_TYPES, true) || in_array($type, $this->customTypes, true);
    }

    /**
     * Drops nodes whose `$formkit` type is not part of a site-level allow list
     * (Site Setting `formstudio.schema.allowedNodeTypes`).
     *
     * An empty allow list means "no restriction". Structural node types
     * (STRUCTURAL_TYPES: multi-step, step, group, submit, reset) are always kept
     * regardless of the list, because removing them would break form navigation
     * or make the form unsubmittable; all other types (including custom input
     * types and `html`) must be listed explicitly. Dropping a container also
     * drops its children.
     *
     * @param array<mixed, mixed> $nodes
     * @param list<string> $allowedTypes
     * @return list<array<string, mixed>>
     */
    public function filterByAllowedTypes(array $nodes, array $allowedTypes): array
    {
        $result = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if ($allowedTypes !== []) {
                $type = $node['$formkit'] ?? null;
                if (!is_string($type) || (!in_array($type, self::STRUCTURAL_TYPES, true) && !in_array($type, $allowedTypes, true))) {
                    continue;
                }
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $node['children'] = $this->filterByAllowedTypes($node['children'], $allowedTypes);
            }
            if (isset($node['then']) && is_array($node['then'])) {
                if (array_is_list($node['then'])) {
                    $node['then'] = $this->filterByAllowedTypes($node['then'], $allowedTypes);
                } else {
                    $filteredThen = $this->filterByAllowedTypes([$node['then']], $allowedTypes);
                    if ($filteredThen !== []) {
                        $node['then'] = $filteredThen[0];
                    } else {
                        unset($node['then']);
                    }
                }
            }
            /** @var array<string, mixed> $node */
            $result[] = $node;
        }

        return $result;
    }

    /**
     * Recursively sanitizes a FormKit schema node list.
     *
     * @param array<mixed, mixed> $nodes
     * @return list<array<string, mixed>>
     */
    public function sanitizeSchema(array $nodes): array
    {
        $sanitized = [];

        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            $formkitType = $node['$formkit'] ?? null;
            if (!is_string($formkitType) || !$this->isAllowedType($formkitType)) {
                continue;
            }

            /** @var array<string, mixed> $cleanNode */
            $cleanNode = [];
            foreach ($node as $key => $value) {
                if (!is_string($key)) {
                    continue;
                }

                if ($this->isForbiddenNodeKey($key)) {
                    continue;
                }

                if ($key === 'attrs') {
                    if (is_array($value)) {
                        $cleanNode['attrs'] = $this->sanitizeAttrs($value);
                    }
                    continue;
                }

                if ($key === 'labelHtml') {
                    if (is_string($value)) {
                        $cleanNode['labelHtml'] = $this->sanitizeInlineHtml($value);
                    }
                    continue;
                }

                if ($key === 'innerHtml') {
                    if (is_string($value)) {
                        $cleanNode['innerHtml'] = $this->sanitizeBlockHtml($value);
                    }
                    continue;
                }

                // Hand-written / exported definitions often carry the notice markup as `content`; the renderer only
                // knows `innerHtml`, which left such blocks empty. Treat `content` as an alias on html nodes.
                if ($key === 'content' && $formkitType === 'html') {
                    if (is_string($value) && !isset($node['innerHtml'])) {
                        $cleanNode['innerHtml'] = $this->sanitizeBlockHtml($value);
                    }
                    continue;
                }

                if ($key === 'outerClass') {
                    if (is_string($value)) {
                        $cleanNode['outerClass'] = $this->sanitizeClassList($value);
                    }
                    continue;
                }

                if ($key === 'children') {
                    if (is_array($value)) {
                        $cleanNode['children'] = $this->sanitizeSchema($value);
                    }
                    continue;
                }

                if ($key === 'then') {
                    if (is_array($value)) {
                        if (array_is_list($value)) {
                            $cleanNode['then'] = $this->sanitizeSchema($value);
                        } else {
                            $sanitizedThen = $this->sanitizeSchema([$value]);
                            if ($sanitizedThen !== []) {
                                $cleanNode['then'] = $sanitizedThen[0];
                            }
                        }
                    }
                    continue;
                }

                $cleanNode[$key] = $value;
            }

            $cleanNode['$formkit'] = $formkitType;
            $sanitized[] = $cleanNode;
        }

        return $sanitized;
    }

    /**
     * Inspects a raw schema for disallowed node types or dangerous FormKit schema constructs.
     *
     * @param array<mixed, mixed> $nodes
     * @return list<string>
     */
    public function findDisallowedConstructs(array $nodes, string $path = 'schema'): array
    {
        $issues = [];

        foreach ($nodes as $index => $node) {
            $nodePath = $path . '[' . (string)$index . ']';
            if (!is_array($node)) {
                $issues[] = sprintf('%s must be an object/array.', $nodePath);
                continue;
            }

            $formkitType = $node['$formkit'] ?? null;
            if (!is_string($formkitType) || !$this->isAllowedType($formkitType)) {
                $issues[] = sprintf('%s has disallowed or missing $formkit type.', $nodePath);
            }

            foreach (array_keys($node) as $key) {
                if (!is_string($key)) {
                    continue;
                }
                if ($this->isForbiddenNodeKey($key)) {
                    $issues[] = sprintf('%s contains forbidden key "%s".', $nodePath, $key);
                }
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $issues = [...$issues, ...$this->findDisallowedConstructs($node['children'], $nodePath . '.children')];
            }

            if (isset($node['then']) && is_array($node['then'])) {
                $thenNodes = array_is_list($node['then']) ? $node['then'] : [$node['then']];
                $issues = [...$issues, ...$this->findDisallowedConstructs($thenNodes, $nodePath . '.then')];
            }
        }

        return $issues;
    }

    /**
     * Normalizes and restricts form styling properties.
     *
     * @param array<mixed, mixed> $styling
     * @return array{
     *     floatingLabels: bool,
     *     labelLayout: string,
     *     density: string,
     *     radius: string,
     *     surface: string,
     *     accentColor: string,
     *     submitAlign: string,
     *     submitLabel: string,
     *     customFormClass: string
     * }
     */
    public function sanitizeStyling(array $styling): array
    {
        $accentColor = isset($styling['accentColor']) && is_string($styling['accentColor'])
            && preg_match('/^#[0-9a-fA-F]{6}$/', trim($styling['accentColor'])) === 1
            ? trim($styling['accentColor'])
            : '#2563eb';

        $labelLayout = ($styling['labelLayout'] ?? '') === 'horizontal' ? 'horizontal' : 'stacked';

        $density = in_array($styling['density'] ?? '', ['compact', 'comfortable', 'spacious'], true)
            ? (string)$styling['density']
            : 'comfortable';

        $radius = in_array($styling['radius'] ?? '', ['sharp', 'rounded', 'pill'], true)
            ? (string)$styling['radius']
            : 'rounded';

        $surface = in_array($styling['surface'] ?? '', ['clean', 'card', 'tinted'], true)
            ? (string)$styling['surface']
            : 'card';

        $submitAlign = in_array($styling['submitAlign'] ?? '', ['left', 'full', 'right'], true)
            ? (string)$styling['submitAlign']
            : 'left';

        $floatingLabels = filter_var($styling['floatingLabels'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $submitLabel = '';
        if (isset($styling['submitLabel']) && is_string($styling['submitLabel'])) {
            $submitLabel = $this->sanitizePlainText($styling['submitLabel']);
        }

        $customFormClass = isset($styling['customFormClass']) && is_string($styling['customFormClass'])
            ? $this->sanitizeClassList($styling['customFormClass'])
            : '';

        return [
            'floatingLabels' => $floatingLabels,
            'labelLayout' => $labelLayout,
            'density' => $density,
            'radius' => $radius,
            'surface' => $surface,
            'accentColor' => $accentColor,
            'submitAlign' => $submitAlign,
            'submitLabel' => $submitLabel,
            'customFormClass' => $customFormClass,
        ];
    }

    public function sanitizeInlineHtml(string $html): string
    {
        if ($html === '') {
            return '';
        }

        return $this->inlineSanitizer->sanitize($html);
    }

    public function sanitizeBlockHtml(string $html): string
    {
        if ($html === '') {
            return '';
        }

        return $this->blockSanitizer->sanitize($html);
    }

    /**
     * Sanitizes multi-language form translation overlays (e.g. file-based form definitions).
     *
     * @param array<mixed, mixed> $translations
     * @return array<string, mixed>
     */
    public function sanitizeTranslations(array $translations): array
    {
        $sanitized = [];

        foreach ($translations as $topKey => $topValue) {
            if (!is_string($topKey)) {
                continue;
            }

            if ($topKey === '_translationFile') {
                if (!is_string($topValue)) {
                    continue;
                }
                $cleanFile = $this->sanitizeTranslationFilePath($topValue);
                if ($cleanFile !== null) {
                    $sanitized['_translationFile'] = $cleanFile;
                }
                continue;
            }

            if (preg_match('/^[a-zA-Z]{2,3}(?:[_-][a-zA-Z0-9]{2,8})*$/', $topKey) !== 1 || !is_array($topValue)) {
                continue;
            }

            $cleanLangBlock = $this->sanitizeLanguageTranslationBlock($topValue);
            if ($cleanLangBlock !== []) {
                $sanitized[$topKey] = $cleanLangBlock;
            }
        }

        return $sanitized;
    }

    /**
     * Sanitizes a single-language translation overlay (`translation_overlay_json`).
     *
     * @param array<mixed, mixed> $rawOverlay
     * @return array<string, mixed>
     */
    public function sanitizeSingleLanguageOverlay(array $rawOverlay): array
    {
        return $this->sanitizeLanguageTranslationBlock($rawOverlay);
    }

    /**
     * Validates that a redirect target URL is safe (no XSS schemes, control chars, or protocol-relative redirects).
     */
    public function isSafeRedirectUrl(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }

        $trimmed = trim($url);
        if ($trimmed === '') {
            return false;
        }

        if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/\\') || str_starts_with($trimmed, '\\')) {
            return false;
        }

        if (preg_match('/^(?:javascript|data|vbscript):/i', $trimmed) === 1) {
            return false;
        }

        if (preg_match('/^t3:\/\/page(?:[?#].*)?$/i', $trimmed) === 1) {
            return true;
        }

        if (str_starts_with($trimmed, '/')) {
            return true;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = (string)($parts['host'] ?? '');

        return in_array($scheme, ['http', 'https'], true) && $host !== '';
    }

    /**
     * @param array<mixed, mixed> $attrs
     * @return array<string, string|int|float|bool>
     */
    private function sanitizeAttrs(array $attrs): array
    {
        $sanitized = [];

        foreach ($attrs as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }

            if (in_array($key, self::ALLOWED_ATTR_KEYS, true) || preg_match('/^data-[a-z0-9-]+$/', $key) === 1) {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    private function sanitizePlainText(string $value): string
    {
        $stripped = strip_tags($value);
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/u', '', $stripped) ?? $stripped;
        return trim($cleaned);
    }

    private function sanitizeTranslationFilePath(string $value): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || str_contains($trimmed, '..')) {
            return null;
        }
        if (!str_starts_with($trimmed, 'EXT:') && !str_starts_with($trimmed, 'LLL:EXT:')) {
            return null;
        }
        return $trimmed;
    }

    /**
     * @param array<mixed, mixed> $block
     * @return array<string, mixed>
     */
    private function sanitizeLanguageTranslationBlock(array $block): array
    {
        $cleanBlock = [];

        foreach (['title', 'submitLabel'] as $textProp) {
            if (isset($block[$textProp]) && is_string($block[$textProp])) {
                $cleanText = $this->sanitizePlainText($block[$textProp]);
                if ($cleanText !== '') {
                    $cleanBlock[$textProp] = $cleanText;
                }
            }
        }

        if (isset($block['fields']) && is_array($block['fields'])) {
            $cleanFields = [];
            foreach ($block['fields'] as $fieldKey => $fieldConfig) {
                if (
                    !is_string($fieldKey)
                    || $fieldKey === ''
                    || preg_match('/[\x00-\x1F\x7F]/', $fieldKey) === 1
                    || in_array(strtolower($fieldKey), ['__proto__', 'constructor', 'prototype'], true)
                    || !is_array($fieldConfig)
                ) {
                    continue;
                }

                $cleanField = $this->sanitizeFieldTranslationEntry($fieldConfig);
                if ($cleanField !== []) {
                    $cleanFields[$fieldKey] = $cleanField;
                }
            }
            if ($cleanFields !== []) {
                $cleanBlock['fields'] = $cleanFields;
            }
        }

        if (isset($block['finishers']) && is_array($block['finishers'])) {
            $cleanFinishers = [];
            foreach ($block['finishers'] as $finisherIndex => $finisherConfig) {
                if (
                    (!is_int($finisherIndex) && !ctype_digit($finisherIndex))
                    || !is_array($finisherConfig)
                ) {
                    continue;
                }

                $cleanFinisher = $this->sanitizeFinisherTranslationEntry($finisherConfig);
                if ($cleanFinisher !== []) {
                    $cleanFinishers[(string)$finisherIndex] = $cleanFinisher;
                }
            }
            if ($cleanFinishers !== []) {
                $cleanBlock['finishers'] = $cleanFinishers;
            }
        }

        return $cleanBlock;
    }

    /**
     * @param array<mixed, mixed> $entry
     * @return array<string, mixed>
     */
    private function sanitizeFieldTranslationEntry(array $entry): array
    {
        $clean = [];

        foreach (['label', 'placeholder', 'help', 'nextLabel', 'prevLabel'] as $textKey) {
            if (isset($entry[$textKey]) && is_string($entry[$textKey])) {
                $textVal = $this->sanitizePlainText($entry[$textKey]);
                if ($textVal !== '') {
                    $clean[$textKey] = $textVal;
                }
            }
        }

        if (isset($entry['labelHtml']) && is_string($entry['labelHtml'])) {
            $htmlVal = trim($this->sanitizeInlineHtml($entry['labelHtml']));
            if ($htmlVal !== '') {
                $clean['labelHtml'] = $htmlVal;
            }
        }

        if (isset($entry['innerHtml']) && is_string($entry['innerHtml'])) {
            $htmlVal = trim($this->sanitizeBlockHtml($entry['innerHtml']));
            if ($htmlVal !== '') {
                $clean['innerHtml'] = $htmlVal;
            }
        }

        if (isset($entry['options']) && is_array($entry['options'])) {
            $cleanOptions = [];
            foreach ($entry['options'] as $optVal => $optLabel) {
                if (!is_string($optLabel)) {
                    continue;
                }
                $optKeyStr = (string)$optVal;
                if (
                    preg_match('/[\x00-\x1F\x7F]/', $optKeyStr) === 1
                    || in_array(strtolower($optKeyStr), ['__proto__', 'constructor', 'prototype'], true)
                ) {
                    continue;
                }
                $cleanLabel = $this->sanitizePlainText($optLabel);
                if ($cleanLabel !== '') {
                    $cleanOptions[$optKeyStr] = $cleanLabel;
                }
            }
            if ($cleanOptions !== []) {
                $clean['options'] = $cleanOptions;
            }
        }

        return $clean;
    }

    /**
     * @param array<mixed, mixed> $entry
     * @return array<string, string>
     */
    private function sanitizeFinisherTranslationEntry(array $entry): array
    {
        $clean = [];

        foreach (['subject', 'buttonLabel'] as $textKey) {
            if (isset($entry[$textKey]) && is_string($entry[$textKey])) {
                $textVal = $this->sanitizePlainText($entry[$textKey]);
                if ($textVal !== '') {
                    $clean[$textKey] = $textVal;
                }
            }
        }

        if (isset($entry['messageHtml']) && is_string($entry['messageHtml'])) {
            $htmlVal = trim($this->sanitizeBlockHtml($entry['messageHtml']));
            if ($htmlVal !== '') {
                $clean['messageHtml'] = $htmlVal;
            }
        }

        return $clean;
    }

    private function sanitizeClassList(string $classes): string
    {
        $tokens = preg_split('/\s+/', trim($classes)) ?: [];
        $safeTokens = [];

        foreach ($tokens as $token) {
            if ($token !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $token) === 1) {
                $safeTokens[] = $token;
            }
        }

        return implode(' ', $safeTokens);
    }

    private function isForbiddenNodeKey(string $key): bool
    {
        if ($key === 'innerHTML' || $key === 'outerHTML') {
            return true;
        }
        $lowerKey = strtolower($key);
        if (in_array($lowerKey, self::FORBIDDEN_NODE_KEYS, true)) {
            return true;
        }
        if (str_starts_with($lowerKey, 'on') && !in_array($lowerKey, self::ALLOWED_ON_KEYS, true)) {
            return true;
        }
        return false;
    }

    /**
     * @param list<string> $allowedTags
     */
    private function createHtmlSanitizer(string $name, array $allowedTags): Sanitizer
    {
        $classAttr = (new Attr('class'))->addValues(new RegExpAttrValue('/^[a-zA-Z0-9_\s-]+$/'));
        $hrefAttr = (new Attr('href'))->addValues(new RegExpAttrValue('/^(?:(?:https?:\/\/|mailto:|tel:|#|\/(?![\/\\\\]))[^\x00-\x1F\x7F]*|t3:\/\/(?:page|file)\?[a-zA-Z0-9_=&%.-]+(?:#[a-zA-Z0-9_.-]+)?)$/i'));
        $targetAttr = (new Attr('target'))->addValues(new RegExpAttrValue('/^_(?:blank|self)$/'));
        $relAttr = (new Attr('rel'))->addValues(new RegExpAttrValue('/^(?:noopener(?:\s+noreferrer)?|noreferrer(?:\s+noopener)?)$/'));

        $tags = [];
        foreach ($allowedTags as $tagName) {
            $flags = in_array($tagName, ['br', 'hr'], true) ? Tag::BLUNT : Tag::ALLOW_CHILDREN;
            $tag = new Tag($tagName, $flags);
            if ($tagName !== 'code') {
                $tag->addAttrs($classAttr);
            }
            if ($tagName === 'a') {
                $tag->addAttrs($hrefAttr, $targetAttr, $relAttr);
            }
            $tags[] = $tag;
        }

        $behavior = (new Behavior())
            ->withFlags(Behavior::REMOVE_UNEXPECTED_CHILDREN)
            ->withName($name)
            ->withoutNodes(new Comment(), new CdataSection())
            ->withTags(...$tags);

        $allowed = array_fill_keys($allowedTags, true);
        $dropped = array_fill_keys(self::DROP_WITH_CONTENT_TAGS, true);

        // Unwrap non-allow-listed elements (keeping their sanitized children) before the regular
        // behavior-based pass; dangerous containers are dropped together with their subtree.
        return new class ($behavior, $allowed, $dropped) extends Sanitizer {
            /**
             * @param array<string, true> $allowed
             * @param array<string, true> $dropped
             */
            public function __construct(Behavior $behavior, private readonly array $allowed, private readonly array $dropped)
            {
                parent::__construct($behavior, new CommonVisitor($behavior));
            }

            protected function parse(string $html): \DOMDocumentFragment
            {
                $fragment = parent::parse($html);
                $this->unwrap($fragment);

                return $fragment;
            }

            private function unwrap(\DOMNode $parent): void
            {
                foreach (iterator_to_array($parent->childNodes) as $child) {
                    if (!$child instanceof \DOMElement) {
                        continue;
                    }
                    $name = strtolower($child->nodeName);
                    if (isset($this->dropped[$name])) {
                        $parent->removeChild($child);
                        continue;
                    }
                    $this->unwrap($child);
                    if (isset($this->allowed[$name])) {
                        continue;
                    }
                    while ($child->firstChild !== null) {
                        $parent->insertBefore($child->firstChild, $child);
                    }
                    $parent->removeChild($child);
                }
            }
        };
    }
}
