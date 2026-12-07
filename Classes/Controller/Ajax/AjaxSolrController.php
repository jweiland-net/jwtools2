<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/jwtools2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Jwtools2\Controller\Ajax;

use ApacheSolrForTypo3\Solr\Domain\Index\IndexService;
use ApacheSolrForTypo3\Solr\Domain\Site\Site;
use ApacheSolrForTypo3\Solr\IndexQueue\Queue;
use Doctrine\DBAL\ConnectionException;
use Doctrine\DBAL\Exception;
use JWeiland\Jwtools2\Domain\Dto\SolrSiteResolution;
use JWeiland\Jwtools2\Domain\Dto\SolrSiteSkipReason;
use JWeiland\Jwtools2\Service\SolrService;
use JWeiland\Jwtools2\Service\SolrSiteResolver;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * AJAX endpoints of the Solr backend module. The JavaScript calls them
 * once per root page, one root page after another.
 *
 * Root pages which are not a usable Solr site are answered with
 * {"success": 1, "skipped": true, "reason": "...", "message": "..."},
 * so the loops continue. Real errors are answered with "success": 0.
 */
#[AsController]
class AjaxSolrController
{
    private const CLEAR_TARGETS = ['clearItem', 'clearFile', 'clearSolr'];

    /**
     * Keeps each request of getConfigurationNamesAction() well below
     * max_execution_time, even if TypoScript has to be built uncached.
     */
    private const MAX_ROOT_PAGES_PER_REQUEST = 50;

    public function __construct(
        private readonly SolrSiteResolver $solrSiteResolver,
        private readonly LanguageServiceFactory $languageServiceFactory,
    ) {}

    /**
     * Clears the selected targets for each selected configuration of one site.
     *
     * Always answers with JSON. Empty configuration names are filtered out
     * strictly, because SolrService treats an empty type as "everything".
     */
    public function clearIndexAction(ServerRequest $request): ResponseInterface
    {
        $configurationNames = $this->getConfigurationNamesFromRequest($request);
        $clearTargets = $this->getClearTargetsFromRequest($request);
        if ($configurationNames === [] || $clearTargets === []) {
            return $this->createErrorResponse(
                'Please select at least one index queue configuration and at least one entry to clear.',
            );
        }

        $resolution = $this->solrSiteResolver->resolve($this->getRootPageUidFromRequest($request), true);
        if ($resolution->isSkipped()) {
            return $this->createSkippedResponse($resolution);
        }

        try {
            $solrService = GeneralUtility::makeInstance(SolrService::class);
            foreach ($configurationNames as $configurationName) {
                $solrService->clearIndexByType($resolution->getSite(), $clearTargets, $configurationName);
            }
        } catch (\Throwable $exception) {
            return $this->createErrorResponse($exception->getMessage());
        }

        return new JsonResponse([
            'success' => 1,
            'rootPageUid' => $resolution->getRootPageUid(),
        ]);
    }

    /**
     * @return string[]
     */
    private function getClearTargetsFromRequest(ServerRequest $request): array
    {
        $parsedBody = $request->getParsedBody();
        $clearTargets = is_array($parsedBody) ? ($parsedBody['clear'] ?? []) : [];
        if (!is_array($clearTargets)) {
            return [];
        }

        return array_values(array_intersect(self::CLEAR_TARGETS, array_filter($clearTargets, 'is_string')));
    }

    /**
     * Create index queue entries of the requested configurations for given site.
     *
     * Expects a non-empty "configurationNames[]" list. Names which are not
     * enabled for the site are skipped. A missing or empty list is rejected
     * and never treated as "all configurations".
     *
     * Note: in a regular answer "skipped" is the list of requested but not
     * enabled configuration names. Only a skipped root page answers with
     * "skipped": true.
     */
    public function createIndexQueueAction(ServerRequest $request): ResponseInterface
    {
        $requestedConfigurationNames = $this->getConfigurationNamesFromRequest($request);
        if ($requestedConfigurationNames === []) {
            return $this->createErrorResponse('Please select at least one index queue configuration.');
        }

        $resolution = $this->solrSiteResolver->resolve($this->getRootPageUidFromRequest($request), true);
        if ($resolution->isSkipped()) {
            return $this->createSkippedResponse($resolution);
        }

        try {
            return $this->createIndexQueue($resolution->getSite(), $requestedConfigurationNames);
        } catch (\Throwable $exception) {
            return $this->createErrorResponse($exception->getMessage());
        }
    }

    /**
     * @param string[] $requestedConfigurationNames
     */
    private function createIndexQueue(Site $site, array $requestedConfigurationNames): ResponseInterface
    {
        $enabledConfigurationNames = $site->getSolrConfiguration()->getEnabledIndexQueueConfigurationNames();
        $configurationNames = array_values(array_intersect($requestedConfigurationNames, $enabledConfigurationNames));
        $initializationStates = $this->initializeIndexQueue($site, $configurationNames);

        return new JsonResponse([
            'success' => 1,
            'rootPageUid' => $site->getRootPageId(),
            'initialized' => array_keys(array_filter($initializationStates)),
            'failed' => array_keys(array_diff_key($initializationStates, array_filter($initializationStates))),
            'skipped' => array_values(array_diff($requestedConfigurationNames, $enabledConfigurationNames)),
        ]);
    }

