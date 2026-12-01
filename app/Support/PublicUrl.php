<?php

namespace App\Support;

use App\Exceptions\SourceFetchFailedException;

/**
 * Decides whether a URL may be fetched from the application host, and which
 * address that connection is pinned to.
 *
 * The scheme must be http or https, with no embedded credentials. Every
 * resolved address must be a public unicast address: not loopback, link-local,
 * private, shared (CGNAT), multicast, or otherwise reserved. The returned
 * directive pins the connection to one of those public addresses so a later
 * lookup cannot steer it elsewhere.
 */
class PublicUrl
{
    public const NOT_HTTP = 'Only a public http or https address can be fetched.';

    public const NOT_PUBLIC = 'That address is not public.';

    public const UNRESOLVED = 'The address could not be resolved.';

    public function __construct(private HostAddressResolver $resolver = new SystemHostResolver) {}

    public function resolveDirective(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts)) {
            throw new SourceFetchFailedException(self::NOT_HTTP);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            throw new SourceFetchFailedException(self::NOT_HTTP);
        }

        $host = $parts['host'] ?? null;

        if (! is_string($host) || $host === '') {
            throw new SourceFetchFailedException(self::NOT_HTTP);
        }

        // parse_url keeps the brackets around an IPv6 literal; the address and
        // the resolve directive both use the bare form.
        $host = trim(rtrim($host, '.'), '[]');
        $lookup = strtolower($host);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        if ($lookup === '' || $port < 1) {
            throw new SourceFetchFailedException(self::NOT_HTTP);
        }

        $addresses = filter_var($lookup, FILTER_VALIDATE_IP) !== false
            ? [$lookup]
            : $this->resolver->addresses($lookup);

        if ($addresses === []) {
            throw new SourceFetchFailedException(self::UNRESOLVED);
        }

        $pinned = null;

        foreach ($addresses as $address) {
            if (! $this->isPublic($address)) {
                throw new SourceFetchFailedException(self::NOT_PUBLIC);
            }

            $pinned ??= $address;
        }

        $literal = str_contains((string) $pinned, ':') ? '['.$pinned.']' : $pinned;

        return $host.':'.$port.':'.$literal;
    }

    private function isPublic(string $ip): bool
    {
        $packed = inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16 && str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            return $this->isPublic((string) inet_ntop(substr($packed, 12)));
        }

        if (strlen($packed) === 16 && ord($packed[0]) === 0xFF) {
            return false;
        }

        if (strlen($packed) === 4) {
            $value = unpack('N', $packed);

            if (! is_array($value)) {
                return false;
            }

            $number = $value[1];
            $first = ($number >> 24) & 0xFF;
            $second = ($number >> 16) & 0xFF;

            if ($first >= 224 && $first <= 239) {
                return false;
            }

            if ($first === 100 && $second >= 64 && $second <= 127) {
                return false;
            }
        }

        $flag = strlen($packed) === 4 ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;

        return filter_var($ip, FILTER_VALIDATE_IP, $flag | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
