<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rzt\Formstudio\Controller\Frontend\SubmissionController;

final readonly class FormSubmissionMiddleware implements MiddlewareInterface
{
    private const ENDPOINT_SUBMIT = '/_formstudio/submit';
    private const ENDPOINT_SCHEMA = '/_formstudio/schema';
    private const ENDPOINT_CHALLENGE = '/_formstudio/challenge';
    private const ENDPOINT_TOKEN = '/_formstudio/token';
    private const ENDPOINT_DOWNLOAD = '/_formstudio/download';

    public function __construct(
        private SubmissionController $submissionController,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $queryParams = $request->getQueryParams();

        if (
            (str_ends_with($path, self::ENDPOINT_SUBMIT) || ($queryParams['eID'] ?? '') === 'formstudio_submit')
            && $request->getMethod() === 'POST'
        ) {
            return $this->submissionController->handleSubmission($request);
        }

        if (
            (str_ends_with($path, self::ENDPOINT_SCHEMA) || ($queryParams['eID'] ?? '') === 'formstudio_schema')
            && $request->getMethod() === 'GET'
        ) {
            return $this->submissionController->handleSchemaRequest($request);
        }

        if (
            (str_ends_with($path, self::ENDPOINT_CHALLENGE) || ($queryParams['eID'] ?? '') === 'formstudio_challenge')
            && $request->getMethod() === 'GET'
        ) {
            return $this->submissionController->handleChallengeRequest($request);
        }

        if (
            (str_ends_with($path, self::ENDPOINT_TOKEN) || ($queryParams['eID'] ?? '') === 'formstudio_token')
            && $request->getMethod() === 'GET'
        ) {
            return $this->submissionController->handleTokenRequest($request);
        }

        if (
            (str_ends_with($path, self::ENDPOINT_DOWNLOAD) || ($queryParams['eID'] ?? '') === 'formstudio_download')
            && $request->getMethod() === 'GET'
        ) {
            return $this->submissionController->handleDownloadRequest($request);
        }

        return $handler->handle($request);
    }
}
