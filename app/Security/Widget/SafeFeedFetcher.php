<?php namespace App\Security\Widget;

/**
 * Class SafeFeedFetcher
 *
 * Validates XML feed URLs against SSRF (loopback, private, link-local / cloud
 * metadata, CGNAT, multicast, reserved IPv4/IPv6, IPv4-mapped IPv6, NAT64,
 * non-HTTP(S) schemes, and redirect hops) and enforces TLS verification,
 * timeouts, and response size caps.
 */
class SafeFeedFetcher
{
    public const MAX_REDIRECTS   = 5;
    public const TIMEOUT_SECONDS = 10;
    public const MAX_BODY_BYTES  = 2097152; // 2 MiB

    /**
     * Optional host resolver callback for testing: fn(string $host): array<string>.
     *
     * @var callable|null
     */
    protected $resolver;

    /**
     * Create a new SafeFeedFetcher instance.
     *
     * @param callable|null $resolver
     */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver;
    }

    /**
     * Validate a feed URL and return parsed metadata including resolved public IPs.
     *
     * @param  string $url
     * @return array{url:string,scheme:string,host:string,port:int,ips:array<int,string>}
     * @throws \InvalidArgumentException
     */
    public function validateUrl(string $url): array
    {
        $url = trim($url);

        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url)) {
            throw new \InvalidArgumentException('Invalid feed URL.');
        }

        $parts = parse_url($url);

        if (!is_array($parts)) {
            throw new \InvalidArgumentException('Malformed feed URL.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException("Unsupported feed URL scheme [{$scheme}].");
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('Feed URLs must not contain embedded credentials.');
        }

        $host = trim((string) ($parts['host'] ?? ''), '[]');

        if ($host === '') {
            throw new \InvalidArgumentException('Feed URL is missing a host.');
        }

        $port = isset($parts['port'])
            ? (int) $parts['port']
            : ($scheme === 'https' ? 443 : 80);

        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException('Invalid feed URL port.');
        }

        $ips = $this->resolveHost($host);

        if (empty($ips)) {
            throw new \InvalidArgumentException("Unable to resolve feed host [{$host}].");
        }

        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new \InvalidArgumentException("Feed host [{$host}] resolves to a restricted IP [{$ip}].");
            }
        }

        return [
            'url'    => $url,
            'scheme' => $scheme,
            'host'   => $host,
            'port'   => $port,
            'ips'    => array_values(array_unique($ips)),
        ];
    }

    /**
     * Determine whether an IP address is globally routable (public).
     *
     * @param  string $ip
     * @return bool
     */
    public static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        $packed = @inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        $len = strlen($packed);

        if ($len === 16) {
            $prefix10 = substr($packed, 0, 10);
            $bytes11  = substr($packed, 10, 2);
            $last4    = substr($packed, 12, 4);

            // IPv4-mapped IPv6 (::ffff:0:0/96)
            if ($prefix10 === str_repeat("\x00", 10) && $bytes11 === "\xff\xff") {
                $mapped = @inet_ntop($last4);

                return is_string($mapped) && self::isPublicIpv4($mapped);
            }

            // NAT64 well-known prefix (64:ff9b::/96)
            if (substr($packed, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\x00", 8)) {
                $embedded = @inet_ntop($last4);

                return is_string($embedded) && self::isPublicIpv4($embedded);
            }

            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }

            $firstByte  = ord($packed[0]);
            $secondByte = ord($packed[1]);

            if (($firstByte & 0xFE) === 0xFC) { // fc00::/7 ULA
                return false;
            }

            if ($firstByte === 0xFE && ($secondByte & 0xC0) === 0x80) { // fe80::/10 link-local
                return false;
            }

            if ($firstByte === 0xFF) { // ff00::/8 multicast
                return false;
            }

            if (substr($packed, 0, 8) === "\x01\x00" . str_repeat("\x00", 6)) { // 100::/64 discard
                return false;
            }

            if (substr($packed, 0, 4) === "\x20\x01\x0d\xb8") { // 2001:db8::/32 documentation
                return false;
            }

            return true;
        }

        if ($len === 4) {
            return self::isPublicIpv4($ip);
        }

        return false;
    }

    /**
     * Validate that an IPv4 address is globally routable.
     *
     * @param  string $ip
     * @return bool
     */
    protected static function isPublicIpv4(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        $long = ip2long($ip);

        if ($long === false) {
            return false;
        }

        $unsigned = (int) sprintf('%u', $long);

        $blockedCidrs = [
            [0x00000000, 0xFF000000], // 0.0.0.0/8
            [0x0A000000, 0xFF000000], // 10.0.0.0/8
            [0x64400000, 0xFFC00000], // 100.64.0.0/10 (RFC 6598 CGNAT)
            [0x7F000000, 0xFF000000], // 127.0.0.0/8 (loopback)
            [0xA9FE0000, 0xFFFF0000], // 169.254.0.0/16 (link-local / cloud metadata)
            [0xAC100000, 0xFFF00000], // 172.16.0.0/12
            [0xC0000000, 0xFFFFFF00], // 192.0.0.0/24
            [0xC0000200, 0xFFFFFF00], // 192.0.2.0/24
            [0xC0A80000, 0xFFFF0000], // 192.168.0.0/16
            [0xC6120000, 0xFFFE0000], // 198.18.0.0/15
            [0xC6336400, 0xFFFFFF00], // 198.51.100.0/24
            [0xCB007100, 0xFFFFFF00], // 203.0.113.0/24
            [0xE0000000, 0xF0000000], // 224.0.0.0/4
            [0xF0000000, 0xF0000000], // 240.0.0.0/4
        ];

        foreach ($blockedCidrs as list($network, $mask)) {
            if (($unsigned & $mask) === $network) {
                return false;
            }
        }

        return true;
    }

    /**
     * Fetch feed contents via PHP streams with TLS verification and per-hop redirect checks.
     *
     * @param  string $url
     * @return string
     * @throws \RuntimeException
     */
    public function fetchViaStream(string $url): string
    {
        $currentUrl = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $info       = $this->validateUrl($currentUrl);
            $pinnedIp   = $info['ips'][0];
            $connectUrl = $this->buildPinnedUrl($info, $pinnedIp);
            $hostHeader = $this->buildHostHeader($info);

            $context = stream_context_create([
                'http' => [
                    'method'          => 'GET',
                    'header'          => "Host: {$hostHeader}\r\n",
                    'follow_location' => 0,
                    'max_redirects'   => 0,
                    'ignore_errors'   => true,
                    'timeout'         => self::TIMEOUT_SECONDS,
                    'user_agent'      => 'PyroCMS XML Feed Widget',
                ],
                'ssl'  => [
                    'verify_peer'       => true,
                    'verify_peer_name'  => true,
                    'allow_self_signed' => false,
                    'SNI_enabled'       => true,
                    'peer_name'         => $info['host'],
                ],
            ]);

            $stream = @fopen($connectUrl, 'rb', false, $context);

            if ($stream === false) {
                throw new \RuntimeException("Unable to fetch feed URL [{$info['url']}].");
            }

            try {
                stream_set_timeout($stream, self::TIMEOUT_SECONDS);
                $meta    = stream_get_meta_data($stream);
                $headers = is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [];
                $status  = $this->parseStatusCode($headers);

                if ($status >= 300 && $status < 400) {
                    $location = $this->extractLocationHeader($headers);

                    if ($location === null) {
                        throw new \RuntimeException('Redirect response missing Location header.');
                    }

                    $currentUrl = $this->resolveRedirectUrl($info['url'], $location);
                    continue;
                }

                if ($status < 200 || $status >= 300) {
                    throw new \RuntimeException("Feed request returned HTTP status {$status}.");
                }

                $body = stream_get_contents($stream, self::MAX_BODY_BYTES + 1);

                if ($body === false) {
                    throw new \RuntimeException('Failed reading feed response body.');
                }

                if (strlen($body) > self::MAX_BODY_BYTES) {
                    throw new \RuntimeException('Feed response exceeds maximum allowed size.');
                }

                return $body;
            } finally {
                fclose($stream);
            }
        }

        throw new \RuntimeException('Feed URL exceeded maximum number of redirects.');
    }

    /**
     * Fetch feed contents via cURL with DNS pinning, TLS verification, and per-hop redirect checks.
     *
     * @param  string $url
     * @return string
     * @throws \RuntimeException
     */
    public function fetchViaCurl(string $url): string
    {
        if (!function_exists('curl_init')) {
            return $this->fetchViaStream($url);
        }

        $currentUrl = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $info      = $this->validateUrl($currentUrl);
            $pinnedIp  = $info['ips'][0];
            $pinTarget = strpos($pinnedIp, ':') !== false ? "[{$pinnedIp}]" : $pinnedIp;
            $headers   = [];
            $body      = '';
            $overflow  = false;

            $ch = curl_init($info['url']);

            if ($ch === false) {
                throw new \RuntimeException('Failed to initialize cURL.');
            }

            try {
                $opts = [
                    CURLOPT_RETURNTRANSFER => false,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_MAXREDIRS      => 0,
                    CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_SECONDS,
                    CURLOPT_TIMEOUT        => self::TIMEOUT_SECONDS,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_USERAGENT      => 'PyroCMS XML Feed Widget',
                    CURLOPT_RESOLVE        => ["{$info['host']}:{$info['port']}:{$pinTarget}"],
                    CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$headers) {
                        $headers[] = trim($headerLine);

                        return strlen($headerLine);
                    },
                    CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$body, &$overflow) {
                        $len = strlen($chunk);

                        if (strlen($body) + $len > self::MAX_BODY_BYTES) {
                            $overflow = true;

                            return 0;
                        }

                        $body .= $chunk;

                        return $len;
                    },
                ];

                if (defined('CURLOPT_PROTOCOLS_STR')) {
                    $opts[CURLOPT_PROTOCOLS_STR] = 'http,https';
                } elseif (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
                    $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
                }

                curl_setopt_array($ch, $opts);
                $ok     = curl_exec($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $error  = curl_error($ch);

                if ($overflow) {
                    throw new \RuntimeException('Feed response exceeds maximum allowed size.');
                }

                if ($ok === false) {
                    throw new \RuntimeException("Feed cURL request failed: {$error}");
                }

                if ($status >= 300 && $status < 400) {
                    $location = $this->extractLocationHeader($headers);

                    if ($location === null) {
                        throw new \RuntimeException('Redirect response missing Location header.');
                    }

                    $currentUrl = $this->resolveRedirectUrl($info['url'], $location);
                    continue;
                }

                if ($status < 200 || $status >= 300) {
                    throw new \RuntimeException("Feed request returned HTTP status {$status}.");
                }

                return $body;
            } finally {
                curl_close($ch);
            }
        }

        throw new \RuntimeException('Feed URL exceeded maximum number of redirects.');
    }

    /**
     * Resolve a redirect Location header against the current URL.
     *
     * @param  string $baseUrl
     * @param  string $location
     * @return string
     */
    public function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        $location = trim($location);

        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $base   = parse_url($baseUrl);
        $scheme = $base['scheme'] ?? 'https';
        $host   = $base['host'] ?? '';
        $port   = isset($base['port']) ? ':' . $base['port'] : '';

        if (strpos($location, '//') === 0) {
            return $scheme . ':' . $location;
        }

        if (strpos($location, '/') === 0) {
            return "{$scheme}://{$host}{$port}{$location}";
        }

        $basePath = $base['path'] ?? '/';
        $dir      = rtrim(dirname($basePath), '/');

        return "{$scheme}://{$host}{$port}{$dir}/{$location}";
    }

    /**
     * Build a stream connection URL pinned to a validated IP address to prevent DNS rebinding.
     *
     * @param  array{url:string,scheme:string,host:string,port:int,ips:array<int,string>} $info
     * @param  string                                                                    $ip
     * @return string
     */
    public function buildPinnedUrl(array $info, string $ip): string
    {
        $parts  = parse_url($info['url']);
        $ipHost = strpos($ip, ':') !== false ? "[{$ip}]" : $ip;
        $path   = $parts['path'] ?? '/';
        $query  = isset($parts['query']) ? '?' . $parts['query'] : '';

        return "{$info['scheme']}://{$ipHost}:{$info['port']}{$path}{$query}";
    }

    /**
     * Build the HTTP Host header matching the original URL host and port.
     *
     * @param  array{url:string,scheme:string,host:string,port:int,ips:array<int,string>} $info
     * @return string
     */
    public function buildHostHeader(array $info): string
    {
        $host        = strpos($info['host'], ':') !== false ? "[{$info['host']}]" : $info['host'];
        $defaultPort = $info['scheme'] === 'https' ? 443 : 80;

        return $info['port'] === $defaultPort ? $host : "{$host}:{$info['port']}";
    }

    /**
     * Resolve all A and AAAA IP addresses for a hostname.
     *
     * @param  string $host
     * @return array<int, string>
     */
    protected function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        if ($this->resolver !== null) {
            return array_values(array_filter((array) call_user_func($this->resolver, $host), 'is_string'));
        }

        $ips  = [];
        $ipv4 = @gethostbynamel($host);

        if (is_array($ipv4)) {
            $ips = array_merge($ips, $ipv4);
        }

        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);

            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ip'])) {
                        $ips[] = $record['ip'];
                    }

                    if (!empty($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * Extract HTTP status code from response headers.
     *
     * @param  array<int, string> $headers
     * @return int
     */
    protected function parseStatusCode(array $headers): int
    {
        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})\b#i', $line, $matches)) {
                return (int) $matches[1];
            }
        }

        return 0;
    }

    /**
     * Extract Location header from response headers.
     *
     * @param  array<int, string> $headers
     * @return string|null
     */
    protected function extractLocationHeader(array $headers): ?string
    {
        foreach ($headers as $line) {
            if (stripos($line, 'Location:') === 0) {
                $location = trim(substr($line, 9));

                return $location !== '' ? $location : null;
            }
        }

        return null;
    }
}
