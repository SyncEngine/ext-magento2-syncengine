<?php
/**
 * SyncEngine
 * Copyright (C) SyncEngine
 *
 * @license http://opensource.org/licenses/gpl-3.0.html GNU General Public License,version 3 (GPL-3.0)
 */

namespace SyncEngine\Connector\Model;

/**
 * Checks image URLs before they are fetched: http(s) only, no credentials, and the host may only resolve to
 * public IP addresses or to internal hosts/ranges the admin allowed. Returns the CURLOPT_RESOLVE entries that
 * pin the request to the checked addresses.
 */
class ImageUrlGuard
{
    public const NOT_ALLOWED = 1;
    public const DNS_FAILED  = 2;

    /**
     * Ranges that are never fetched unless allowed, checked on every PHP version on top of
     * FILTER_FLAG_GLOBAL_RANGE (PHP 8.2+) or the private/reserved flags (PHP 8.1).
     */
    private const BLOCKED_RANGES = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/96', '::ffff:0:0:0/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32',
        '3fff::/20', '5f00::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    /**
     * Cloud metadata services (AWS, GCP, Azure, OpenStack, ECS, Alibaba, Oracle). Only reachable when the
     * exact address is in the allow list, a host name or range entry does not open them.
     */
    private const METADATA_IPS = [
        '169.254.169.254', '169.254.170.2', '100.100.100.200', '192.0.0.192', '168.63.129.16', 'fd00:ec2::254',
    ];

    /**
     * IPv6 ranges that carry an IPv4 address: [range, offset of the IPv4 bytes]. The embedded address is checked.
     */
    private const EMBEDDED_IPV4 = [
        [ '::ffff:0:0/96', 12 ], // IPv4-mapped.
        [ '64:ff9b::/96', 12 ],  // NAT64 well-known prefix.
        [ '2002::/16', 2 ],      // 6to4.
    ];

    /**
     * Splits the allow list setting (one entry per line, commas and spaces also separate, # starts a comment).
     *
     * @return string[]
     */
    public static function splitList( string $value ): array
    {
        $value = (string) preg_replace( '/#.*$/m', '', $value );
        return array_values( array_filter( preg_split( '/[\s,]+/', $value ), 'strlen' ) );
    }

    /**
     * Returns null for a valid entry (host name, IP address or CIDR range), or the reason it is invalid.
     */
    public static function validateEntry( string $entry ): ?string
    {
        return null === self::parseEntry( $entry ) ? 'not a host name, IP address or CIDR range' : null;
    }

    /**
     * @param string[] $allowed Allow list entries: host names, IP addresses or CIDR ranges of internal hosts.
     *
     * @return string[] CURLOPT_RESOLVE entries (empty when the host is an IP literal, nothing to resolve then).
     *
     * @throws \DomainException With code NOT_ALLOWED or DNS_FAILED.
     */
    public function getResolveEntries( string $url, array $allowed = [] ): array
    {
        $parts  = parse_url( $url );
        $scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
        $host   = (string) ( $parts['host'] ?? '' );

        if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || '' === $host || isset( $parts['user'] ) ) {
            throw new \DomainException( 'URL not allowed', self::NOT_ALLOWED );
        }

        $allow = $this->parseAllowList( $allowed );

        $literal = trim( $host, '[]' );
        if ( filter_var( $literal, FILTER_VALIDATE_IP ) ) {
            if ( ! $this->isAllowedIp( $literal, false, $allow ) ) {
                throw new \DomainException( 'URL not allowed', self::NOT_ALLOWED );
            }
            return [];
        }

        // Other numeric notations (decimal, octal, hex) and anything with a colon are not hostnames.
        if ( str_contains( $host, ':' ) || preg_match( '/^(0x[0-9a-f]*|[0-9]+)(\.(0x[0-9a-f]*|[0-9]+))*\.?$/i', $host ) ) {
            throw new \DomainException( 'URL not allowed', self::NOT_ALLOWED );
        }

        $hostAllowed = in_array( self::normalizeHost( $host ), $allow['hosts'], true );

        $ips = $this->lookup( $host );
        if ( ! $ips && $hostAllowed ) {
            // Allowed internal names may only exist in /etc/hosts (Docker extra_hosts, Kubernetes hostAliases).
            $ips = $this->lookupSystem( $host );
        }
        if ( ! $ips ) {
            throw new \DomainException( 'Could not resolve host', self::DNS_FAILED );
        }

        foreach ( $ips as $ip ) {
            if ( ! $this->isAllowedIp( $ip, $hostAllowed, $allow ) ) {
                throw new \DomainException( 'URL not allowed', self::NOT_ALLOWED );
            }
        }

        // Prefer IPv4, not every server has IPv6 connectivity; curl falls back to the next address.
        usort( $ips, static fn ( $a, $b ) => str_contains( $a, ':' ) <=> str_contains( $b, ':' ) );
        if ( ! $this->supportsMultipleAddresses() ) {
            $ips = [ $ips[0] ];
        }

        $addresses = array_map( static fn ( $ip ) => str_contains( $ip, ':' ) ? '[' . $ip . ']' : $ip, $ips );
        $port      = (int) ( $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );

