<?php

namespace App\Support;

/**
 * Resolves a hostname with DNS. Only addresses that pass FILTER_VALIDATE_IP
 * are returned, so a lookup that echoes the name back is not treated as an
 * address we can connect to.
 */
class SystemHostResolver implements HostAddressResolver
{
    public function addresses(string $host): array
    {
        $found = [];
        $records = @dns_get_record($host, DNS_A + DNS_AAAA);

        if (is_array($records)) {
            foreach ($records as $record) {
                foreach (['ip', 'ipv6'] as $key) {
                    $address = $record[$key] ?? null;

                    if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false) {
                        $found[] = $address;
                    }
                }
            }
        }

        if ($found === []) {
            $v4 = @gethostbynamel($host);

            if (is_array($v4)) {
                foreach ($v4 as $address) {
                    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                        $found[] = $address;
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }
}
