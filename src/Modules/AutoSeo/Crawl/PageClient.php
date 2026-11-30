<?php

namespace Datacrest\Automation\Modules\AutoSeo\Crawl;

/** Fetches one URL without following redirects. Real: CurlPageClient; tests: a scripted fake. */
interface PageClient
{
    public function get(string $url): PageResponse;
}
