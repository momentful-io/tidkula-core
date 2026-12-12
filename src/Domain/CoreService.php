<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain;

use Tidkula\Core\Api\Browse\BrowseApi;
use Tidkula\Core\Api\Core;
use Tidkula\Core\Api\Feed\FeedApi;
use Tidkula\Core\Api\Search\SearchApi;
use Tidkula\Core\Api\Source\SourceApi;
use Tidkula\Core\Api\System\SystemApi;

/** @internal Small aggregate; each topic is independently injectable. */
final readonly class CoreService implements Core
{
    public function __construct(
        private SourceApi $sourceApi,
        private SearchApi $searchApi,
        private FeedApi $feedApi,
        private SystemApi $systemApi,
        private BrowseApi $browseApi,
    ) {}
    public function browse(): BrowseApi
    {
        return $this->browseApi;
    }
    public function sources(): SourceApi
    {
        return $this->sourceApi;
    }
    public function search(): SearchApi
    {
        return $this->searchApi;
    }
    public function feed(): FeedApi
    {
        return $this->feedApi;
    }
    public function system(): SystemApi
    {
        return $this->systemApi;
    }
}
