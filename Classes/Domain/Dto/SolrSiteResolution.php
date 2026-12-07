<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/jwtools2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Jwtools2\Domain\Dto;

use ApacheSolrForTypo3\Solr\Domain\Site\Site;

/**
 * Result of resolving a root page UID: either a usable Solr site
 * or the reason why the root page has to be skipped.
 */
final readonly class SolrSiteResolution
{
    private function __construct(
        private int $rootPageUid,
        private ?Site $site,
        private ?SolrSiteSkipReason $skipReason,
    ) {}

    public static function usable(int $rootPageUid, Site $site): self
    {
        return new self($rootPageUid, $site, null);
    }

    public static function skipped(int $rootPageUid, SolrSiteSkipReason $skipReason): self
    {
        return new self($rootPageUid, null, $skipReason);
    }

    public function getRootPageUid(): int
    {
        return $this->rootPageUid;
    }

    public function isSkipped(): bool
    {
        return $this->skipReason !== null;
    }

    public function getSkipReason(): ?SolrSiteSkipReason
    {
        return $this->skipReason;
    }

    /**
     * @throws \LogicException if the root page was skipped
     */
    public function getSite(): Site
    {
        if (!$this->site instanceof Site) {
            throw new \LogicException(
                'Root page ' . $this->rootPageUid . ' was skipped and has no usable Solr site.',
                1796650001,
            );
        }

        return $this->site;
    }
}
