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
use JWeiland\Jwtools2\Domain\Repository\SolrRepository;
use JWeiland\Jwtools2\Service\SolrService;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Class AjaxSolrController
 */
class AjaxSolrController
{
    /**
     * @throws \JsonException
     */
    public function clearIndexAction(ServerRequest $request): ResponseInterface
    {
        $response = new Response();
        $moduleData = $request->getParsedBody();
        $rootPageUid = $this->getRootPageUidFromRequest($request);
        $configurationNames = [];
        if (array_key_exists('configurationNames', $moduleData)) {
            $configurationNames = (array)$moduleData['configurationNames'];
        }

        $clear = [];
        if (array_key_exists('clear', $moduleData)) {
            $clear = (array)$moduleData['clear'];
        }

        if ($rootPageUid !== 0 && $configurationNames !== [] && $clear !== []) {
            /** @var SolrService $solrService */
            $solrService = GeneralUtility::makeInstance(SolrService::class);

            $site = $this->getSolrSiteFromRequest($request);

            if ($site instanceof Site) {
                foreach ($configurationNames as $configurationName) {
                    $solrService->clearIndexByType($site, $clear, $configurationName);
                }

                $response->getBody()->write(
                    json_encode([
                        'success' => 1,
                    ], JSON_THROW_ON_ERROR),
                );
            }
        }

        return $response;
    }

    /**
     * Create index queue entries of the requested configurations for given site.
     *
     * Expects a non-empty "configurationNames[]" list. Names which are not
     * enabled for the site are skipped. A missing or empty list is rejected
     * and never treated as "all configurations".
     */
    public function createIndexQueueAction(ServerRequest $request): ResponseInterface
    {
        $requestedConfigurationNames = $this->getConfigurationNamesFromRequest($request);
        if ($requestedConfigurationNames === []) {
            return $this->createErrorResponse('Please select at least one index queue configuration.');
        }

        $site = $this->getSolrSiteFromRequest($request);
        if (!$site instanceof Site) {
            return $this->createErrorResponse('No Solr site found for the given root page UID.');
        }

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

    private function createErrorResponse(string $message): ResponseInterface
    {
        return new JsonResponse([
            'success' => 0,
            'message' => $message,
        ]);
    }

    /**
     * @throws Exception
     * @throws \JsonException
     */
    public function getProgressAction(ServerRequest $request): ResponseInterface
    {
        $response = new Response();
        $site = $this->getSolrSiteFromRequest($request);

        if ($site instanceof Site) {
            $indexService = GeneralUtility::makeInstance(IndexService::class, $site);

            $response->getBody()->write(
                json_encode([
                    'success' => 1,
                    'progress' => $indexService->getProgress(),
                ], JSON_THROW_ON_ERROR),
            );
        } else {
            $response->getBody()->write(
                json_encode([
                    'success' => 0,
                ], JSON_THROW_ON_ERROR),
            );
        }

        return $response;
    }

    protected function getRootPageUidFromRequest(ServerRequest $request): int
    {
        $moduleData = $request->getParsedBody();
        $rootPageUid = 0;
        if (array_key_exists('rootPageUid', $moduleData)) {
            $rootPageUid = (int)$moduleData['rootPageUid'];
        }

        return $rootPageUid;
    }

    protected function getSolrSiteFromRequest(ServerRequest $request): ?Site
    {
        $rootPageUid = $this->getRootPageUidFromRequest($request);
        /** @var SolrRepository $solrRepository */
        $solrRepository = GeneralUtility::makeInstance(SolrRepository::class);

        return $solrRepository->findByRootPage($rootPageUid);
    }
}
