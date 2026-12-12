<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Rendering;

use Rzt\Formstudio\Security\SchemaSanitizer;

/**
 * Server-side progressive-enhancement HTML renderer for FormKit JSON schemas.
 *
 * Emits accessible, FormKit-compatible markup (`formkit-outer`, `formkit-wrapper`,
 * `formkit-label`, `formkit-inner`, `formkit-input`, `formkit-help`, `formkit-messages`,
 * `formkit-fieldset`, `formkit-legend`) so `frontend-form.css` styles both JS and
 * no-JS submissions identically.
 */
final readonly class SchemaHtmlRenderer
{
    private const TEXT_LIKE_TYPES = [
        'text',
        'email',
        'tel',
        'url',
        'number',
        'date',
        'password',
        'search',
    ];

    private const SAFE_SCALAR_ATTRIBUTES = [
        'placeholder',
        'autocomplete',
        'inputmode',
        'min',
        'max',
        'step',
        'maxlength',
        'minlength',
        'pattern',
        'title',
        'aria-label',
        'aria-labelledby',
    ];

    private const SAFE_BOOLEAN_ATTRIBUTES = [
        'readonly',
        'disabled',
    ];

    public function __construct(
        private ?SchemaSanitizer $schemaSanitizer = null,
    ) {}

    /**
     * @param array<int, mixed> $schema
     * @param array<string, mixed> $options
     */
    public function render(array $schema, array $options): string
    {
        $formUid = isset($options['formUid']) && is_numeric($options['formUid']) ? (int)$options['formUid'] : 0;
        $formIdentifier = isset($options['formIdentifier']) && is_string($options['formIdentifier']) ? $options['formIdentifier'] : '';
        $pageUid = isset($options['pageUid']) && is_numeric($options['pageUid']) ? (int)$options['pageUid'] : 0;
        $contentElementUid = isset($options['contentElementUid']) && is_numeric($options['contentElementUid']) ? (int)$options['contentElementUid'] : 0;
        $locale = isset($options['locale']) && is_string($options['locale']) ? trim($options['locale']) : '';

        $rawSubmitEndpoint = isset($options['submitEndpoint']) && is_string($options['submitEndpoint']) && trim($options['submitEndpoint']) !== ''
            ? trim($options['submitEndpoint'])
            : '/_formstudio/submit';
        $submitEndpoint = $this->isSafeUrl($rawSubmitEndpoint) ? $rawSubmitEndpoint : '/_formstudio/submit';

        $rawReturnUrl = isset($options['returnUrl']) && is_string($options['returnUrl']) && trim($options['returnUrl']) !== ''
            ? trim($options['returnUrl'])
            : '/';
        $returnUrl = $this->isSafeUrl($rawReturnUrl) ? $rawReturnUrl : '/';

        $noJsToken = isset($options['noJsToken']) && is_string($options['noJsToken']) ? $options['noJsToken'] : '';
        $styling = is_array($options['styling'] ?? null) ? $options['styling'] : [];
        $i18n = $this->normalizeI18n(is_array($options['i18n'] ?? null) ? $options['i18n'] : []);
        $spamProtection = ($options['spamProtection'] ?? 'honeypot') === 'off' ? 'off' : 'honeypot';

        $rawValues = is_array($options['values'] ?? null) ? $options['values'] : [];
        /** @var array<string, mixed> $values */
        $values = $rawValues;

        $errors = $this->normalizeErrors(is_array($options['errors'] ?? null) ? $options['errors'] : []);
        $formError = isset($options['formError']) && is_string($options['formError']) ? trim($options['formError']) : '';

        $result = is_array($options['result'] ?? null) ? $options['result'] : null;

        $rawDomId = isset($options['formDomId']) && is_string($options['formDomId']) && trim($options['formDomId']) !== ''
            ? trim($options['formDomId'])
            : sprintf('formstudio-form-%d-%d', $contentElementUid, $formUid);
        $formDomId = $this->sanitizeIdToken($rawDomId);

        $submitLabel = $this->resolveSubmitLabel($options, $styling);
        $containerOpen = $this->renderContainerOpen($styling);

        if ($result !== null) {
            return $containerOpen . $this->renderResultBanner($result, $i18n) . '</div>';
        }

        if ($spamProtection === 'off') {
            $disabledMsg = $this->msg($i18n, 'error.nojs_disabled', 'Form submission without JavaScript is disabled on this site. Please enable JavaScript and reload the page.');
            return '<noscript>'
                . $containerOpen
                . '<div class="tx-formstudio-error-banner" role="alert"><p>' . $this->esc($disabledMsg) . '</p></div>'
                . '</div></noscript>';
        }

        /** @var array<string, string> $fieldIdMap */
        $fieldIdMap = [];
        /** @var array<string, true> $usedIds */
        $usedIds = [];

        $hasState = ($options['hasState'] ?? false) === true || $errors !== [] || $formError !== '';

        $hiddenInputs = $this->renderHiddenMetadata(
            $formUid,
            $formIdentifier,
            $pageUid,
            $contentElementUid,
            $noJsToken,
            $returnUrl,
            $locale
        );

        $honeypotHtml = $this->renderHoneypot($formDomId, $i18n);

        $fieldsHtml = $this->renderNodes(
            $schema,
            $values,
            $errors,
            '',
            $formDomId,
            $i18n,
            false,
            $hasState,
            $fieldIdMap,
            $usedIds
        );

        if (!$this->containsSubmitNode($schema)) {
            $fieldsHtml .= '<div class="formkit-actions"><button type="submit" class="formkit-input">'
                . $this->esc($submitLabel)
                . '</button></div>';
        }

        $errorSummaryHtml = $this->renderErrorSummary($formError, $errors, $fieldIdMap, $i18n);

        return $containerOpen
            . '<form id="' . $this->esc($formDomId . '-form') . '" class="formkit-form" method="post" enctype="multipart/form-data" action="' . $this->esc($submitEndpoint) . '">'
            . $hiddenInputs
            . $honeypotHtml
            . $errorSummaryHtml
            . $fieldsHtml
            . '</form>'
            . '</div>';
    }

    /**
     * @param array<mixed, mixed> $styling
     */
    private function renderContainerOpen(array $styling): string
    {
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
        $accentColor = isset($styling['accentColor']) && is_string($styling['accentColor']) && preg_match('/^#[0-9a-fA-F]{6}$/', trim($styling['accentColor'])) === 1
            ? trim($styling['accentColor'])
            : '#2563eb';
        $customFormClass = isset($styling['customFormClass']) && is_string($styling['customFormClass'])
            ? $this->sanitizeClassList($styling['customFormClass'])
            : '';

        $classes = trim('tx-formstudio-container ' . $customFormClass);

        return '<div class="' . $this->esc($classes) . '"'
            . ' data-fk-layout="' . $this->esc($labelLayout) . '"'
            . ' data-fk-density="' . $this->esc($density) . '"'
            . ' data-fk-radius="' . $this->esc($radius) . '"'
            . ' data-fk-surface="' . $this->esc($surface) . '"'
            . ' data-fk-submit-align="' . $this->esc($submitAlign) . '"'
            . ' style="--fk-form-accent: ' . $this->esc($accentColor) . ';">';
    }

    /**
     * @param array<mixed, mixed> $result
     * @param array<string, string> $i18n
     */
    private function renderResultBanner(array $result, array $i18n): string
    {
        $rawThankYouHtml = isset($result['thankYouHtml']) && is_string($result['thankYouHtml'])
            ? trim($result['thankYouHtml'])
            : '';
        $thankYouHtml = $rawThankYouHtml !== ''
            ? trim($this->getSanitizer()->sanitizeBlockHtml($rawThankYouHtml))
            : '';

        $downloads = [];
        if (isset($result['downloads']) && is_array($result['downloads'])) {
            foreach ($result['downloads'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $url = isset($item['url']) && is_string($item['url']) ? trim($item['url']) : '';
                if ($url === '' || !$this->isSafeUrl($url)) {
                    continue;
                }
                $fileName = isset($item['fileName']) && is_string($item['fileName']) ? $item['fileName'] : '';
                $label = '';
                if (isset($item['label']) && is_string($item['label']) && trim($item['label']) !== '') {
                    $label = trim($item['label']);
                } elseif (isset($item['buttonLabel']) && is_string($item['buttonLabel']) && trim($item['buttonLabel']) !== '') {
                    $label = trim($item['buttonLabel']);
                } else {
                    $label = $this->msg($i18n, 'ui.download_default', 'Download');
                }
                $downloads[] = [
                    'url' => $url,
                    'label' => $label,
                    'fileName' => $fileName,
                ];
            }
        }

        $html = '<div class="tx-formstudio-success-banner" role="status" aria-live="polite" tabindex="-1">';
        if ($thankYouHtml !== '') {
            $html .= '<div class="tx-formstudio-success-message">' . $thankYouHtml . '</div>';
        } else {
            $fallbackMsg = $downloads !== []
                ? $this->msg($i18n, 'ui.success_download', $this->msg($i18n, 'ui.success_default', 'Thank you! Your submission has been received.'))
                : $this->msg($i18n, 'ui.success_default', 'Thank you! Your submission has been received.');
            $html .= '<p class="tx-formstudio-success-message">' . $this->esc($fallbackMsg) . '</p>';
        }

        if ($downloads !== []) {
            $html .= '<div class="tx-formstudio-download-list">';
            foreach ($downloads as $dl) {
                $html .= '<a href="' . $this->esc($dl['url']) . '" download="' . $this->esc($dl['fileName']) . '" class="tx-formstudio-download-btn">'
                    . $this->esc($dl['label'])
                    . '</a>';
            }
            $html .= '</div>';
        }

        $html .= '</div>';
        return $html;
    }

    private function renderHiddenMetadata(
        int $formUid,
        string $formIdentifier,
        int $pageUid,
        int $contentElementUid,
        string $noJsToken,
        string $returnUrl,
        string $locale,
    ): string {
        $inputs = [
            '_formstudio_nojs' => '1',
            'formUid' => (string)$formUid,
            'formIdentifier' => $formIdentifier,
            'pageUid' => (string)$pageUid,
            'contentElementUid' => (string)$contentElementUid,
            'csrfToken' => $noJsToken,
            '_formstudio_return_url' => $returnUrl,
        ];
        if ($locale !== '') {
            $inputs['locale'] = $locale;
        }

        $html = '';
        foreach ($inputs as $name => $value) {
            $html .= '<input type="hidden" name="' . $this->esc($name) . '" value="' . $this->esc($value) . '">';
        }
        return $html;
    }

    /**
     * @param array<string, string> $i18n
     */
    private function renderHoneypot(string $formDomId, array $i18n): string
    {
        $hpId = $formDomId . '_hp';
        $label = $this->msg($i18n, 'ui.honeypot_label', 'Leave this field empty');

        return '<div class="tx-formstudio-hp" aria-hidden="true">'
            . '<label for="' . $this->esc($hpId) . '">' . $this->esc($label) . '</label>'
            . '<input type="text" id="' . $this->esc($hpId) . '" name="_formstudio_hp" value="" tabindex="-1" autocomplete="off">'
            . '</div>';
    }

    /**
     * @param array<string, list<string>> $errors
     * @param array<string, string> $fieldIdMap
     * @param array<string, string> $i18n
     */
    private function renderErrorSummary(
        string $formError,
        array $errors,
        array $fieldIdMap,
        array $i18n,
    ): string {
        if ($formError === '' && $errors === []) {
            return '';
        }

        $html = '<div class="tx-formstudio-error-banner tx-formstudio-error-summary" role="alert">';
        if ($formError !== '') {
            $html .= '<p>' . $this->esc($formError) . '</p>';
        } elseif ($errors !== []) {
            $heading = $this->msg($i18n, 'ui.error_summary_heading', 'Please correct the following errors:');
            $html .= '<p>' . $this->esc($heading) . '</p>';
        }

        if ($errors !== []) {
            $html .= '<ul>';
            foreach ($errors as $fieldPath => $messages) {
                $targetId = $fieldIdMap[$fieldPath] ?? null;
                foreach ($messages as $message) {
                    if ($targetId !== null && $targetId !== '') {
                        $html .= '<li><a href="#' . $this->esc($targetId) . '">' . $this->esc($message) . '</a></li>';
                    } else {
                        $html .= '<li>' . $this->esc($message) . '</li>';
                    }
                }
            }
            $html .= '</ul>';
        }

        $html .= '</div>';
        return $html;
    }

    /**
     * @param array<int, mixed> $nodes
     * @param array<string, mixed> $scopeValues
     * @param array<string, list<string>> $errors
     * @param array<string, string> $i18n
     * @param array<string, string> $fieldIdMap
     * @param array<string, true> $usedIds
     */
    private function renderNodes(
        array $nodes,
        array $scopeValues,
        array $errors,
        string $pathPrefix,
        string $formDomId,
        array $i18n,
        bool $insideConditional,
        bool $hasState,
        array &$fieldIdMap,
        array &$usedIds,
    ): string {
        $html = '';
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $html .= $this->renderSingleNode(
                $node,
                $scopeValues,
                $errors,
                $pathPrefix,
                $formDomId,
                $i18n,
                $insideConditional,
                $hasState,
                $fieldIdMap,
                $usedIds
            );
        }
        return $html;
    }

    /**
     * @param array<mixed, mixed> $rawNode
     * @param array<string, mixed> $scopeValues
     * @param array<string, list<string>> $errors
     * @param array<string, string> $i18n
     * @param array<string, string> $fieldIdMap
     * @param array<string, true> $usedIds
     */
    private function renderSingleNode(
        array $rawNode,
        array $scopeValues,
        array $errors,
        string $pathPrefix,
        string $formDomId,
        array $i18n,
        bool $insideConditional,
        bool $hasState,
        array &$fieldIdMap,
        array &$usedIds,
    ): string {
        $type = isset($rawNode['$formkit']) && is_string($rawNode['$formkit']) ? $rawNode['$formkit'] : '';
        if ($type === '' || in_array($type, ['altcha', 'formkit_summary'], true)) {
            return '';
        }

        $hasOwnCondition = isset($rawNode['if']) && is_string($rawNode['if']) && trim($rawNode['if']) !== '';
        $isConditional = $insideConditional || $hasOwnCondition;
        $outerClass = isset($rawNode['outerClass']) && is_string($rawNode['outerClass'])
            ? $this->sanitizeClassList($rawNode['outerClass'])
            : '';

        if ($type === 'html') {
            $rawHtml = isset($rawNode['innerHtml']) && is_string($rawNode['innerHtml']) ? $rawNode['innerHtml'] : '';
            $sanitizedHtml = $this->getSanitizer()->sanitizeBlockHtml($rawHtml);
            $classes = trim('formkit-html-notice tx-formstudio-html-block ' . $outerClass);
            $condHtml = $hasOwnCondition ? $this->renderConditionalHint($i18n) : '';
            return '<div class="' . $this->esc($classes) . '">' . $sanitizedHtml . $condHtml . '</div>';
        }

        if ($type === 'contentElement') {
            $renderedHtml = '';
            if (isset($rawNode['_renderedHtml']) && is_string($rawNode['_renderedHtml'])) {
                $renderedHtml = $rawNode['_renderedHtml'];
            } elseif (isset($rawNode['renderedHtml']) && is_string($rawNode['renderedHtml'])) {
                $renderedHtml = $rawNode['renderedHtml'];
            }
            $classes = trim('tx-formstudio-embedded-ce tx-formstudio-content-element ' . $outerClass);
            $condHtml = $hasOwnCondition ? $this->renderConditionalHint($i18n) : '';
            return '<div class="' . $this->esc($classes) . '">' . $renderedHtml . $condHtml . '</div>';
        }

        $name = isset($rawNode['name']) && is_string($rawNode['name']) && trim($rawNode['name']) !== ''
            ? trim($rawNode['name'])
            : '';
        $fieldPath = $name !== ''
            ? ($pathPrefix !== '' ? $pathPrefix . '.' . $name : $name)
            : $pathPrefix;

        if ($type === 'submit' || $type === 'reset') {
            return $this->renderActionButton($rawNode, $type, $name, $outerClass, $hasOwnCondition, $i18n);
        }

        if ($type === 'group') {
            return $this->renderGroup(
                $rawNode,
                $scopeValues,
                $errors,
                $name,
                $fieldPath,
                $pathPrefix,
                $formDomId,
                $i18n,
                $isConditional,
                $hasOwnCondition,
                $hasState,
                $outerClass,
                $fieldIdMap,
                $usedIds
            );
        }

        if ($type === 'multi-step') {
            return $this->renderMultiStep(
                $rawNode,
                $scopeValues,
                $errors,
                $name,
                $fieldPath,
                $pathPrefix,
                $formDomId,
                $i18n,
                $isConditional,
                $hasOwnCondition,
                $hasState,
                $outerClass,
                $fieldIdMap,
                $usedIds
            );
        }

        if ($type === 'step') {
            return $this->renderStep(
                $rawNode,
                $scopeValues,
                $errors,
                $name,
                $fieldPath,
                $pathPrefix,
                $formDomId,
                $i18n,
                $isConditional,
                $hasOwnCondition,
                $hasState,
                $fieldIdMap,
                $usedIds
            );
        }

        if ($type === 'repeater') {
            return $this->renderRepeater(
                $rawNode,
                $scopeValues,
                $errors,
                $name,
                $fieldPath,
                $formDomId,
                $i18n,
                $isConditional,
                $hasOwnCondition,
                $hasState,
                $outerClass,
                $fieldIdMap,
                $usedIds
            );
        }

        if ($name === '') {
            return '';
        }

        $hasSubmittedValue = array_key_exists($name, $scopeValues);
        $value = $hasSubmittedValue
            ? $scopeValues[$name]
            : ($hasState ? null : ($rawNode['value'] ?? null));

        $fieldErrors = $errors[$fieldPath] ?? [];
        $inputName = $this->buildDataInputName($fieldPath);
        $fieldId = $this->allocateFieldId($formDomId, $fieldPath, $usedIds);

        if ($type === 'hidden') {
            $scalarVal = is_scalar($value) ? (string)$value : '';
            return '<input type="hidden" id="' . $this->esc($fieldId) . '" name="' . $this->esc($inputName) . '" value="' . $this->esc($scalarVal) . '">';
        }

        $label = isset($rawNode['label']) && is_string($rawNode['label']) ? $rawNode['label'] : '';
        $help = isset($rawNode['help']) && is_string($rawNode['help']) ? $rawNode['help'] : '';
        $isRequired = !$isConditional && $this->hasRequiredRule($rawNode['validation'] ?? null);
        $hasErrors = $fieldErrors !== [];

        $helpId = $help !== '' ? $fieldId . '_help' : '';
        $condId = $hasOwnCondition ? $fieldId . '_cond' : '';
        $messagesId = $hasErrors ? $fieldId . '_errors' : '';
        $describedByIds = array_values(array_filter([$helpId, $condId, $messagesId], static fn(string $id): bool => $id !== ''));
        $describedByAttr = $describedByIds !== [] ? ' aria-describedby="' . $this->esc(implode(' ', $describedByIds)) . '"' : '';

        $rendered = '';
        if (in_array($type, self::TEXT_LIKE_TYPES, true)) {
            $fieldIdMap[$fieldPath] = $fieldId;
            $rendered = $this->renderTextLikeField(
                $rawNode,
                $type,
                $fieldId,
                $inputName,
                $label,
                $value,
                $isRequired,
                $hasErrors,
                $describedByAttr,
                $outerClass,
                $help,
                $helpId,
                $hasOwnCondition,
                $condId,
                $fieldErrors,
                $messagesId,
                $i18n
            );
        } elseif ($type === 'textarea') {
            $fieldIdMap[$fieldPath] = $fieldId;
            $rendered = $this->renderTextareaField(
                $rawNode,
                $fieldId,
                $inputName,
                $label,
                $value,
                $isRequired,
                $hasErrors,
                $describedByAttr,
                $outerClass,
                $help,
                $helpId,
                $hasOwnCondition,
                $condId,
                $fieldErrors,
                $messagesId,
                $i18n
            );
        } elseif ($type === 'select') {
            $fieldIdMap[$fieldPath] = $fieldId;
            $rendered = $this->renderSelectField(
                $rawNode,
                $fieldId,
                $inputName,
                $label,
                $value,
                $isRequired,
                $hasErrors,
                $describedByAttr,
                $outerClass,
                $help,
                $helpId,
                $hasOwnCondition,
                $condId,
                $fieldErrors,
                $messagesId,
                $i18n
            );
        } elseif ($type === 'radio') {
            $rendered = $this->renderRadioField(
                $rawNode,
                $fieldPath,
                $fieldId,
                $inputName,
                $label,
                $value,
                $isRequired,
                $hasErrors,
                $describedByAttr,
                $outerClass,
                $help,
                $helpId,
                $hasOwnCondition,
                $condId,
                $fieldErrors,
                $messagesId,
                $i18n,
                $fieldIdMap
            );
        } elseif ($type === 'checkbox') {
            $rendered = $this->renderCheckboxField(
                $rawNode,
                $fieldPath,
                $fieldId,
                $inputName,
                $label,
                $value,
                $isRequired,
                $hasErrors,
                $describedByAttr,
                $outerClass,
                $help,
                $helpId,
                $hasOwnCondition,
                $condId,
                $fieldErrors,
                $messagesId,
                $i18n,
                $fieldIdMap
            );
        } elseif ($type === 'file') {
            $fieldIdMap[$fieldPath] = $fieldId;
            $rendered = $this->renderFileField(
                $rawNode,
                $fieldPath,
                $fieldId,
                $label,
                $isRequired,
                $hasErrors,
                $describedByAttr,
                $outerClass,
                $help,
                $helpId,
                $hasOwnCondition,
                $condId,
                $fieldErrors,
                $messagesId,
                $i18n
            );
        }

        if (isset($rawNode['then']) && is_array($rawNode['then'])) {
            $thenNodes = array_is_list($rawNode['then']) ? $rawNode['then'] : [$rawNode['then']];
            $rendered .= $this->renderNodes(
                $thenNodes,
                $scopeValues,
                $errors,
                $pathPrefix,
                $formDomId,
                $i18n,
                true,
                $hasState,
                $fieldIdMap,
                $usedIds
            );
        }

        return $rendered;
    }

    /**
     * @param array<mixed, mixed> $node
     * @param list<string> $fieldErrors
     * @param array<string, string> $i18n
     */
    private function renderTextLikeField(
        array $node,
        string $type,
        string $fieldId,
        string $inputName,
        string $label,
        mixed $value,
        bool $isRequired,
        bool $hasErrors,
        string $describedByAttr,
        string $outerClass,
        string $help,
        string $helpId,
        bool $hasOwnCondition,
        string $condId,
        array $fieldErrors,
        string $messagesId,
        array $i18n,
    ): string {
        $scalarVal = is_scalar($value) ? (string)$value : '';
        $extraAttrs = $this->buildExtraInputAttrs($node, self::SAFE_SCALAR_ATTRIBUTES);

        $html = $this->openOuter($type, $outerClass, $hasErrors);
        $html .= '<div class="formkit-wrapper">';
        if ($label !== '') {
            $html .= '<label class="formkit-label" for="' . $this->esc($fieldId) . '">' . $this->esc($label) . '</label>';
        }
        $html .= '<div class="formkit-inner">';
        $html .= '<input type="' . $this->esc($type) . '" id="' . $this->esc($fieldId) . '" name="' . $this->esc($inputName) . '" class="formkit-input" value="' . $this->esc($scalarVal) . '"'
            . ($isRequired ? ' required' : '')
            . ($hasErrors ? ' aria-invalid="true"' : '')
            . $describedByAttr
            . $extraAttrs
            . '>';
        $html .= '</div></div>';
        $html .= $this->renderFieldFooter($help, $helpId, $hasOwnCondition, $condId, $fieldErrors, $messagesId, $i18n);
        $html .= '</div>';

        return $html;
    }

    /**
     * @param array<mixed, mixed> $node
     * @param list<string> $fieldErrors
     * @param array<string, string> $i18n
     */
    private function renderTextareaField(
        array $node,
        string $fieldId,
        string $inputName,
        string $label,
        mixed $value,
        bool $isRequired,
        bool $hasErrors,
        string $describedByAttr,
        string $outerClass,
        string $help,
        string $helpId,
        bool $hasOwnCondition,
        string $condId,
        array $fieldErrors,
        string $messagesId,
        array $i18n,
    ): string {
        $scalarVal = is_scalar($value) ? (string)$value : '';
        $extraAttrs = $this->buildExtraInputAttrs($node, [...self::SAFE_SCALAR_ATTRIBUTES, 'rows', 'cols']);

        $html = $this->openOuter('textarea', $outerClass, $hasErrors);
        $html .= '<div class="formkit-wrapper">';
        if ($label !== '') {
            $html .= '<label class="formkit-label" for="' . $this->esc($fieldId) . '">' . $this->esc($label) . '</label>';
        }
        $html .= '<div class="formkit-inner">';
        $html .= '<textarea id="' . $this->esc($fieldId) . '" name="' . $this->esc($inputName) . '" class="formkit-input"'
            . ($isRequired ? ' required' : '')
            . ($hasErrors ? ' aria-invalid="true"' : '')
            . $describedByAttr
            . $extraAttrs
            . '>' . $this->esc($scalarVal) . '</textarea>';
        $html .= '</div></div>';
        $html .= $this->renderFieldFooter($help, $helpId, $hasOwnCondition, $condId, $fieldErrors, $messagesId, $i18n);
        $html .= '</div>';

        return $html;
    }

    /**
     * @param array<mixed, mixed> $node
     * @param list<string> $fieldErrors
     * @param array<string, string> $i18n
     */
    private function renderSelectField(
        array $node,
        string $fieldId,
        string $inputName,
        string $label,
        mixed $value,
        bool $isRequired,
        bool $hasErrors,
        string $describedByAttr,
        string $outerClass,
        string $help,
        string $helpId,
        bool $hasOwnCondition,
        string $condId,
        array $fieldErrors,
        string $messagesId,
        array $i18n,
    ): string {
        $isMultiple = $this->isAttrTruthy($node, 'multiple');
        $effectiveName = $isMultiple ? $inputName . '[]' : $inputName;
        $placeholder = $this->resolveNodeAttrString($node, 'placeholder');
        $extraAttrs = $this->buildExtraInputAttrs($node, ['title', 'aria-label', 'aria-labelledby']);

        $selectedValues = $this->normalizeSelectedValues($value);
        $options = $this->normalizeOptions($node['options'] ?? []);

        $html = $this->openOuter('select', $outerClass, $hasErrors);
        $html .= '<div class="formkit-wrapper">';
        if ($label !== '') {
            $html .= '<label class="formkit-label" for="' . $this->esc($fieldId) . '">' . $this->esc($label) . '</label>';
        }
        $html .= '<div class="formkit-inner">';
        $html .= '<select id="' . $this->esc($fieldId) . '" name="' . $this->esc($effectiveName) . '" class="formkit-input"'
            . ($isMultiple ? ' multiple' : '')
            . ($isRequired ? ' required' : '')
            . ($hasErrors ? ' aria-invalid="true"' : '')
            . $describedByAttr
            . $extraAttrs
            . '>';

        if ($placeholder !== '' && !$isMultiple) {
            $placeholderSelected = $selectedValues === [] || $selectedValues === [''];
            $html .= '<option value=""' . ($placeholderSelected ? ' selected' : '') . '>' . $this->esc($placeholder) . '</option>';
        }

        foreach ($options as $opt) {
            $isSelected = in_array($opt['value'], $selectedValues, true);
            $html .= '<option value="' . $this->esc($opt['value']) . '"'
                . ($isSelected ? ' selected' : '')
                . ($opt['disabled'] ? ' disabled' : '')
                . '>' . $this->esc($opt['label']) . '</option>';
        }

        $html .= '</select>';
        $html .= '</div></div>';
        $html .= $this->renderFieldFooter($help, $helpId, $hasOwnCondition, $condId, $fieldErrors, $messagesId, $i18n);
        $html .= '</div>';

        return $html;
    }

    /**
     * @param array<mixed, mixed> $node
     * @param list<string> $fieldErrors
     * @param array<string, string> $i18n
     * @param array<string, string> $fieldIdMap
     */
    private function renderRadioField(
        array $node,
        string $fieldPath,
        string $fieldId,
        string $inputName,
        string $label,
        mixed $value,
        bool $isRequired,
        bool $hasErrors,
        string $describedByAttr,
        string $outerClass,
        string $help,
        string $helpId,
        bool $hasOwnCondition,
        string $condId,
        array $fieldErrors,
        string $messagesId,
        array $i18n,
        array &$fieldIdMap,
    ): string {
        $options = $this->normalizeOptions($node['options'] ?? []);
        $selectedValues = $this->normalizeSelectedValues($value);
        $nodeDisabled = $this->isAttrTruthy($node, 'disabled');

        $html = $this->openOuter('radio', $outerClass, $hasErrors, true);
        $html .= '<fieldset class="formkit-fieldset" id="' . $this->esc($fieldId) . '"'
            . ($hasErrors ? ' aria-invalid="true"' : '')
            . $describedByAttr
            . '>';
        if ($label !== '') {
            $html .= '<legend class="formkit-legend">' . $this->esc($label) . '</legend>';
        }

        if ($options !== []) {
            $html .= '<ul class="formkit-options">';
            foreach ($options as $idx => $opt) {
                $optId = $fieldId . '_' . $idx;
                if ($idx === 0) {
                    $fieldIdMap[$fieldPath] = $optId;
                }
                $isChecked = in_array($opt['value'], $selectedValues, true);
                $isDisabled = $nodeDisabled || $opt['disabled'];
                $html .= '<li class="formkit-option"><div class="formkit-wrapper">'
                    . '<input type="radio" class="formkit-input" id="' . $this->esc($optId) . '" name="' . $this->esc($inputName) . '" value="' . $this->esc($opt['value']) . '"'
                    . ($isChecked ? ' checked' : '')
                    . ($isRequired ? ' required' : '')
                    . ($isDisabled ? ' disabled' : '')
                    . '>'
                    . '<label class="formkit-label" for="' . $this->esc($optId) . '">' . $this->esc($opt['label']) . '</label>'
                    . '</div></li>';
            }
            $html .= '</ul>';
        } else {
            $fieldIdMap[$fieldPath] = $fieldId;
        }

        $html .= '</fieldset>';
        $html .= $this->renderFieldFooter($help, $helpId, $hasOwnCondition, $condId, $fieldErrors, $messagesId, $i18n);
        $html .= '</div>';

        return $html;
    }

    /**
     * @param array<mixed, mixed> $node
     * @param list<string> $fieldErrors
     * @param array<string, string> $i18n
     * @param array<string, string> $fieldIdMap
     */
    private function renderCheckboxField(
        array $node,
        string $fieldPath,
        string $fieldId,
        string $inputName,
        string $label,
        mixed $value,
        bool $isRequired,
        bool $hasErrors,
        string $describedByAttr,
        string $outerClass,
        string $help,
        string $helpId,
        bool $hasOwnCondition,
        string $condId,
        array $fieldErrors,
        string $messagesId,
        array $i18n,
        array &$fieldIdMap,
    ): string {
        $options = isset($node['options']) && is_array($node['options']) && $node['options'] !== []
            ? $this->normalizeOptions($node['options'])
            : [];
        $nodeDisabled = $this->isAttrTruthy($node, 'disabled');

        if ($options !== []) {
            $selectedValues = $this->normalizeSelectedValues($value);
            $html = $this->openOuter('checkbox', $outerClass, $hasErrors, true);
            $html .= '<fieldset class="formkit-fieldset" id="' . $this->esc($fieldId) . '"'
                . ($hasErrors ? ' aria-invalid="true"' : '')
                . $describedByAttr
                . '>';
            if ($label !== '') {
                $html .= '<legend class="formkit-legend">' . $this->esc($label) . '</legend>';
            }
            $html .= '<ul class="formkit-options">';
            foreach ($options as $idx => $opt) {
                $optId = $fieldId . '_' . $idx;
                if ($idx === 0) {
                    $fieldIdMap[$fieldPath] = $optId;
                }
                $isChecked = in_array($opt['value'], $selectedValues, true);
                $isDisabled = $nodeDisabled || $opt['disabled'];
                $html .= '<li class="formkit-option"><div class="formkit-wrapper">'
                    . '<input type="checkbox" class="formkit-input" id="' . $this->esc($optId) . '" name="' . $this->esc($inputName . '[]') . '" value="' . $this->esc($opt['value']) . '"'
                    . ($isChecked ? ' checked' : '')
                    . ($isDisabled ? ' disabled' : '')
                    . '>'
                    . '<label class="formkit-label" for="' . $this->esc($optId) . '">' . $this->esc($opt['label']) . '</label>'
                    . '</div></li>';
            }
            $html .= '</ul></fieldset>';
            $html .= $this->renderFieldFooter($help, $helpId, $hasOwnCondition, $condId, $fieldErrors, $messagesId, $i18n);
            $html .= '</div>';

            return $html;
        }

        $fieldIdMap[$fieldPath] = $fieldId;
        $onValue = '1';
        if (isset($node['onValue']) && is_scalar($node['onValue']) && (string)$node['onValue'] !== '') {
            $onValue = (string)$node['onValue'];
        } elseif (isset($node['on-value']) && is_scalar($node['on-value']) && (string)$node['on-value'] !== '') {
            $onValue = (string)$node['on-value'];
        }

        $isChecked = in_array($value, [true, 1, '1', 'yes', 'on', 'true', $onValue], true);

        $labelHtml = isset($node['labelHtml']) && is_string($node['labelHtml']) && trim($node['labelHtml']) !== ''
            ? $this->getSanitizer()->sanitizeInlineHtml($node['labelHtml'])
            : '';

        $html = $this->openOuter('checkbox', $outerClass, $hasErrors);
        $html .= '<div class="formkit-wrapper">';
        $html .= '<input type="checkbox" class="formkit-input" id="' . $this->esc($fieldId) . '" name="' . $this->esc($inputName) . '" value="' . $this->esc($onValue) . '"'
            . ($isChecked ? ' checked' : '')
            . ($isRequired ? ' required' : '')
            . ($nodeDisabled ? ' disabled' : '')
            . ($hasErrors ? ' aria-invalid="true"' : '')
            . $describedByAttr
            . '>';
        if ($labelHtml !== '') {
            $html .= '<label class="formkit-label" for="' . $this->esc($fieldId) . '">' . $labelHtml . '</label>';
        } elseif ($label !== '') {
            $html .= '<label class="formkit-label" for="' . $this->esc($fieldId) . '">' . $this->esc($label) . '</label>';
        }
        $html .= '</div>';
        $html .= $this->renderFieldFooter($help, $helpId, $hasOwnCondition, $condId, $fieldErrors, $messagesId, $i18n);
        $html .= '</div>';

        return $html;
    }

    /**
     * @param array<mixed, mixed> $node
     * @param list<string> $fieldErrors
     * @param array<string, string> $i18n
     */
    private function renderFileField(
        array $node,
        string $fieldPath,
        string $fieldId,
        string $label,
        bool $isRequired,
        bool $hasErrors,
        string $describedByAttr,
        string $outerClass,
        string $help,
        string $helpId,
        bool $hasOwnCondition,
        string $condId,
        array $fieldErrors,
        string $messagesId,
        array $i18n,
    ): string {
        $isMultiple = $this->isAttrTruthy($node, 'multiple');
        $accept = $this->resolveNodeAttrString($node, 'accept');
        $disabled = $this->isAttrTruthy($node, 'disabled');

        $html = $this->openOuter('file', $outerClass, $hasErrors);
        $html .= '<div class="formkit-wrapper">';
        if ($label !== '') {
            $html .= '<label class="formkit-label" for="' . $this->esc($fieldId) . '">' . $this->esc($label) . '</label>';
        }
        $html .= '<div class="formkit-inner">';
        $html .= '<input type="file" id="' . $this->esc($fieldId) . '" name="files[' . $this->esc($fieldPath) . '][]" class="formkit-input"'
            . ($accept !== '' ? ' accept="' . $this->esc($accept) . '"' : '')
            . ($isMultiple ? ' multiple' : '')
            . ($isRequired ? ' required' : '')
            . ($disabled ? ' disabled' : '')
            . ($hasErrors ? ' aria-invalid="true"' : '')
            . $describedByAttr
            . '>';
        $html .= '</div></div>';
        $html .= $this->renderFieldFooter($help, $helpId, $hasOwnCondition, $condId, $fieldErrors, $messagesId, $i18n);
        $html .= '</div>';

        return $html;
    }

    /**
     * @param array<mixed, mixed> $node
     * @param array<string, string> $i18n
     */
    private function renderActionButton(
        array $node,
        string $type,
        string $name,
        string $outerClass,
        bool $hasOwnCondition,
        array $i18n,
    ): string {
        $fallbackLabel = $type === 'reset' ? 'Reset' : 'Submit';
        $label = isset($node['label']) && is_string($node['label']) && trim($node['label']) !== ''
            ? trim($node['label'])
            : $fallbackLabel;
        $disabled = $this->isAttrTruthy($node, 'disabled');

        $outerClasses = trim(
            'formkit-outer '
            . ($type === 'reset' ? 'tx-formstudio-reset-outer ' : '')
            . $outerClass
        );
        $btnClasses = $type === 'reset' ? 'formkit-input tx-formstudio-reset' : 'formkit-input';

        $html = '<div class="' . $this->esc($outerClasses) . '" data-type="' . $this->esc($type) . '">';
        $html .= '<button type="' . $this->esc($type) . '" class="' . $this->esc($btnClasses) . '"'
            . ($name !== '' ? ' name="' . $this->esc($name) . '"' : '')
            . ($disabled ? ' disabled' : '')
            . '>' . $this->esc($label) . '</button>';
        if ($hasOwnCondition) {
            $html .= $this->renderConditionalHint($i18n);
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * @param array<mixed, mixed> $node
     * @param array<string, mixed> $scopeValues
     * @param array<string, list<string>> $errors
     * @param array<string, string> $i18n
     * @param array<string, string> $fieldIdMap
     * @param array<string, true> $usedIds
     */
    private function renderGroup(
        array $node,
        array $scopeValues,
        array $errors,
        string $name,
        string $fieldPath,
        string $pathPrefix,
        string $formDomId,
        array $i18n,
        bool $isConditional,
        bool $hasOwnCondition,
        bool $hasState,
        string $outerClass,
        array &$fieldIdMap,
        array &$usedIds,
    ): string {
        $label = isset($node['label']) && is_string($node['label']) ? $node['label'] : '';
        $help = isset($node['help']) && is_string($node['help']) ? $node['help'] : '';
        $children = isset($node['children']) && is_array($node['children']) ? $node['children'] : [];

        $nextPrefix = $name !== '' ? $fieldPath : $pathPrefix;
        $nestedValues = $name !== ''
            ? (is_array($scopeValues[$name] ?? null) ? $scopeValues[$name] : [])
            : $scopeValues;

        $html = $this->openOuter('group', $outerClass, false);
        $html .= '<fieldset class="formkit-fieldset formkit-group-fieldset">';
        if ($label !== '') {
            $html .= '<legend class="formkit-legend">' . $this->esc($label) . '</legend>';
        }
        if ($help !== '') {
            $html .= '<div class="formkit-help">' . $this->esc($help) . '</div>';
        }
        if ($hasOwnCondition) {
            $html .= $this->renderConditionalHint($i18n);
        }
        /** @var array<string, mixed> $nestedValues */
        $html .= $this->renderNodes(
            $children,
            $nestedValues,
            $errors,
            $nextPrefix,
            $formDomId,
            $i18n,
            $isConditional,
            $hasState,
            $fieldIdMap,
            $usedIds
        );
        $html .= '</fieldset></div>';

        return $html;
    }

    /**
     * @param array<mixed, mixed> $node
     * @param array<string, mixed> $scopeValues
     * @param array<string, list<string>> $errors
     * @param array<string, string> $i18n
     * @param array<string, string> $fieldIdMap
     * @param array<string, true> $usedIds
     */
    private function renderMultiStep(
        array $node,
        array $scopeValues,
        array $errors,
        string $name,
        string $fieldPath,
        string $pathPrefix,
        string $formDomId,
        array $i18n,
        bool $isConditional,
        bool $hasOwnCondition,
        bool $hasState,
        string $outerClass,
        array &$fieldIdMap,
        array &$usedIds,
    ): string {
        $children = isset($node['children']) && is_array($node['children']) ? $node['children'] : [];
        $nextPrefix = $name !== '' ? $fieldPath : $pathPrefix;
        $nestedValues = $name !== ''
            ? (is_array($scopeValues[$name] ?? null) ? $scopeValues[$name] : [])
            : $scopeValues;

        $html = $this->openOuter('multi-step', $outerClass, false);
        if ($hasOwnCondition) {
            $html .= $this->renderConditionalHint($i18n);
        }
        /** @var array<string, mixed> $nestedValues */
        $html .= $this->renderNodes(
            $children,
            $nestedValues,
            $errors,
            $nextPrefix,
            $formDomId,
            $i18n,
            $isConditional,
            $hasState,
            $fieldIdMap,
            $usedIds
        );
        $html .= '</div>';

        return $html;
    }

    /**
     * @param array<mixed, mixed> $node
     * @param array<string, mixed> $scopeValues
     * @param array<string, list<string>> $errors
     * @param array<string, string> $i18n
     * @param array<string, string> $fieldIdMap
     * @param array<string, true> $usedIds
     */
    private function renderStep(
        array $node,
        array $scopeValues,
        array $errors,
        string $name,
        string $fieldPath,
        string $pathPrefix,
        string $formDomId,
        array $i18n,
        bool $isConditional,
        bool $hasOwnCondition,
        bool $hasState,
        array &$fieldIdMap,
        array &$usedIds,
    ): string {
        $children = isset($node['children']) && is_array($node['children']) ? $node['children'] : [];
        $label = isset($node['label']) && is_string($node['label']) ? $node['label'] : '';
        $help = isset($node['help']) && is_string($node['help']) ? $node['help'] : '';

        $nextPrefix = $name !== '' ? $fieldPath : $pathPrefix;
        $nestedValues = $name !== ''
            ? (is_array($scopeValues[$name] ?? null) ? $scopeValues[$name] : [])
            : $scopeValues;

        $html = '<fieldset class="formkit-fieldset formkit-step-fieldset">';
        if ($label !== '') {
            $html .= '<legend class="formkit-legend">' . $this->esc($label) . '</legend>';
        }
        if ($help !== '') {
            $html .= '<div class="formkit-help">' . $this->esc($help) . '</div>';
        }
        if ($hasOwnCondition) {
            $html .= $this->renderConditionalHint($i18n);
        }
        /** @var array<string, mixed> $nestedValues */
        $html .= $this->renderNodes(
            $children,
            $nestedValues,
            $errors,
            $nextPrefix,
            $formDomId,
            $i18n,
            $isConditional,
            $hasState,
            $fieldIdMap,
            $usedIds
        );
        $html .= '</fieldset>';

        return $html;
    }

    /**
     * @param array<mixed, mixed> $node
     * @param array<string, mixed> $scopeValues
     * @param array<string, list<string>> $errors
     * @param array<string, string> $i18n
     * @param array<string, string> $fieldIdMap
     * @param array<string, true> $usedIds
     */
    private function renderRepeater(
        array $node,
        array $scopeValues,
        array $errors,
        string $name,
        string $fieldPath,
        string $formDomId,
        array $i18n,
        bool $isConditional,
        bool $hasOwnCondition,
        bool $hasState,
        string $outerClass,
        array &$fieldIdMap,
        array &$usedIds,
    ): string {
        if ($name === '') {
            return '';
        }

        $label = isset($node['label']) && is_string($node['label']) ? $node['label'] : '';
        $help = isset($node['help']) && is_string($node['help']) ? $node['help'] : '';
        $children = isset($node['children']) && is_array($node['children']) ? $node['children'] : [];

        $rawItems = is_array($scopeValues[$name] ?? null) ? array_values($scopeValues[$name]) : [];
        if ($rawItems === []) {
            $rawItems = [[]];
        }

        $html = $this->openOuter('repeater', $outerClass, false);
        $html .= '<fieldset class="formkit-fieldset formkit-group-fieldset">';
        if ($label !== '') {
            $html .= '<legend class="formkit-legend">' . $this->esc($label) . '</legend>';
        }
        if ($help !== '') {
            $html .= '<div class="formkit-help">' . $this->esc($help) . '</div>';
        }
        if ($hasOwnCondition) {
            $html .= $this->renderConditionalHint($i18n);
        }

        foreach ($rawItems as $index => $itemValues) {
            $itemScope = is_array($itemValues) ? $itemValues : [];
            /** @var array<string, mixed> $itemScope */
            $html .= $this->renderNodes(
                $children,
                $itemScope,
                $errors,
                $fieldPath . '.' . (string)$index,
                $formDomId,
                $i18n,
                $isConditional,
                $hasState,
                $fieldIdMap,
                $usedIds
            );
        }

        $html .= '</fieldset></div>';
        return $html;
    }

    private function openOuter(
        string $type,
        string $outerClass,
        bool $hasErrors,
        bool $isMultiple = false,
    ): string {
        $classes = trim('formkit-outer ' . $outerClass);
        return '<div class="' . $this->esc($classes) . '"'
            . ' data-type="' . $this->esc($type) . '"'
            . ($isMultiple ? ' data-multiple="true"' : '')
            . ($hasErrors ? ' data-invalid="true"' : '')
            . '>';
    }

    /**
     * @param list<string> $fieldErrors
     * @param array<string, string> $i18n
     */
    private function renderFieldFooter(
        string $help,
        string $helpId,
        bool $hasOwnCondition,
        string $condId,
        array $fieldErrors,
        string $messagesId,
        array $i18n,
    ): string {
        $html = '';
        if ($help !== '') {
            $html .= '<div class="formkit-help" id="' . $this->esc($helpId) . '">' . $this->esc($help) . '</div>';
        }
        if ($hasOwnCondition) {
            $html .= $this->renderConditionalHint($i18n, $condId);
        }
        if ($fieldErrors !== []) {
            $html .= '<ul class="formkit-messages" id="' . $this->esc($messagesId) . '">';
            foreach ($fieldErrors as $err) {
                $html .= '<li class="formkit-message" data-message-type="error">' . $this->esc($err) . '</li>';
            }
            $html .= '</ul>';
        }
        return $html;
    }

    /**
     * @param array<string, string> $i18n
     */
    private function renderConditionalHint(array $i18n, string $id = ''): string
    {
        $hint = $this->msg($i18n, 'ui.conditional_hint', 'Only needed if the matching condition above applies.');
        return '<p class="formkit-help tx-formstudio-conditional-hint"'
            . ($id !== '' ? ' id="' . $this->esc($id) . '"' : '')
            . '>' . $this->esc($hint) . '</p>';
    }

    /**
     * @param array<mixed, mixed> $nodes
     */
    private function containsSubmitNode(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['$formkit'] ?? null) === 'submit') {
                return true;
            }
            if (isset($node['children']) && is_array($node['children']) && $this->containsSubmitNode($node['children'])) {
                return true;
            }
            if (isset($node['then']) && is_array($node['then'])) {
                $thenNodes = array_is_list($node['then']) ? $node['then'] : [$node['then']];
                if ($this->containsSubmitNode($thenNodes)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param array<mixed, mixed> $node
     * @param list<string> $allowedScalarKeys
     */
    private function buildExtraInputAttrs(array $node, array $allowedScalarKeys): string
    {
        $attrsMap = [];
        $nodeAttrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];

        foreach ($allowedScalarKeys as $key) {
            $val = $node[$key] ?? ($nodeAttrs[$key] ?? null);
            if (is_scalar($val) && !is_bool($val)) {
                $strVal = (string)$val;
                if ($strVal !== '') {
                    $attrsMap[$key] = $strVal;
                }
            }
        }

        foreach ($nodeAttrs as $key => $val) {
            if (is_string($key) && str_starts_with($key, 'data-') && !in_array($key, ['data-type', 'data-invalid', 'data-multiple'], true) && preg_match('/^data-[a-z0-9-]+$/', $key) === 1 && is_scalar($val)) {
                $attrsMap[$key] = is_bool($val) ? ($val ? 'true' : 'false') : (string)$val;
            }
        }

        $html = '';
        foreach ($attrsMap as $attrName => $attrVal) {
            $html .= ' ' . $attrName . '="' . $this->esc($attrVal) . '"';
        }

        foreach (self::SAFE_BOOLEAN_ATTRIBUTES as $boolAttr) {
            if ($this->isAttrTruthy($node, $boolAttr)) {
                $html .= ' ' . $boolAttr;
            }
        }

        return $html;
    }

    /**
     * @param array<mixed, mixed> $node
     */
    private function isAttrTruthy(array $node, string $key): bool
    {
        $nodeAttrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        $val = $node[$key] ?? ($nodeAttrs[$key] ?? null);
        if ($val === null) {
            return false;
        }
        if (is_bool($val)) {
            return $val;
        }
        if (is_int($val) || is_float($val)) {
            return (int)$val !== 0;
        }
        if (is_string($val)) {
            $lower = strtolower(trim($val));
            return $lower === 'true' || $lower === '1' || $lower === strtolower($key);
        }
        return false;
    }

    /**
     * @param array<mixed, mixed> $node
     */
    private function resolveNodeAttrString(array $node, string $key): string
    {
        $nodeAttrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        $val = $node[$key] ?? ($nodeAttrs[$key] ?? null);
        return is_scalar($val) && !is_bool($val) ? trim((string)$val) : '';
    }

    /**
     * @return list<array{value: string, label: string, disabled: bool}>
     */
    private function normalizeOptions(mixed $rawOptions): array
    {
        if (!is_array($rawOptions)) {
            return [];
        }

        $normalized = [];
        foreach ($rawOptions as $key => $option) {
            if (is_array($option)) {
                if (!array_key_exists('value', $option) || !is_scalar($option['value'])) {
                    continue;
                }
                $optValue = (string)$option['value'];
                $optLabel = isset($option['label']) && is_scalar($option['label'])
                    ? (string)$option['label']
                    : $optValue;
                $optDisabled = !empty($option['disabled']) || !empty($option['attrs']['disabled'] ?? false);
                $normalized[] = [
                    'value' => $optValue,
                    'label' => $optLabel,
                    'disabled' => $optDisabled,
                ];
            } elseif (is_scalar($option)) {
                $optLabel = (string)$option;
                $optValue = is_string($key) ? $key : $optLabel;
                $normalized[] = [
                    'value' => $optValue,
                    'label' => $optLabel,
                    'disabled' => false,
                ];
            }
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private function normalizeSelectedValues(mixed $value): array
    {
        if (is_array($value)) {
            $result = [];
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $result[] = (string)$item;
                }
            }
            return $result;
        }
        if (is_scalar($value) && !is_bool($value)) {
            return [(string)$value];
        }
        if (is_bool($value)) {
            return [$value ? '1' : '0'];
        }
        return [];
    }

    private function hasRequiredRule(mixed $validation): bool
    {
        return $this->hasValidationRuleNamed($validation, ['required', 'accepted']);
    }

    /**
     * @param list<string> $targetRules
     */
    private function hasValidationRuleNamed(mixed $validation, array $targetRules): bool
    {
        if (is_string($validation)) {
            foreach (explode('|', $validation) as $segment) {
                $clean = ltrim(trim($segment), '+?*');
                $clean = preg_replace('/^\(\d+\)/', '', $clean) ?? $clean;
                $ruleName = strtolower(trim(explode(':', $clean, 2)[0]));
                if (in_array($ruleName, $targetRules, true)) {
                    return true;
                }
            }
            return false;
        }

        if (is_array($validation)) {
            foreach ($validation as $entry) {
                if (is_string($entry) && $this->hasValidationRuleNamed($entry, $targetRules)) {
                    return true;
                }
                if (is_array($entry) && isset($entry[0]) && is_string($entry[0])) {
                    $ruleName = strtolower(ltrim(trim($entry[0]), '+?*'));
                    if (in_array($ruleName, $targetRules, true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function buildDataInputName(string $fieldPath): string
    {
        $segments = explode('.', $fieldPath);
        $name = 'data';
        foreach ($segments as $segment) {
            $name .= '[' . $segment . ']';
        }
        return $name;
    }

    /**
     * @param array<string, true> $usedIds
     */
    private function allocateFieldId(string $formDomId, string $fieldPath, array &$usedIds): string
    {
        $base = $formDomId . '_' . $this->sanitizeIdToken(str_replace('.', '_', $fieldPath));
        $candidate = $base;
        $counter = 2;
        while (isset($usedIds[$candidate])) {
            $candidate = $base . '_' . $counter;
            ++$counter;
        }
        $usedIds[$candidate] = true;
        return $candidate;
    }

    private function sanitizeIdToken(string $raw): string
    {
        $cleaned = preg_replace('/[^a-zA-Z0-9_-]/', '_', $raw) ?? 'field';
        return $cleaned !== '' ? $cleaned : 'field';
    }

    private function sanitizeClassList(string $raw): string
    {
        $parts = preg_split('/\s+/', trim($raw)) ?: [];
        $valid = [];
        foreach ($parts as $part) {
            if ($part !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $part) === 1) {
                $valid[] = $part;
            }
        }
        return implode(' ', $valid);
    }

    private function isSafeUrl(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }
        $trimmed = trim($url);
        if ($trimmed === '' || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/\\') || str_starts_with($trimmed, '\\')) {
            return false;
        }
        if (preg_match('/^(?:javascript|data|vbscript):/i', $trimmed) === 1) {
            return false;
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
     * @param array<mixed, mixed> $options
     * @param array<mixed, mixed> $styling
     */
    private function resolveSubmitLabel(array $options, array $styling): string
    {
        if (isset($options['submitLabel']) && is_string($options['submitLabel']) && trim($options['submitLabel']) !== '') {
            return trim($options['submitLabel']);
        }
        if (isset($styling['submitLabel']) && is_string($styling['submitLabel']) && trim($styling['submitLabel']) !== '') {
            return trim($styling['submitLabel']);
        }
        return 'Submit';
    }

    /**
     * @param array<mixed, mixed> $rawI18n
     * @return array<string, string>
     */
    private function normalizeI18n(array $rawI18n): array
    {
        $result = [];
        foreach ($rawI18n as $key => $val) {
            if (is_string($key) && is_string($val)) {
                $result[$key] = $val;
            }
        }
        return $result;
    }

    /**
     * @param array<mixed, mixed> $rawErrors
     * @return array<string, list<string>>
     */
    private function normalizeErrors(array $rawErrors): array
    {
        $result = [];
        foreach ($rawErrors as $field => $messages) {
            if (!is_string($field)) {
                continue;
            }
            if (is_string($messages) && trim($messages) !== '') {
                $result[$field] = [trim($messages)];
            } elseif (is_array($messages)) {
                $list = [];
                foreach ($messages as $msg) {
                    if (is_string($msg) && trim($msg) !== '') {
                        $list[] = trim($msg);
                    }
                }
                if ($list !== []) {
                    $result[$field] = $list;
                }
            }
        }
        return $result;
    }

    /**
     * @param array<string, string> $i18n
     */
    private function msg(array $i18n, string $key, string $fallback): string
    {
        $val = $i18n[$key] ?? '';
        return $val !== '' ? $val : $fallback;
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function getSanitizer(): SchemaSanitizer
    {
        return $this->schemaSanitizer ?? new SchemaSanitizer();
    }
}
