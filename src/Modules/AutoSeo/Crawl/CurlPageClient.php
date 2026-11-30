<?php

namespace Datacrest\Automation\Modules\AutoSeo\Crawl;

/**
 * GET with no redirect following, a 30 s timeout and a 3 MB body cap. Identifies itself honestly (no Googlebot
 * pretending). Transport failures come back as status 0 with the error text.
 */
final class CurlPageClient implements PageClient
{
    public const UA        = 'Mozilla/5.0 (compatible; DatacrestSEO/1.0; site owner monitor)';
    public const MAX_BYTES = 3_000_000;

    public function get(string $url): PageResponse
    {
        $headers = [];
        $body    = '';
        $ch      = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_ENCODING       => '',
            CURLOPT_HTTPHEADER     => ['User-Agent: ' . self::UA, 'Accept: text/html,application/xhtml+xml,*/*;q=0.8'],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                if (str_contains($line, ':')) {
                    [$k, $v]                       = explode(':', $line, 2);
                    $headers[strtolower(trim($k))] = trim($v);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body): int {
                if (strlen($body) >= self::MAX_BYTES) {
                    return 0; // stop reading: the page is far larger than any real page
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);
        $ok     = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ttfb   = (int) round((float) curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME) * 1000);
        $err    = $ok === false && strlen($body) < self::MAX_BYTES ? (curl_error($ch) ?: 'transport error') : null;

        return new PageResponse($err !== null ? 0 : $status, $body, $headers, $ttfb, $err);
    }
}
