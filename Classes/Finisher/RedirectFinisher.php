<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Finisher;

use Psr\Http\Message\ServerRequestInterface;
use Rzt\Formstudio\Security\SchemaSanitizer;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\SiteFinder;

final readonly class RedirectFinisher implements FinisherInterface
{
    public function __construct(
        private ?SiteFinder $siteFinder = null,
        private ?SchemaSanitizer $schemaSanitizer = null,
    ) {}

    public function supports(string $type): bool
    {
        return $type === 'redirect';
    }

    public function execute(
        array $finisherConfig,
        array $formRecord,
        array $payload,
        ServerRequestInterface $request,
    ): array {
        $target = isset($finisherConfig['target']) && is_string($finisherConfig['target'])
            ? trim($finisherConfig['target'])
            : '';

        if ($target === '') {
            return ['redirectUrl' => null];
        }

        if (str_starts_with($target, 't3://page')) {
            $query = parse_url($target, PHP_URL_QUERY);
            $fragment = parse_url($target, PHP_URL_FRAGMENT);
            $params = [];
            if (is_string($query)) {
                parse_str($query, $params);
            }

            $pageUid = isset($params['uid']) && is_scalar($params['uid']) ? (int)$params['uid'] : 0;
            unset($params['uid']);

            $routeParams = [];
            foreach ($params as $key => $val) {
                $routeParams[(string)$key] = $val;
            }

            $language = $request->getAttribute('language');
            if ($language instanceof SiteLanguage && !isset($routeParams['_language'])) {
                $routeParams['_language'] = $language;
            }

            if ($pageUid > 0) {
                $site = $this->resolveSiteForPage($pageUid, $request);
                if ($site instanceof Site) {
                    try {
                        $uri = $site->getRouter()->generateUri((string)$pageUid, $routeParams, is_string($fragment) ? $fragment : '');
                        return ['redirectUrl' => (string)$uri];
                    } catch (\Throwable) {
                        // Fall through to query fallback
                    }
                }

                $fallback = '/?id=' . $pageUid;
                if (is_string($fragment) && $fragment !== '') {
                    $fallback .= '#' . $fragment;
                }
                return ['redirectUrl' => $fallback];
            }

            return ['redirectUrl' => '/'];
        }

        $sanitizer = $this->schemaSanitizer ?? new SchemaSanitizer();
        if (!$sanitizer->isSafeRedirectUrl($target)) {
            return ['redirectUrl' => null];
        }

        return ['redirectUrl' => $target];
    }

    private function resolveSiteForPage(int $pageUid, ServerRequestInterface $request): ?Site
    {
        if ($this->siteFinder !== null) {
            try {
                return $this->siteFinder->getSiteByPageId($pageUid);
            } catch (\Throwable) {
                // Fall back to request site attribute
            }
        }

        $site = $request->getAttribute('site');
        return $site instanceof Site ? $site : null;
    }
}
