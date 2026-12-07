<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/jwtools2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Jwtools2\Domain\Repository;

use ApacheSolrForTypo3\Solr\System\Util\SiteUtility;
use JWeiland\Jwtools2\Domain\Dto\SolrRootPage;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Fast list of root pages for the Solr backend module.
 *
 * In contrast to EXT:solr SiteRepository::getAvailableSites() this does not
 * build TypoScript for each site. It only reads the site configuration and
 * one pages query, so it scales to many root pages. Root pages which turn out
 * to be unusable later on are skipped by the loops (see SolrSiteResolver).
 */
readonly class SolrRootPageRepository
{
    public function __construct(
        private SiteFinder $siteFinder,
        private ConnectionPool $connectionPool,
    ) {}

    /**
     * @return SolrRootPage[] Sorted by root page UID
     */
    public function findAll(): array
    {
        $rootPageUids = $this->getRootPageUidsOfSolrEnabledSites();
        if ($rootPageUids === []) {
            return [];
        }

        return array_map(
            static fn(array $pageRecord): SolrRootPage => new SolrRootPage(
                (int)$pageRecord['uid'],
                (string)$pageRecord['title'],
            ),
            $this->fetchRootPageRecords($rootPageUids),
        );
    }

    /**
     * Same criterion as EXT:solr Site::isEnabled(): at least one language of
     * the site configuration has an enabled Solr connection with read and
     * write core. This reads the site configuration only, no TypoScript.
     *
     * @return int[]
     */
    private function getRootPageUidsOfSolrEnabledSites(): array
    {
        $rootPageUids = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            if (SiteUtility::getAllSolrConnectionConfigurations($site) !== []) {
                $rootPageUids[] = $site->getRootPageId();
            }
        }

        return array_values(array_unique($rootPageUids));
    }

    /**
     * @param int[] $rootPageUids
     * @return array<int, array<string, mixed>>
     */
    private function fetchRootPageRecords(array $rootPageUids): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()->removeAll()->add(new DeletedRestriction());

        return $queryBuilder
            ->select('uid', 'title')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->in(
                    'uid',
                    $queryBuilder->createNamedParameter($rootPageUids, Connection::PARAM_INT_ARRAY),
                ),
                $queryBuilder->expr()->eq('is_siteroot', $queryBuilder->createNamedParameter(1, Connection::PARAM_INT)),
            )
            ->orderBy('uid')
            ->executeQuery()
            ->fetchAllAssociative();
    }
}
