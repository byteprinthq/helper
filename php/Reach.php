<?php

declare(strict_types=1);

namespace Helper;

use CurlHandle;

/**
 * The only door to the outside. One address, looked up once and bound to what was found, never sent on to another one,
 * with an end to its time and its size. https only, except for the address the owner allowed for a machine of his own.
 */
final class Reach
{
    /** All of an answer together, with the parts nobody sees. */
    private const int MOST_BYTES = 6_000_000;

    private const int ERROR_BYTES = 20_000;

    /** So long the service may be silent. Some models think first. */
    private const int SILENT = 75;

    /** @return array{scheme: string, host: string, port: int, path: string} */
    public static function parts(string $url, bool $own): array
    {
        $parts = preg_match('~^[\x21-\x7E]+$~D', $url) === 1 ? (parse_url($url) ?: []) : [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if ($host === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || preg_match('~^[a-z0-9.:_-]+$~D', $host) !== 1) {
            throw new Trouble('address_shape');
        }
        if ($scheme !== 'https' && ! ($own && $scheme === 'http')) {
            throw new Trouble('address_https');
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $parts['port'] ?? ($scheme === 'http' ? 80 : 443), 'path' => $parts['path'] ?? '/'];
    }

    /**
     * @param  list<string>  $headers
     * @param  callable(string): void  $take  gets the answer in pieces, only when the service said 200
     * @param  callable(): bool  $on  asked about once a second; false ends the request
     * @return array{status: int, error: string, stopped: bool}
     */
    public static function post(string $url, bool $own, array $headers, string $body, int $seconds, callable $take, callable $on): array
    {
        $to = self::parts($url, $own);
        $address = self::address($to['host'], $own);
        if ($to['scheme'] === 'http' && self::isPublic($address)) {
            throw new Trouble('address_https');
        }
        $error = '';
        $bytes = 0;
        $stopped = $large = false;
        $problem = null;
        $heard = microtime(true);
        $silent = false;
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: Byteprint-Helper/1.0', 'Expect:', ...$headers],
            // The name is not looked up a second time, so it cannot change its mind in between.
            CURLOPT_RESOLVE => ["{$to['host']}:{$to['port']}:".(str_contains($address, ':') ? "[$address]" : $address)],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS_STR => $to['scheme'],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => $seconds,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static function () use ($on, &$stopped, &$problem, &$heard, &$silent): int {
                try {
                    $stopped = $stopped || ! $on();
                } catch (\Throwable $caught) {
                    $problem = $caught;
                }
                $silent = microtime(true) - $heard > self::SILENT;

                return $stopped || $problem !== null || $silent ? 1 : 0;
            },
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $curl, string $piece) use ($take, &$error, &$bytes, &$large, &$problem, &$heard): int {
                $heard = microtime(true);
                $bytes += strlen($piece);
                if (curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
                    $error .= substr($piece, 0, max(0, self::ERROR_BYTES - strlen($error)));

                    return $bytes > self::ERROR_BYTES ? 0 : strlen($piece);
                }
                if ($bytes > self::MOST_BYTES) {
                    $large = true;

                    return 0;
                }
                try {
                    $take($piece);
                } catch (\Throwable $caught) {
                    $problem = $caught;

                    return 0;
                }

                return strlen($piece);
            },
        ]);
        curl_exec($curl);
        $code = curl_errno($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($problem !== null) {
            throw $problem;
        }
        if ($stopped) {
            return ['status' => $status, 'error' => '', 'stopped' => true];
        }
        if ($large) {
            throw new Trouble('too_large', 502);
        }
        if ($silent || $code === CURLE_OPERATION_TIMEDOUT) {
            throw new Trouble($status === 200 || $silent ? 'too_slow' : 'no_contact', 504);
        }
        if (in_array($code, [CURLE_SSL_CONNECT_ERROR, CURLE_SSL_PEER_CERTIFICATE, CURLE_SSL_CACERT], true)) {
            throw new Trouble('no_certificate', 502);
        }
        if ($status === 0) {
            throw new Trouble('no_contact', 502);
        }
        if ($status === 200 && $code !== 0) {
            throw new Trouble('broken', 502);
        }

        return ['status' => $status, 'error' => $error, 'stopped' => false];
    }

    /** Looks the name up once. Every address behind it has to be fine, not only the first. */
    public static function address(string $host, bool $own): string
    {
        $all = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : array_merge(
            array_column(@dns_get_record($host, DNS_A) ?: [], 'ip'),
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        );
        if ($all === [] && $own) {
            // Names of the own network often stand in the hosts file only.
            $all = gethostbynamel($host) ?: [];
        }
        foreach ($all as $address) {
            if (! ($own ? self::isMachine($address) : self::isPublic($address))) {
                throw new Trouble('address_private');
            }
        }

        return $all[0] ?? throw new Trouble('address_unknown');
    }

    /** Fit for a machine of the owner: not "everywhere", not link-local (where clouds keep their keys), not an address for many. */
    public static function isMachine(string $address): bool
    {
        $raw = (string) @inet_pton($address);
        if (strlen($raw) === 16) {
            if (str_starts_with($raw, str_repeat("\0", 10)."\xff\xff") || str_starts_with($raw, "\x00\x64\xff\x9b".str_repeat("\0", 8))) {
                return self::isMachine((string) inet_ntop(substr($raw, 12)));
            }

            return $raw !== str_repeat("\0", 16) && $raw[0] !== "\xff" && ! ($raw[0] === "\xfe" && (ord($raw[1]) & 0xC0) === 0x80)
                // fd00:ec2::254, where Amazon answers over IPv6
                && ! str_starts_with($raw, "\xfd\x00\x0e\xc2");
        }

        return strlen($raw) === 4 && ord($raw[0]) !== 0 && ord($raw[0]) < 224 && ! str_starts_with($raw, "\xa9\xfe") && $address !== '100.100.100.200';
    }

    public static function isPublic(string $address): bool
    {
        $raw = @inet_pton($address);
        // An IPv4 address in an IPv6 coat: ::ffff:a.b.c.d, 64:ff9b::a.b.c.d and 2002:abcd::.
        if ($raw !== false && strlen($raw) === 16) {
            $inner = match (true) {
                str_starts_with($raw, str_repeat("\0", 10)."\xff\xff"), str_starts_with($raw, "\x00\x64\xff\x9b".str_repeat("\0", 8)) => substr($raw, 12),
                str_starts_with($raw, "\x20\x02") => substr($raw, 2, 4),
                default => null,
            };
            if ($inner !== null) {
                return self::isPublic((string) inet_ntop($inner));
            }
        }
        // Addresses for many at once: 224.0.0.0/4 and ff00::/8.
        if ($raw === false || (strlen($raw) === 4 ? ord($raw[0]) >= 224 : $raw[0] === "\xff")) {
            return false;
        }
        // 100.64.0.0/10 belongs to providers and private meshes; PHP counts it as public.
        if (str_starts_with($address, '100.') && ($second = (int) explode('.', $address)[1]) >= 64 && $second < 128) {
            return false;
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
