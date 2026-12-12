<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional\Finisher;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\AbstractLogger;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Controller\Frontend\SubmissionController;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Finisher\FinisherInterface;
use Rzt\Formstudio\Finisher\FinisherRunner;
use Rzt\Formstudio\Security\AltchaService;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Security\SignedDownloadService;
use Rzt\Formstudio\Security\SubmissionTokenService;
use Rzt\Formstudio\Service\FileUploadService;
use Rzt\Formstudio\Service\SchemaTranslationService;
use Rzt\Formstudio\Validation\SchemaValidator;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Routing\RouterInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Shared helpers for the per-finisher functional tests: a deterministic encryption key,
 * a captured PSR-3 logger, a stubbed Site with router/settings and an end-to-end
 * submission helper that drives the real SubmissionController with a chosen finisher set.
 */
abstract class AbstractFinisherTestCase extends FunctionalTestCase
{
    protected const ENCRYPTION_KEY = 'finisher-functional-test-encryption-key-0123456789abcdef';

    protected array $testExtensionsToLoad = [
        'formstudio',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = self::ENCRYPTION_KEY;
    }

    protected function createLogger(): object
    {
        return new class extends AbstractLogger {
            /** @var list<array{level: string, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => (string)$level, 'message' => (string)$message, 'context' => $context];
            }

            public function has(string $level, string $needle): bool
            {
                foreach ($this->records as $record) {
                    if ($record['level'] === $level && str_contains($record['message'], $needle)) {
                        return true;
                    }
                }
                return false;
            }
        };
    }

    /**
     * @param array<string, mixed> $settingsTree Site settings (e.g. ['formstudio' => ['security' => [...]]])
     * @param array<string, string> $routes page uid => path, used by the stubbed router
     */
    protected function createSite(array $settingsTree = [], array $routes = []): Site
    {
        $router = self::createStub(RouterInterface::class);
        $router->method('generateUri')->willReturnCallback(
            static function (string $route, array $parameters, string $fragment) use ($routes): UriInterface {
                $langPrefix = isset($parameters['_language']) && $parameters['_language'] instanceof SiteLanguage
                    ? rtrim($parameters['_language']->getBase()->getPath(), '/')
                    : '';
                $path = $routes[$route] ?? '/page-' . $route;
                return new Uri($langPrefix . $path . ($fragment !== '' ? '#' . $fragment : ''));
            }
        );

        $site = self::createStub(Site::class);
        $site->method('getRouter')->willReturn($router);
        $site->method('getSettings')->willReturn(SiteSettings::createFromSettingsTree($settingsTree));

        return $site;
    }

    protected function createSettingsService(): FormstudioSettingsService
    {
        return $this->get(FormstudioSettingsService::class);
    }

    /**
     * @param list<FinisherInterface> $finishers
     */
    protected function createRunner(array $finishers): FinisherRunner
    {
        return new FinisherRunner(
            $finishers,
            $this->get(EventDispatcherInterface::class),
            $this->get(SchemaValidator::class),
            null,
            $this->createLogger()
        );
    }

    protected function createController(FinisherRunner $runner, ?ResourceFactory $resourceFactory = null): SubmissionController
    {
        return new SubmissionController(
            $this->get(FormRepository::class),
            $this->get(SchemaValidator::class),
            $runner,
            $this->get(SubmissionTokenService::class),
            $this->get(AltchaService::class),
            $this->get(FileUploadService::class),
            $this->get(SchemaSanitizer::class),
            $this->get(EventDispatcherInterface::class),
            null,
            null,
            $this->get(ValidationTranslator::class),
            $this->get(SchemaTranslationService::class),
            $this->get(FormstudioSettingsService::class),
            $this->get(SignedDownloadService::class),
            $resourceFactory,
        );
    }

    /**
     * @param list<array<string, mixed>> $schema
     * @param list<array<string, mixed>> $finishers
     */
    protected function createForm(array $schema, array $finishers, string $title = 'Contact', string $identifier = ''): int
    {
        return $this->get(FormRepository::class)->save([
            'pid' => 1,
            'title' => $title,
            'identifier' => $identifier !== '' ? $identifier : 'form-' . bin2hex(random_bytes(4)),
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode($finishers, JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * Submits through the real SubmissionController (CSRF token, validation, finisher runner).
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $bodyExtra additional top-level request body keys (e.g. pageUid)
     * @return array{status: int, body: array<string, mixed>}
     */
    protected function submit(
        SubmissionController $controller,
        int $formUid,
        array $data,
        ?ServerRequestInterface $baseRequest = null,
        array $bodyExtra = [],
    ): array {
        $token = $this->get(SubmissionTokenService::class)->generateToken($formUid);
        $request = ($baseRequest ?? new ServerRequest('https://example.org/_formstudio/submit', 'POST', 'php://input', [], ['REMOTE_ADDR' => '198.51.100.42']))
            ->withBody((new StreamFactory())->createStream(json_encode([
                'formUid' => $formUid,
                '_csrfToken' => $token,
                'data' => $data,
            ] + $bodyExtra, JSON_THROW_ON_ERROR)));

        $response = $controller->handleSubmission($request);
        $decoded = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
