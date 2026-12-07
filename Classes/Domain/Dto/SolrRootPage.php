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
 * Lightweight root page entry for the lists of the Solr backend module.
 * Built without TypoScript, so it scales to many root pages.
 */
final readonly class SolrRootPage
{
    public function __construct(
        public int $uid,
        public string $title,
    ) {}
}
