<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api;

use Tidkula\Core\Api\Browse\BrowseApi;
use Tidkula\Core\Api\Feed\FeedApi;
use Tidkula\Core\Api\Search\SearchApi;
use Tidkula\Core\Api\Source\SourceApi;
use Tidkula\Core\Api\System\SystemApi;

/** @api Entry point; consumers may inject one topic interface directly. */
interface Core
{
    public const VOCABULARY = 'https://momentful.io/date/vocab#';
    public function browse(): BrowseApi;
    public function sources(): SourceApi;
    public function search(): SearchApi;
    public function feed(): FeedApi;
    public function system(): SystemApi;
}
