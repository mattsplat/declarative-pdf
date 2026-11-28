<?php

declare(strict_types=1);

namespace Pdf\Support;

use Pdf\Exception\PdfException;

/**
 * Fetches the bytes behind an `http(s)://` URL, using the streams layer and
 * falling back to `ext-curl` when `allow_url_fopen` is off — no Composer
 * dependency either way.
 *
 * Shared by the image and SVG loaders, which each wrap a failure in their own
 * exception type. A fetch runs during layout: pass a URL only when you trust
 * it, and accept that output stops being byte-deterministic if the resource
 * changes.
 *
 * With `$publicOnly` the host of the URL, and of every redirect it leads to,
 * must resolve to public addresses only — loopback, private, link-local
 * (cloud metadata) and other reserved ranges are refused. The check is made
 * when the name is resolved; it does not defend against a DNS server that
 * answers differently on the transport's own lookup (rebinding).
 */
final class RemoteBytes
{
    private const FETCH_TIMEOUT_SECONDS = 10;
    private const MAX_REDIRECTS = 5;

    /** Larger than any image worth placing; stops an endless or huge response. */
    private const MAX_BYTES = 64 * 1024 * 1024;

    /** @param string $accept the Accept header to send, e.g. `image/*` */
    public static function fetch(string $url, string $accept, bool $publicOnly = false): string
    {
        // Unguarded, the transport follows redirects itself and this runs once.
        // Guarded, each hop comes back here so its host can be checked first.
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                throw new PdfException('Not a valid URL: ' . $url);
            }
            if ($publicOnly) {
                self::assertPublicHost($url);
            }

            $redirect = null;

            // curl stands in for a streams layer that cannot make the request; it
            // is not a second attempt at a fetch that streams already failed.
            $bytes = match (true) {
                self::streamsCanFetch($url) => self::viaStreams($url, $accept, !$publicOnly, $redirect),
                function_exists('curl_exec') => self::viaCurl($url, !$publicOnly, $redirect),
                default => null,
            };

            if ($redirect !== null) {
                $url = $redirect;

                continue;
            }

            if ($bytes === null || $bytes === '') {
                throw new PdfException(sprintf(
                    'Could not fetch %s. If allow_url_fopen is off and ext-curl is unavailable, '
                    . 'fetch the bytes yourself and pass a data: URI instead.',
                    $url,
                ));
            }

            return $bytes;
        }

        throw new PdfException('Too many redirects fetching ' . $url);
    }

    private static function assertPublicHost(string $url): void
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$host];
        } else {
            $addresses = gethostbynamel($host) ?: [];
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
                $addresses[] = $record['ipv6'];
            }
        }

        if ($addresses === []) {
            throw new PdfException('Could not resolve the host of ' . $url);
        }

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
                throw new PdfException(sprintf(
                    'Refusing to fetch %s: it resolves to %s, which is not a public address.',
                    $url,
                    $address,
                ));
            }
        }
    }

    /** A `Location` header made absolute against the URL that sent it; http(s) only. */
    private static function resolveRedirect(string $base, string $location): string
    {
        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '');

        $target = match (true) {
            preg_match('#^[a-z][a-z0-9+.\-]*:#i', $location) === 1 => $location,
            str_starts_with($location, '//') => ($parts['scheme'] ?? 'http') . ':' . $location,
            str_starts_with($location, '/') => $origin . $location,
            default => $origin . rtrim(dirname(($parts['path'] ?? '/') . 'x'), '/') . '/' . $location,
        };

        if (preg_match('#^https?://#i', $target) !== 1) {
            throw new PdfException('Refusing to follow a redirect to ' . $target);
        }

        return $target;
    }

    private static function streamsCanFetch(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        // The https wrapper only exists when ext-openssl is loaded.
        return filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)
            && in_array($scheme, stream_get_wrappers(), true);
    }

    /** @param-out ?string $redirect where a redirect points, when `$follow` is off */
    private static function viaStreams(string $url, string $accept, bool $follow, ?string &$redirect): ?string
    {
        $options = [
            'method' => 'GET',
            'timeout' => self::FETCH_TIMEOUT_SECONDS,
            'follow_location' => $follow ? 1 : 0,
            'max_redirects' => self::MAX_REDIRECTS,
            'header' => 'Accept: ' . $accept . "\r\nUser-Agent: declarative-pdf\r\n",
            'ignore_errors' => true,
        ];

        $context = stream_context_create([
            'http' => $options,
            'https' => $options,
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);

        $bytes = @file_get_contents($url, false, $context, 0, self::MAX_BYTES + 1);
        if ($bytes === false) {
            return null;
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw self::tooLarge($url);
        }

        // $http_response_header is populated by the HTTP(S) stream wrapper.
        $status = self::lastStatus($http_response_header);
        if ($status >= 400) {
            throw new PdfException('URL returned an HTTP error: ' . $url);
        }
        if (!$follow && $status >= 300) {
            $location = self::header($http_response_header, 'Location');
            if ($location === null) {
                throw new PdfException('URL redirected without a Location: ' . $url);
            }
            $redirect = self::resolveRedirect($url, $location);

            return null;
        }

        return $bytes;
    }

    /** @param-out ?string $redirect where a redirect points, when `$follow` is off */
    private static function viaCurl(string $url, bool $follow, ?string &$redirect): ?string
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return null;
        }

        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_MAXREDIRS => self::MAX_REDIRECTS,
            CURLOPT_TIMEOUT => self::FETCH_TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'declarative-pdf',
            // A redirect must not be able to switch to file://, gopher:// &c.
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);

        // Returning a short count from the write callback aborts the transfer.
        $body = '';
        curl_setopt($handle, CURLOPT_WRITEFUNCTION, static function ($handle, string $chunk) use (&$body): int {
            $body .= $chunk;

            return strlen($body) > self::MAX_BYTES ? 0 : strlen($chunk);
        });

        $ok = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $location = (string) curl_getinfo($handle, CURLINFO_REDIRECT_URL);
        curl_close($handle);

        if (!$follow && $ok !== false && $status >= 300 && $status < 400 && $location !== '') {
            $redirect = self::resolveRedirect($url, $location);

            return null;
        }

        if (strlen($body) > self::MAX_BYTES) {
            throw self::tooLarge($url);
        }
        if ($ok === false || $status >= 400) {
            return null;
        }

        return $body;
    }

    private static function tooLarge(string $url): PdfException
    {
        return new PdfException(sprintf('%s is larger than the %d MB fetch limit.', $url, self::MAX_BYTES >> 20));
    }

    /** @param list<string> $headers */
    private static function lastStatus(array $headers): int
    {
        $status = 0;
        foreach ($headers as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match) === 1) {
                $status = (int) $match[1];
            }
        }

        return $status;
    }

    /** @param list<string> $headers */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $header) {
            if (stripos($header, $name . ':') === 0) {
                return trim(substr($header, strlen($name) + 1));
            }
        }

        return null;
    }
}