        return [ $host . ':' . $port . ':' . implode( ',', $addresses ) ];
    }

    public function isPublicIp( string $ip ): bool
    {
        $binary = @inet_pton( $ip );
        if ( false === $binary ) {
            return false;
        }

        $embedded = $this->getEmbeddedIpv4( $binary );
        if ( null !== $embedded ) {
            return $this->isPublicIp( $embedded );
        }

        $flags = defined( 'FILTER_FLAG_GLOBAL_RANGE' )
            ? FILTER_FLAG_GLOBAL_RANGE
            : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;

        if ( ! filter_var( $ip, FILTER_VALIDATE_IP, $flags ) ) {
            return false;
        }

        foreach ( self::BLOCKED_RANGES as $range ) {
            if ( $this->inRange( $binary, $range ) ) {
                return false;
            }
        }

        return ! $this->isMetadataIp( $binary );
    }

    /**
     * @param array{hosts: string[], ips: string[], ranges: string[]} $allow
     */
    private function isAllowedIp( string $ip, bool $hostAllowed, array $allow ): bool
    {
        $binary = @inet_pton( $ip );
        if ( false === $binary ) {
            return false;
        }

        $candidates = [ $binary ];
        $embedded   = $this->getEmbeddedIpv4( $binary );
        if ( null !== $embedded ) {
            $candidates[] = inet_pton( $embedded );
        }

        // Exact IP entries allow anything, also metadata addresses.
        foreach ( $candidates as $candidate ) {
            if ( in_array( $candidate, $allow['ips'], true ) ) {
                return true;
            }
        }

        foreach ( $candidates as $candidate ) {
            if ( $this->isMetadataIp( $candidate ) ) {
                return false;
            }
        }

        if ( $hostAllowed || $this->isPublicIp( $ip ) ) {
            return true;
        }

        foreach ( $candidates as $candidate ) {
            foreach ( $allow['ranges'] as $range ) {
                if ( $this->inRange( $candidate, $range ) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param string[] $entries
     *
     * @return array{hosts: string[], ips: string[], ranges: string[]} IPs in binary form.
     */
    private function parseAllowList( array $entries ): array
    {
        $allow = [ 'hosts' => [], 'ips' => [], 'ranges' => [] ];
        foreach ( $entries as $entry ) {
            $parsed = self::parseEntry( (string) $entry );
            if ( null !== $parsed ) {
                $allow[ $parsed[0] ][] = $parsed[1];
            }
        }
        return $allow;
    }

    /**
     * @return array{0: string, 1: string}|null ['hosts', name], ['ips', binary] or ['ranges', cidr]; null when invalid.
     */
    private static function parseEntry( string $entry ): ?array
    {
        $entry = trim( $entry );

        if ( str_contains( $entry, '/' ) ) {
            [ $ip, $bits ] = explode( '/', $entry, 2 );
            $ip     = trim( $ip, '[]' );
            $binary = @inet_pton( $ip );
            $max    = false === $binary ? 0 : strlen( $binary ) * 8;
            if ( false === $binary || ! ctype_digit( $bits ) || (int) $bits > $max ) {
                return null;
            }
            return [ 'ranges', inet_ntop( $binary ) . '/' . (int) $bits ];
        }

        $ip = trim( $entry, '[]' );
        if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
            return [ 'ips', inet_pton( $ip ) ];
        }

        $host = self::normalizeHost( $entry );
        if ( preg_match( '/^[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?(\.[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?)*$/', $host )
            && ! preg_match( '/^[0-9.]+$/', $host ) ) {
            return [ 'hosts', $host ];
        }

        return null;
    }

    private static function normalizeHost( string $host ): string
    {
        return rtrim( strtolower( $host ), '.' );
    }

    private function getEmbeddedIpv4( string $binary ): ?string
    {
        foreach ( self::EMBEDDED_IPV4 as [ $range, $offset ] ) {
            if ( $this->inRange( $binary, $range ) ) {
                return (string) inet_ntop( substr( $binary, $offset, 4 ) );
            }
        }
        return null;
    }

    private function isMetadataIp( string $binary ): bool
    {
        foreach ( self::METADATA_IPS as $ip ) {
            if ( inet_pton( $ip ) === $binary ) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return string[]
     */
    protected function lookup( string $host ): array
    {
        $ips = [];
        foreach ( (array) @dns_get_record( $host, DNS_A | DNS_AAAA ) as $record ) {
            $ips[] = $record['ip'] ?? $record['ipv6'] ?? null;
        }
        return array_values( array_unique( array_filter( $ips ) ) );
    }

    /**
     * System resolver (also reads /etc/hosts), IPv4 only.
     *
     * @return string[]
     */
    protected function lookupSystem( string $host ): array
    {
        return array_values( array_unique( (array) @gethostbynamel( $host ) ) );
    }

    /**
     * Several addresses per CURLOPT_RESOLVE entry need libcurl 7.59.
     */
    protected function supportsMultipleAddresses(): bool
    {
        return ( curl_version()['version_number'] ?? 0 ) >= 0x073B00;
    }

    private function inRange( string $binary, string $cidr ): bool
    {
        [ $subnet, $bits ] = explode( '/', $cidr );
        $subnet = inet_pton( $subnet );
        if ( strlen( $subnet ) !== strlen( $binary ) ) {
            return false;
        }

        $bits  = (int) $bits;
        $bytes = intdiv( $bits, 8 );
        if ( substr( $binary, 0, $bytes ) !== substr( $subnet, 0, $bytes ) ) {
            return false;
        }

        $rest = $bits % 8;
        if ( 0 === $rest ) {
            return true;
        }

        $mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
        return ( ord( $binary[ $bytes ] ) & $mask ) === ( ord( $subnet[ $bytes ] ) & $mask );
    }
}
