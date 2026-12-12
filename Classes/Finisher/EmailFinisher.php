<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Finisher;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Validation\ValidationTranslator;
use Symfony\Component\Mime\Address;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Mail\FluidEmail;
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Fluid\View\TemplatePaths;

final readonly class EmailFinisher implements FinisherInterface
{
    public function __construct(
        private MailerInterface $mailer,
        private ?LogManager $logManager = null,
        private ?ValidationTranslator $validationTranslator = null,
        private ?FormstudioSettingsService $settingsService = null,
        private ?LoggerInterface $logger = null,
    ) {}

    public function supports(string $type): bool
    {
        return $type === 'email';
    }

    public function execute(
        array $finisherConfig,
        array $formRecord,
        array $payload,
        ServerRequestInterface $request,
    ): array {
        $formTitle = (string)($formRecord['title'] ?? 'FormKit');
        $pageTitle = isset($formRecord['_submissionPageTitle']) && is_string($formRecord['_submissionPageTitle'])
            ? $formRecord['_submissionPageTitle']
            : '';

        $rawRecipientTemplate = isset($finisherConfig['recipientAddress']) && is_string($finisherConfig['recipientAddress'])
            ? $finisherConfig['recipientAddress']
            : '';
        $rawRecipient = $rawRecipientTemplate !== ''
            ? trim($this->resolvePlaceholders($rawRecipientTemplate, $payload, $formTitle, $pageTitle))
            : '';

        if ($rawRecipient === '' || filter_var($rawRecipient, FILTER_VALIDATE_EMAIL) === false) {
            $this->getLogger()?->warning('Email finisher skipped: invalid or missing recipientAddress', [
                'formUid' => $formRecord['uid'] ?? 0,
            ]);
            return ['sent' => false, 'reason' => 'Invalid or missing recipientAddress'];
        }

        $mailConfig = is_array($GLOBALS['TYPO3_CONF_VARS']['MAIL'] ?? null)
            ? $GLOBALS['TYPO3_CONF_VARS']['MAIL']
            : [];
        $defaultFromAddress = isset($mailConfig['defaultMailFromAddress']) && is_string($mailConfig['defaultMailFromAddress'])
            ? trim($mailConfig['defaultMailFromAddress'])
            : '';
        $fallbackSender = ($defaultFromAddress !== '' && filter_var($defaultFromAddress, FILTER_VALIDATE_EMAIL) !== false)
            ? $defaultFromAddress
            : 'noreply@example.org';

        $rawSender = isset($finisherConfig['senderAddress']) && is_string($finisherConfig['senderAddress'])
            ? trim($this->resolvePlaceholders($finisherConfig['senderAddress'], $payload, $formTitle, $pageTitle))
            : '';
        $sender = ($rawSender !== '' && filter_var($rawSender, FILTER_VALIDATE_EMAIL) !== false)
            ? $rawSender
            : $fallbackSender;

        $senderName = isset($finisherConfig['senderName']) && is_string($finisherConfig['senderName'])
            ? trim($this->resolvePlaceholders($finisherConfig['senderName'], $payload, $formTitle, $pageTitle))
            : '';
        if ($senderName === '') {
            $defaultFromName = isset($mailConfig['defaultMailFromName']) && is_string($mailConfig['defaultMailFromName'])
                ? trim($mailConfig['defaultMailFromName'])
                : '';
            $senderName = $this->sanitizeHeaderValue($defaultFromName);
        }

        $siteLanguage = $request->getAttribute('language');
        $localeTarget = $siteLanguage instanceof SiteLanguage
            ? $siteLanguage
            : (isset($formRecord['_locale']) && is_string($formRecord['_locale']) && trim($formRecord['_locale']) !== ''
                ? trim($formRecord['_locale'])
                : 'en');
        $translator = $this->validationTranslator ?? new ValidationTranslator();

        $rawSubject = isset($finisherConfig['subject']) && is_string($finisherConfig['subject']) && trim($finisherConfig['subject']) !== ''
            ? trim($this->resolvePlaceholders($finisherConfig['subject'], $payload, $formTitle, $pageTitle))
            : $translator->resolve('email.default_subject', [$formTitle], $localeTarget);

        if (isset($formRecord['_translatedSchema']) && is_array($formRecord['_translatedSchema'])) {
            $schemaNodes = $formRecord['_translatedSchema'];
        } else {
            $schemaRaw = isset($formRecord['schema_json']) && is_string($formRecord['schema_json'])
                ? json_decode($formRecord['schema_json'], true)
                : ($formRecord['schema_json'] ?? []);
            $schemaNodes = is_array($schemaRaw) ? $schemaRaw : [];
        }

        $labelMap = [];
        $optionMap = [];
        $this->extractSchemaMetadata($schemaNodes, '', '', $labelMap, $optionMap);

        $yesLabel = $translator->resolve('email.value.yes', [], $localeTarget);
        $noLabel = $translator->resolve('email.value.no', [], $localeTarget);

        $fields = [];
        $this->buildSubmittedFields($payload, '', $labelMap, $optionMap, $fields, $yesLabel, $noLabel);

        $contentLines = [];
        foreach ($fields as $field) {
            $contentLines[] = sprintf('%s: %s', $field['label'], $field['value']);
        }
        $contentText = implode("\n", $contentLines);
        $introduction = $translator->resolve('email.introduction', [$formTitle], $localeTarget);

        $email = $this->createFluidEmail($request);
        $email
            ->to(new Address($rawRecipient))
            ->from($senderName !== '' ? new Address($sender, $senderName) : new Address($sender))
            ->subject($rawSubject)
            ->format(FluidEmail::FORMAT_BOTH)
            ->setTemplate('FormSubmission')
            ->setRequest($request)
            ->assignMultiple([
                'headline' => $rawSubject,
                'introduction' => $introduction,
                'content' => $contentText,
                'formTitle' => $formTitle,
                'pageTitle' => $pageTitle,
                'fieldColumnLabel' => $translator->resolve('email.column.field', [], $localeTarget),
                'valueColumnLabel' => $translator->resolve('email.column.value', [], $localeTarget),
                'fields' => $fields,
                'payload' => $payload,
            ]);

        // Optional Reply-To (supports {field_name} placeholders like {email_address})
        $replyTo = isset($finisherConfig['replyToAddress']) && is_string($finisherConfig['replyToAddress'])
            ? trim($this->resolvePlaceholders($finisherConfig['replyToAddress'], $payload, $formTitle, $pageTitle))
            : '';
        if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL) !== false) {
            $email->replyTo(new Address($replyTo));
        }

        // Optional CC & BCC (comma-separated, supports {field_name} placeholders)
        foreach ($this->parseEmailAddressList($finisherConfig['ccAddress'] ?? '', $payload, $formTitle, $pageTitle) as $ccAddr) {
            $email->addCc($ccAddr);
        }
        foreach ($this->parseEmailAddressList($finisherConfig['bccAddress'] ?? '', $payload, $formTitle, $pageTitle) as $bccAddr) {
            $email->addBcc($bccAddr);
        }

        $attachUploads = isset($finisherConfig['attachUploads'])
            ? (bool)$finisherConfig['attachUploads']
            : !str_contains($rawRecipientTemplate, '{');
        $attachedCount = 0;
        if ($attachUploads && isset($formRecord['_uploadedFiles']) && is_array($formRecord['_uploadedFiles'])) {
            foreach ($formRecord['_uploadedFiles'] as $uploadedFile) {
                if (!is_array($uploadedFile)) {
                    continue;
                }
                $localPath = isset($uploadedFile['localPath']) && is_string($uploadedFile['localPath'])
                    ? $uploadedFile['localPath']
                    : '';
                $fileName = isset($uploadedFile['name']) && is_string($uploadedFile['name']) && $uploadedFile['name'] !== ''
                    ? $uploadedFile['name']
                    : basename($localPath);
                $mimeType = isset($uploadedFile['mime']) && is_string($uploadedFile['mime']) && $uploadedFile['mime'] !== ''
                    ? $uploadedFile['mime']
                    : null;

                if ($localPath !== '' && is_file($localPath) && is_readable($localPath)) {
                    $email->attachFromPath($localPath, $fileName, $mimeType);
                    $attachedCount++;
                }
            }
        }

        try {
            $this->mailer->send($email);
        } catch (\Throwable $e) {
            $this->getLogger()?->error('Email delivery failed', [
                'recipient' => $rawRecipient,
                'exception' => $e,
            ]);
            return ['sent' => false, 'reason' => 'Email delivery failed'];
        }

        return [
            'sent' => true,
            'recipient' => $rawRecipient,
            'subject' => $rawSubject,
            'replyTo' => $replyTo !== '' ? $replyTo : null,
            'fieldsCount' => count($fields),
            'attachmentsCount' => $attachedCount,
        ];
    }

    /**
     * Resolves {field_name}, {group.field}, {form_title}, and {page_title} placeholders safely (stripping CR/LF).
     *
     * @param array<string, mixed> $payload
     */
    public function resolvePlaceholders(
        string $template,
        array $payload,
        string $formTitle = '',
        string $pageTitle = '',
        bool $stripAddressDelimiters = false,
    ): string {
        $resolved = preg_replace_callback(
            '/\{([a-zA-Z0-9_.-]+)\}/',
            function (array $matches) use ($payload, $formTitle, $pageTitle, $stripAddressDelimiters): string {
                $key = $matches[1];
                $rawValue = match ($key) {
                    'form_title' => $formTitle,
                    'page_title' => $pageTitle,
                    default => $this->resolveNestedValue($payload, $key),
                };
                if (!is_scalar($rawValue)) {
                    return '';
                }
                $sanitized = $this->sanitizeHeaderValue((string)$rawValue);
                if ($stripAddressDelimiters) {
                    $sanitized = str_replace([',', ';'], ' ', $sanitized);
                }
                return $sanitized;
            },
            $template
        );

        return $this->sanitizeHeaderValue(is_string($resolved) ? $resolved : $template);
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<Address>
     */
    private function parseEmailAddressList(
        mixed $rawList,
        array $payload,
        string $formTitle,
        string $pageTitle = '',
    ): array {
        if (!is_string($rawList) || trim($rawList) === '') {
            return [];
        }

        $addresses = [];
        foreach (explode(',', $rawList) as $partTemplate) {
            $trimmed = trim($this->resolvePlaceholders($partTemplate, $payload, $formTitle, $pageTitle, true));
            if ($trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false) {
                $addresses[] = new Address($trimmed);
            }
        }
        return $addresses;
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

    private function sanitizeHeaderValue(string $value): string
    {
        return trim(str_replace(["\r", "\n"], ' ', $value));
    }

    private function createFluidEmail(ServerRequestInterface $request): FluidEmail
    {
        $overrideTemplatePaths = [20 => 'EXT:formstudio/Resources/Private/Templates/Email/'];
        $overrideLayoutPaths = [];
        $overridePartialPaths = [];

        if ($this->settingsService !== null) {
            $customTemplatePath = trim($this->settingsService->getString('templates.emailTemplateRootPath', '', $request));
            if ($customTemplatePath !== '') {
                $overrideTemplatePaths[100] = $customTemplatePath;
            }
            $customLayoutPath = trim($this->settingsService->getString('templates.emailLayoutRootPath', '', $request));
            if ($customLayoutPath !== '') {
                $overrideLayoutPaths[100] = $customLayoutPath;
            }
            $customPartialPath = trim($this->settingsService->getString('templates.emailPartialRootPath', '', $request));
            if ($customPartialPath !== '') {
                $overridePartialPaths[100] = $customPartialPath;
            }
        }

        if (class_exists(\TYPO3\CMS\Core\Mail\TemplatedEmailFactory::class)) {
            try {
                return GeneralUtility::makeInstance(\TYPO3\CMS\Core\Mail\TemplatedEmailFactory::class)
                    ->createWithOverrides($overrideTemplatePaths, $overrideLayoutPaths, $overridePartialPaths, $request);
            } catch (\Throwable) {
                // Fall back to FluidEmail when site/container context is minimal
            }
        }

        return new FluidEmail($this->createMailTemplatePaths($request));
    }

    private function createMailTemplatePaths(?ServerRequestInterface $request = null): TemplatePaths
    {
        $mailConfig = is_array($GLOBALS['TYPO3_CONF_VARS']['MAIL'] ?? null)
            ? $GLOBALS['TYPO3_CONF_VARS']['MAIL']
            : [];

        $templateRootPaths = is_array($mailConfig['templateRootPaths'] ?? null)
            ? $mailConfig['templateRootPaths']
            : [
                0 => 'EXT:core/Resources/Private/Templates/Email/',
                10 => 'EXT:backend/Resources/Private/Templates/Email/',
            ];
        $templateRootPaths[20] = 'EXT:formstudio/Resources/Private/Templates/Email/';

        $layoutRootPaths = is_array($mailConfig['layoutRootPaths'] ?? null)
            ? $mailConfig['layoutRootPaths']
            : [
                0 => 'EXT:core/Resources/Private/Layouts/',
                10 => 'EXT:backend/Resources/Private/Layouts/',
            ];

        $partialRootPaths = is_array($mailConfig['partialRootPaths'] ?? null)
            ? $mailConfig['partialRootPaths']
            : [
                0 => 'EXT:core/Resources/Private/Partials/',
                10 => 'EXT:backend/Resources/Private/Partials/',
            ];

        if ($this->settingsService !== null) {
            $customTemplatePath = trim($this->settingsService->getString('templates.emailTemplateRootPath', '', $request));
            if ($customTemplatePath !== '') {
                $templateRootPaths[100] = $customTemplatePath;
            }
            $customLayoutPath = trim($this->settingsService->getString('templates.emailLayoutRootPath', '', $request));
            if ($customLayoutPath !== '') {
                $layoutRootPaths[100] = $customLayoutPath;
            }
            $customPartialPath = trim($this->settingsService->getString('templates.emailPartialRootPath', '', $request));
            if ($customPartialPath !== '') {
                $partialRootPaths[100] = $customPartialPath;
            }
        }

        $templatePaths = new TemplatePaths();
        $templatePaths->setTemplateRootPaths($templateRootPaths);
        $templatePaths->setLayoutRootPaths($layoutRootPaths);
        $templatePaths->setPartialRootPaths($partialRootPaths);

        return $templatePaths;
    }

    private function getLogger(): ?LoggerInterface
    {
        return $this->logger ?? $this->logManager?->getLogger(__CLASS__);
    }

    /**
     * @param array<int, mixed> $nodes
     * @param array<string, string> $labelMap
     * @param array<string, array<string, string>> $optionMap
     */
    private function extractSchemaMetadata(
        array $nodes,
        string $pathPrefix,
        string $labelPrefix,
        array &$labelMap,
        array &$optionMap,
    ): void {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            $name = isset($node['name']) && is_string($node['name']) ? trim($node['name']) : '';
            $label = isset($node['label']) && is_string($node['label']) && trim($node['label']) !== ''
                ? trim($node['label'])
                : $name;
            $type = isset($node['$formkit']) && is_string($node['$formkit']) ? $node['$formkit'] : '';

            $currentPath = $name !== ''
                ? ($pathPrefix !== '' ? $pathPrefix . '.' . $name : $name)
                : $pathPrefix;

            $currentLabel = $label !== ''
                ? ($labelPrefix !== '' ? $labelPrefix . ' / ' . $label : $label)
                : $labelPrefix;

            if ($currentPath !== '' && $currentLabel !== '') {
                $labelMap[$currentPath] = $currentLabel;
            }

            if ($currentPath !== '' && isset($node['options']) && is_array($node['options'])) {
                $optionsForField = [];
                foreach ($node['options'] as $opt) {
                    if (is_array($opt) && isset($opt['value'], $opt['label'])) {
                        $optionsForField[(string)$opt['value']] = (string)$opt['label'];
                    } elseif (is_string($opt)) {
                        $optionsForField[$opt] = $opt;
                    }
                }
                if ($optionsForField !== []) {
                    $optionMap[$currentPath] = $optionsForField;
                }
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $nextPathPrefix = in_array($type, ['group', 'repeater', 'multi-step', 'step'], true) ? $currentPath : $pathPrefix;
                $nextLabelPrefix = in_array($type, ['group', 'repeater', 'multi-step', 'step'], true) ? $currentLabel : $labelPrefix;
                $this->extractSchemaMetadata($node['children'], $nextPathPrefix, $nextLabelPrefix, $labelMap, $optionMap);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $labelMap
     * @param array<string, array<string, string>> $optionMap
     * @param list<array{name: string, label: string, value: string}> $fields
     */
    private function buildSubmittedFields(
        array $payload,
        string $pathPrefix,
        array $labelMap,
        array $optionMap,
        array &$fields,
        string $yesLabel = 'Yes',
        string $noLabel = 'No',
    ): void {
        foreach ($payload as $key => $value) {
            $keyStr = (string)$key;
            if (str_starts_with($keyStr, '_')) {
                continue;
            }

            $fieldPath = $pathPrefix !== '' ? $pathPrefix . '.' . $keyStr : $keyStr;

            if (is_array($value) && !array_is_list($value)) {
                /** @var array<string, mixed> $value */
                $this->buildSubmittedFields($value, $fieldPath, $labelMap, $optionMap, $fields, $yesLabel, $noLabel);
                continue;
            }

            $label = $labelMap[$fieldPath] ?? $this->humanizeFieldName($fieldPath);
            $formattedValue = $this->formatFieldValue($value, $optionMap[$fieldPath] ?? [], $yesLabel, $noLabel);

            $fields[] = [
                'name' => $fieldPath,
                'label' => $label,
                'value' => $formattedValue,
            ];
        }
    }

    /**
     * @param array<string, string> $optionsForField
     */
    private function formatFieldValue(
        mixed $value,
        array $optionsForField,
        string $yesLabel = 'Yes',
        string $noLabel = 'No',
    ): string {
        if (is_bool($value)) {
            return $value ? $yesLabel : $noLabel;
        }
        if ($value === null || $value === '') {
            return '-';
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $itemStr = (string)$item;
                    $parts[] = isset($optionsForField[$itemStr]) && $optionsForField[$itemStr] !== $itemStr
                        ? sprintf('%s (%s)', $optionsForField[$itemStr], $itemStr)
                        : $itemStr;
                } elseif (is_array($item)) {
                    if (isset($item['name']) && is_string($item['name']) && isset($item['mime']) && is_string($item['mime'])) {
                        $sizeBytes = isset($item['size']) && is_numeric($item['size']) ? (int)$item['size'] : 0;
                        $sizeLabel = $sizeBytes >= 1048576
                            ? sprintf('%.1f MB', $sizeBytes / 1048576)
                            : ($sizeBytes >= 1024 ? sprintf('%.1f KB', $sizeBytes / 1024) : $sizeBytes . ' B');
                        $parts[] = sprintf('%s (%s, %s)', $item['name'], $item['mime'], $sizeLabel);
                    } else {
                        $parts[] = (string)json_encode($item);
                    }
                }
            }
            return implode(', ', $parts);
        }
        if (is_scalar($value)) {
            $valStr = (string)$value;
            if (isset($optionsForField[$valStr]) && $optionsForField[$valStr] !== $valStr) {
                return sprintf('%s (%s)', $optionsForField[$valStr], $valStr);
            }
            return $valStr;
        }
        return '';
    }

    private function humanizeFieldName(string $fieldPath): string
    {
        $segments = explode('.', $fieldPath);
        $humanized = array_map(
            static fn(string $seg): string => ucwords(str_replace(['_', '-'], ' ', $seg)),
            $segments
        );
        return implode(' / ', $humanized);
    }
}
