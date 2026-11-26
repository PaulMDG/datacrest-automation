<?php

namespace Datacrest\Automation\Foundation\Ai\Http;

/** cURL transport. Transport failures (timeouts, DNS) come back as status 0 with transportError set. */
final class CurlTransport implements HttpTransport
{
    public function request(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse
    {
        $respHeaders = [];
        $ch          = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $timeoutSeconds,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                if (str_contains($line, ':')) {
                    [$k, $v]                           = explode(':', $line, 2);
                    $respHeaders[strtolower(trim($k))] = trim($v);
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw   = curl_exec($ch);
        $code  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $raw === false ? (curl_error($ch) ?: 'transport error') : null;

        return new HttpResponse($raw === false ? 0 : $code, is_string($raw) ? $raw : '', $respHeaders, $error);
    }
}
