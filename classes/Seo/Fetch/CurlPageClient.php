<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo\Fetch;

/**
 * PageClient over cURL: HTTPS only, pinned to the checked address, no redirect followed,
 * no proxy, no cookie, the body cut at the size limit.
 */
final class CurlPageClient implements PageClient
{
    public function get(string $url, string $ip, int $timeoutSeconds, int $maxBytes, string $userAgent): PageResponse
    {
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        $port = (int) ($parts['port'] ?? 443);
        $body = '';
        $truncated = false;
        $headers = [];

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_HTTPGET => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            // Pinned to the address checked by the caller: no second DNS answer.
            CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $host, $port, str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
            // A proxy taken from the environment would resolve the host itself, past the pin.
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => min(5, max(1, $timeoutSeconds)),
            CURLOPT_TIMEOUT => max(1, $timeoutSeconds),
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'],
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                } elseif (str_starts_with($line, 'HTTP/')) {
                    // A new response (after a 100 Continue): its own headers only.
                    $headers = [];
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$truncated, $maxBytes): int {
                $room = $maxBytes - strlen($body);
                if (strlen($chunk) > $room) {
                    $body .= substr($chunk, 0, max(0, $room));
                    $truncated = true;

                    // Fewer bytes than given: cURL stops the transfer.
                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);
        $start = microtime(true);
        $ok = curl_exec($curl);
        $timeMs = (int) round((microtime(true) - $start) * 1000);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        // curl_close() is a no-op since PHP 8.0 and deprecated in 8.5: dropping the handle frees it.
        unset($curl);

        if (false === $ok && !$truncated) {
            return new PageResponse(0, [], '', $timeMs, false, '' === $error ? 'no answer' : $error);
        }

        return new PageResponse($status, $headers, $body, $timeMs, $truncated);
    }
}
