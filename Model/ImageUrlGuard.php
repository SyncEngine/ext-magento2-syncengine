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
 * public IP addresses. Returns the CURLOPT_RESOLVE entries that pin the request to the checked addresses.
 */
class ImageUrlGuard
{
    public const NOT_ALLOWED = 1;
    public const DNS_FAILED  = 2;

    /**
     * Ranges that are never fetched, checked on every PHP version on top of FILTER_FLAG_GLOBAL_RANGE
     * (PHP 8.2+) or the private/reserved flags (PHP 8.1).
     */
    private const BLOCKED_RANGES = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/96', '::ffff:0:0:0/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32',
        '3fff::/20', '5f00::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    /**
     * IPv6 ranges that carry an IPv4 address: [range, offset of the IPv4 bytes]. The embedded address is checked too.
     */
    private const EMBEDDED_IPV4 = [
        [ '::ffff:0:0/96', 12 ], // IPv4-mapped.
        [ '64:ff9b::/96', 12 ],  // NAT64 well-known prefix.
        [ '2002::/16', 2 ],      // 6to4.
    ];

    /**
     * @return string[] CURLOPT_RESOLVE entries (empty when the host is an IP literal, nothing to resolve then).
     *
     * @throws \DomainException With code NOT_ALLOWED or DNS_FAILED.
     */
    public function getResolveEntries( string $url ): array
    {
        $parts  = parse_url( $url );
        $scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
        $host   = (string) ( $parts['host'] ?? '' );

        if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || '' === $host || isset( $parts['user'] ) ) {
            throw new \DomainException( 'URL not allowed', self::NOT_ALLOWED );
        }

        $literal = trim( $host, '[]' );
        if ( filter_var( $literal, FILTER_VALIDATE_IP ) ) {
            if ( ! $this->isPublicIp( $literal ) ) {
                throw new \DomainException( 'URL not allowed', self::NOT_ALLOWED );
            }
            return [];
        }

        // Other numeric notations (decimal, octal, hex) and anything with a colon are not hostnames.
        if ( str_contains( $host, ':' ) || preg_match( '/^(0x[0-9a-f]*|[0-9]+)(\.(0x[0-9a-f]*|[0-9]+))*\.?$/i', $host ) ) {
            throw new \DomainException( 'URL not allowed', self::NOT_ALLOWED );
        }

        $ips = $this->lookup( $host );
        if ( ! $ips ) {
            throw new \DomainException( 'Could not resolve host', self::DNS_FAILED );
        }

        foreach ( $ips as $ip ) {
            if ( ! $this->isPublicIp( $ip ) ) {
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
        $flags = defined( 'FILTER_FLAG_GLOBAL_RANGE' )
            ? FILTER_FLAG_GLOBAL_RANGE
            : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;

        $binary = @inet_pton( $ip );
        if ( false === $binary ) {
            return false;
        }

        foreach ( self::EMBEDDED_IPV4 as [ $range, $offset ] ) {
            if ( $this->inRange( $binary, $range ) ) {
                return $this->isPublicIp( (string) inet_ntop( substr( $binary, $offset, 4 ) ) );
            }
        }

        if ( ! filter_var( $ip, FILTER_VALIDATE_IP, $flags ) ) {
            return false;
        }

        foreach ( self::BLOCKED_RANGES as $range ) {
            if ( $this->inRange( $binary, $range ) ) {
                return false;
            }
        }

        return true;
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
