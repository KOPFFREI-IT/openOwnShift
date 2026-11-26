<?php
/**
 * List of allowed IP addresses (comma-separated), e.g. for the PIN login on
 * the display. An entry is an address (IPv4 or IPv6), a network in CIDR
 * notation (192.168.1.0/24, fd00::/8) or an IPv4 address with wildcards
 * (192.168.1.*; a trailing "*" also covers the remaining octets, 10.* equals
 * 10.*.*.*).
 */
final class IpList {

    /** @return list<string> */
    private static function entries(string $list): array {
        return array_values(array_filter(array_map('trim', explode(',', $list)), fn($e) => $e !== ''));
    }

    /**
     * First invalid entry of the list, null if all are valid
     */
    public static function firstInvalidEntry(string $list): ?string {
        foreach (self::entries($list) as $entry) {
            if (!self::isValid($entry)) {
                return $entry;
            }
        }
        return null;
    }

    /**
     * Is the address covered by one of the entries? Invalid entries allow nothing.
     */
    public static function contains(string $list, string $ip): bool {
        // IPv4 over an IPv6 socket (::ffff:192.168.1.5) counts as IPv4
        if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $ip = substr($ip, 7);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        foreach (self::entries($list) as $entry) {
            if (self::matches($entry, $ip)) {
                return true;
            }
        }
        return false;
    }

    private static function isValid(string $entry): bool {
        if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        return self::network($entry) !== null || self::wildcardPattern($entry) !== null;
    }

    private static function matches(string $entry, string $ip): bool {
        if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
            return inet_pton($entry) === inet_pton($ip);
        }
        $network = self::network($entry);
        if ($network !== null) {
            return self::inNetwork($ip, $network[0], $network[1]);
        }
        $pattern = self::wildcardPattern($entry);
        return $pattern !== null && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && preg_match($pattern, $ip) === 1;
    }

    /**
     * Network in CIDR notation as [binary network address, prefix length]
     *
     * @return array{0: string, 1: int}|null
     */
    private static function network(string $entry): ?array {
        if (!preg_match('/^([0-9a-fA-F:.]+)\/(\d{1,3})$/', $entry, $m)
            || filter_var($m[1], FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $address = inet_pton($m[1]);
        $prefix = (int)$m[2];
        return $address !== false && $prefix <= strlen($address) * 8 ? [$address, $prefix] : null;
    }

    private static function inNetwork(string $ip, string $network, int $prefix): bool {
        $address = inet_pton($ip);
        if ($address === false || strlen($address) !== strlen($network)) {
            return false;
        }
        $fullBytes = intdiv($prefix, 8);
        if (substr($address, 0, $fullBytes) !== substr($network, 0, $fullBytes)) {
            return false;
        }
        $restBits = $prefix % 8;
        if ($restBits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $restBits)) & 0xFF;
        return (ord($address[$fullBytes]) & $mask) === (ord($network[$fullBytes]) & $mask);
    }

    /** Regular expression for an IPv4 address with wildcards, null if it is none */
    private static function wildcardPattern(string $entry): ?string {
        $parts = explode('.', $entry);
        if (!in_array('*', $parts, true) || count($parts) > 4) {
            return null;
        }
        if (count($parts) < 4) {
            if (end($parts) !== '*') {
                return null;
            }
            $parts = array_pad($parts, 4, '*');
        }
        $pattern = [];
        foreach ($parts as $part) {
            if ($part === '*') {
                $pattern[] = '\d{1,3}';
            } elseif (preg_match('/^\d{1,3}$/', $part) && (int)$part <= 255) {
                $pattern[] = (string)(int)$part;
            } else {
                return null;
            }
        }
        return '/^' . implode('\.', $pattern) . '$/';
    }
}