    /**
     * @param string[] $configurationNames
     * @return array<string, bool> Initialization state by configuration name
     */
    private function initializeIndexQueue(Site $site, array $configurationNames): array
    {
        /** @var Queue $indexQueue */
        $indexQueue = GeneralUtility::makeInstance(Queue::class);
        $initializationStates = [];
        foreach ($configurationNames as $configurationName) {
            try {
                $states = $indexQueue->getQueueInitializationService()
                    ->initializeBySiteAndIndexConfiguration($site, $configurationName);
                $initializationStates[$configurationName] = (bool)($states[$configurationName] ?? false);
            } catch (ConnectionException|Exception) {
                $initializationStates[$configurationName] = false;
            }
        }

        return $initializationStates;
    }

    /**
     * Returns the enabled index queue configuration names of a batch of root pages.
     *
     * Building them needs TypoScript of each site, so this is requested lazily
     * and in batches ("rootPageUids[]", at most MAX_ROOT_PAGES_PER_REQUEST).
     * Each entry of "sites" is either
     * {"rootPageUid": 1, "skipped": false, "configurationNames": [...]} or
     * {"rootPageUid": 1, "skipped": true, "reason": "...", "message": "..."}.
     */
    public function getConfigurationNamesAction(ServerRequest $request): ResponseInterface
    {
        $rootPageUids = $this->getRootPageUidsFromRequest($request);
        if ($rootPageUids === [] || count($rootPageUids) > self::MAX_ROOT_PAGES_PER_REQUEST) {
            return $this->createErrorResponse(
                'Please request between 1 and ' . self::MAX_ROOT_PAGES_PER_REQUEST . ' root pages at once.',
            );
        }

        try {
            $sites = array_map($this->getConfigurationNamesOfRootPage(...), $rootPageUids);
        } catch (\Throwable $exception) {
            return $this->createErrorResponse($exception->getMessage());
        }

        return new JsonResponse([
            'success' => 1,
            'sites' => $sites,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getConfigurationNamesOfRootPage(int $rootPageUid): array
    {
        $resolution = $this->solrSiteResolver->resolve($rootPageUid, true);
        if ($resolution->isSkipped()) {
            return $this->getSkippedData($resolution);
        }

        return [
            'rootPageUid' => $rootPageUid,
            'skipped' => false,
            'configurationNames' => array_values(
                $resolution->getSite()->getSolrConfiguration()->getEnabledIndexQueueConfigurationNames(),
            ),
        ];
    }

    public function getProgressAction(ServerRequest $request): ResponseInterface
    {
        $resolution = $this->solrSiteResolver->resolve($this->getRootPageUidFromRequest($request));
        if ($resolution->isSkipped()) {
            return $this->createSkippedResponse($resolution);
        }

        try {
            $indexService = GeneralUtility::makeInstance(IndexService::class, $resolution->getSite());
            $progress = $indexService->getProgress();
        } catch (\Throwable $exception) {
            return $this->createErrorResponse($exception->getMessage());
        }

        return new JsonResponse([
            'success' => 1,
            'rootPageUid' => $resolution->getRootPageUid(),
            'progress' => $progress,
        ]);
    }

    /**
     * Returns the unique, non-empty string values of "configurationNames[]"
     *
     * @return string[]
     */
    private function getConfigurationNamesFromRequest(ServerRequest $request): array
    {
        $parsedBody = $request->getParsedBody();
        $configurationNames = is_array($parsedBody) ? ($parsedBody['configurationNames'] ?? []) : [];
        if (!is_array($configurationNames)) {
            return [];
        }

        $configurationNames = array_filter(
            $configurationNames,
            static fn(mixed $configurationName): bool => is_string($configurationName) && trim($configurationName) !== '',
        );

        return array_values(array_unique(array_map('trim', $configurationNames)));
    }

    /**
     * Returns the unique, positive integer values of "rootPageUids[]"
     *
     * @return int[]
     */
    private function getRootPageUidsFromRequest(ServerRequest $request): array
    {
        $parsedBody = $request->getParsedBody();
        $rootPageUids = is_array($parsedBody) ? ($parsedBody['rootPageUids'] ?? []) : [];
        if (!is_array($rootPageUids)) {
            return [];
        }

        $rootPageUids = array_filter(
            array_map(static fn(mixed $rootPageUid): int => is_scalar($rootPageUid) ? (int)$rootPageUid : 0, $rootPageUids),
            static fn(int $rootPageUid): bool => $rootPageUid > 0,
        );

        return array_values(array_unique($rootPageUids));
    }

    private function getRootPageUidFromRequest(ServerRequest $request): int
    {
        $parsedBody = $request->getParsedBody();
        $rootPageUid = is_array($parsedBody) ? ($parsedBody['rootPageUid'] ?? 0) : 0;

        return is_scalar($rootPageUid) ? (int)$rootPageUid : 0;
    }

    private function createErrorResponse(string $message): ResponseInterface
    {
        return new JsonResponse([
            'success' => 0,
            'message' => $message,
        ]);
    }

    /**
     * A skipped root page is no error: the loop has to continue with the next one.
     */
    private function createSkippedResponse(SolrSiteResolution $resolution): ResponseInterface
    {
        return new JsonResponse(['success' => 1] + $this->getSkippedData($resolution));
    }

    /**
     * @return array<string, mixed>
     */
    private function getSkippedData(SolrSiteResolution $resolution): array
    {
        // Only called for skipped resolutions, so the fallback is never used
        $skipReason = $resolution->getSkipReason() ?? SolrSiteSkipReason::NoSolrSite;

        return [
            'rootPageUid' => $resolution->getRootPageUid(),
            'skipped' => true,
            'reason' => $skipReason->value,
            'message' => $this->translate($skipReason->getLabelKey()),
        ];
    }

    private function translate(string $labelKey): string
    {
        return $this->languageServiceFactory
            ->createFromUserPreferences($GLOBALS['BE_USER'] ?? null)
            ->sL($labelKey);
    }
}
