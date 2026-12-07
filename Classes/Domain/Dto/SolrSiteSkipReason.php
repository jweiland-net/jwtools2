<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/jwtools2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Jwtools2\Domain\Dto;

/**
 * Reasons why a root page is not a usable Solr site.
 * The value is sent as "reason" in the AJAX responses.
 */
enum SolrSiteSkipReason: string
{
    case PageNotFound = 'pageNotFound';
    case NoSiteRoot = 'noSiteRoot';
    case NoSolrSite = 'noSolrSite';
    case SolrDisabled = 'solrDisabled';
    case NoIndexConfiguration = 'noIndexConfiguration';

    public function getLabelKey(): string
    {
        return 'LLL:EXT:jwtools2/Resources/Private/Language/locallang.xlf:mod.solr.skipReason.' . $this->value;
    }
}
