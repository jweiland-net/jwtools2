<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/jwtools2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Jwtools2\Service;

use ApacheSolrForTypo3\Solr\Domain\Site\Site;
use JWeiland\Jwtools2\Domain\Dto\SolrSiteResolution;
use JWeiland\Jwtools2\Domain\Dto\SolrSiteSkipReason;
use JWeiland\Jwtools2\Domain\Repository\SolrRepository;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;

/**
 * Single place to decide whether a root page is a usable Solr site.
 *
 * All loops of the Solr backend module process root pages one after another.
 * Root pages which are not usable must be skipped instead of aborting the loop.
 */
readonly class SolrSiteResolver
{
    public function __construct(
        private SolrRepository $solrRepository,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param bool $requireIndexConfiguration Skip sites without any enabled index queue configuration
     */
    public function resolve(int $rootPageUid, bool $requireIndexConfiguration = false): SolrSiteResolution
    {
        $skipReason = $this->getRootPageSkipReason($rootPageUid);
        if ($skipReason !== null) {
            return SolrSiteResolution::skipped($rootPageUid, $skipReason);
        }

        $site = $this->findSite($rootPageUid);
        if (!$site instanceof Site) {
            return SolrSiteResolution::skipped($rootPageUid, SolrSiteSkipReason::NoSolrSite);
        }

        $skipReason = $this->getSiteSkipReason($site, $requireIndexConfiguration);

        return $skipReason === null
            ? SolrSiteResolution::usable($rootPageUid, $site)
            : SolrSiteResolution::skipped($rootPageUid, $skipReason);
    }

    private function getRootPageSkipReason(int $rootPageUid): ?SolrSiteSkipReason
    {
        $pageRecord = $rootPageUid > 0 ? BackendUtility::getRecord('pages', $rootPageUid, 'uid,is_siteroot') : null;
        if (!is_array($pageRecord)) {
            return SolrSiteSkipReason::PageNotFound;
        }

        return (int)($pageRecord['is_siteroot'] ?? 0) === 1 ? null : SolrSiteSkipReason::NoSiteRoot;
    }

    /**
     * EXT:solr builds a Site object even for root pages without Solr
     * connection configuration. Only Site::isEnabled() tells them apart.
     */
    private function getSiteSkipReason(Site $site, bool $requireIndexConfiguration): ?SolrSiteSkipReason
    {
        if (!$site->isEnabled()) {
            return SolrSiteSkipReason::SolrDisabled;
        }

        if ($requireIndexConfiguration
            && $site->getSolrConfiguration()->getEnabledIndexQueueConfigurationNames() === []
        ) {
            return SolrSiteSkipReason::NoIndexConfiguration;
        }

        return null;
    }

    private function findSite(int $rootPageUid): ?Site
    {
        try {
            return $this->solrRepository->findByRootPage($rootPageUid);
        } catch (\Throwable $exception) {
            $this->logger->warning('Solr site of root page {rootPageUid} could not be built: {message}', [
                'rootPageUid' => $rootPageUid,
                'message' => $exception->getMessage(),
            ]);
            return null;
        }
    }
}
