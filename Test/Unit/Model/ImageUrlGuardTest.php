<?php
/**
 * SyncEngine
 * Copyright (C) SyncEngine
 *
 * @license http://opensource.org/licenses/gpl-3.0.html GNU General Public License,version 3 (GPL-3.0)
 */

declare(strict_types=1);

namespace SyncEngine\Connector\Test\Unit\Model;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SyncEngine\Connector\Model\ImageUrlGuard;

class ImageUrlGuardTest extends TestCase
{
    /**
     * @param array<string, string[]|false> $dns
     * @param array<string, string[]> $hostsFile
     */
    private function guard(array $dns = [], bool $multiple = true, array $hostsFile = []): ImageUrlGuard
    {
        return new class($dns, $multiple, $hostsFile) extends ImageUrlGuard {
            public function __construct(private array $dns, private bool $multiple, private array $hostsFile)
            {
            }

            protected function lookup(string $host): array
            {
                return $this->dns[$host] ?? [];
            }

            protected function lookupSystem(string $host): array
            {
                return $this->hostsFile[$host] ?? [];
            }

            protected function supportsMultipleAddresses(): bool
            {
                return $this->multiple;
            }
        };
    }

    private function assertRefused(ImageUrlGuard $guard, string $url, int $code, array $allowed = []): void
    {
        try {
            $guard->getResolveEntries($url, $allowed);
            $this->fail('Expected refusal for ' . $url);
        } catch (\DomainException $e) {
            $this->assertSame($code, $e->getCode(), $url);
        }
    }

    public function testAllowedHostNameAllowsItsInternalAddressesAndPinsThem(): void
    {
        $guard = $this->guard(['pim' => ['172.18.0.5', 'fd00::5']]);

        $this->assertRefused($guard, 'http://pim/a.jpg', ImageUrlGuard::NOT_ALLOWED);
        $this->assertSame(['pim:80:172.18.0.5,[fd00::5]'], $guard->getResolveEntries('http://pim/a.jpg', ['PIM.']));
        $this->assertRefused($guard, 'http://pim/a.jpg', ImageUrlGuard::NOT_ALLOWED, ['other']);
    }

    public function testAllowedHostNameFallsBackToHostsFile(): void
    {
        $guard = $this->guard([], true, ['nas' => ['192.168.1.20']]);

        $this->assertSame(['nas:80:192.168.1.20'], $guard->getResolveEntries('http://nas/a.jpg', ['nas']));
        $this->assertRefused($guard, 'http://nas/a.jpg', ImageUrlGuard::DNS_FAILED);
    }

    public function testAllowedRangesIpv4AndIpv6(): void
    {
        $guard = $this->guard(['minio' => ['10.1.2.3'], 'nas6' => ['fd12:3456::7']]);
        $allowed = ['10.0.0.0/8', 'fd12:3456::/32'];

        $this->assertSame(['minio:9000:10.1.2.3'], $guard->getResolveEntries('http://minio:9000/a.jpg', $allowed));
        $this->assertSame(['nas6:80:[fd12:3456::7]'], $guard->getResolveEntries('http://nas6/a.jpg', $allowed));
        $this->assertSame([], $guard->getResolveEntries('http://10.9.9.9/a.jpg', $allowed));
        $this->assertSame([], $guard->getResolveEntries('http://[fd12:3456::1]/a.jpg', $allowed));
        $this->assertRefused($guard, 'http://192.168.1.1/a.jpg', ImageUrlGuard::NOT_ALLOWED, $allowed);
        $this->assertRefused($guard, 'http://[fd99::1]/a.jpg', ImageUrlGuard::NOT_ALLOWED, $allowed);
    }

    public function testMetadataAddressesNeedAnExactIpEntry(): void
    {
        $guard = $this->guard(['meta' => ['169.254.169.254']]);

        $this->assertRefused($guard, 'http://meta/a.jpg', ImageUrlGuard::NOT_ALLOWED, ['meta']);
        $this->assertRefused($guard, 'http://169.254.169.254/a.jpg', ImageUrlGuard::NOT_ALLOWED, ['169.254.0.0/16', '0.0.0.0/0']);
        $this->assertRefused($guard, 'http://100.100.100.200/a.jpg', ImageUrlGuard::NOT_ALLOWED, ['100.64.0.0/10']);
        $this->assertRefused($guard, 'http://[fd00:ec2::254]/a.jpg', ImageUrlGuard::NOT_ALLOWED, ['fd00::/8']);
        $this->assertRefused($guard, 'http://[64:ff9b::a9fe:a9fe]/a.jpg', ImageUrlGuard::NOT_ALLOWED, ['169.254.0.0/16']);
        $this->assertSame([], $guard->getResolveEntries('http://169.254.169.254/a.jpg', ['169.254.169.254']));
        $this->assertSame(['meta:80:169.254.169.254'], $guard->getResolveEntries('http://meta/a.jpg', ['meta', '169.254.169.254']));
    }

    public function testAllowListParsing(): void
    {
        $this->assertSame(['pim', '10.0.0.0/8', 'fd00::/8', 'nas.local'], ImageUrlGuard::splitList("pim\n# comment\n10.0.0.0/8, fd00::/8\r\n  nas.local # NAS\n"));

        foreach (['pim', 'minio_1.internal', '10.0.0.5', 'fd00::1', '[fd00::1]', '10.0.0.0/8', 'fd00::/8', '0.0.0.0/0'] as $valid) {
            $this->assertNull(ImageUrlGuard::validateEntry($valid), $valid);
        }
        foreach (['10.0.0.0/33', 'fd00::/129', '10.0.0/8', 'pim:8080', 'http://pim', '10.0.0.0/x', '-pim', '1.2.3'] as $invalid) {
            $this->assertNotNull(ImageUrlGuard::validateEntry($invalid), $invalid);
        }
    }

    public function testPinsAllAddressesIpv4First(): void
    {
        $guard = $this->guard(['img.example.com' => ['2606:4700::6810:84e5', '104.16.132.229', '104.16.133.229']]);

        $this->assertSame(
            ['img.example.com:443:104.16.132.229,104.16.133.229,[2606:4700::6810:84e5]'],
            $guard->getResolveEntries('https://img.example.com/a.jpg')
        );
    }

    public function testPinsFirstIpv4OnlyWithoutMultiAddressSupport(): void
    {
        $guard = $this->guard(['img.example.com' => ['2606:4700::6810:84e5', '104.16.132.229']], false);

        $this->assertSame(['img.example.com:8080:104.16.132.229'], $guard->getResolveEntries('http://img.example.com:8080/a.jpg'));
    }

    public function testIpLiteralsNeedNoResolveEntry(): void
    {
        $guard = $this->guard();

        $this->assertSame([], $guard->getResolveEntries('http://[2606:4700:4700::1111]/a.jpg'));
        $this->assertSame([], $guard->getResolveEntries('https://1.1.1.1/a.jpg'));
    }

    public function testDnsFailureHasItsOwnCode(): void
    {
        $this->assertRefused($this->guard(), 'https://unknown.example.com/a.jpg', ImageUrlGuard::DNS_FAILED);
    }

    public function testRefusesWhenOneAddressIsInternal(): void
    {
        $guard = $this->guard(['mixed.example.com' => ['104.16.132.229', '10.0.0.5']]);

        $this->assertRefused($guard, 'https://mixed.example.com/a.jpg', ImageUrlGuard::NOT_ALLOWED);
    }

    public static function refusedUrls(): array
    {
        return [
            'ftp' => ['ftp://example.com/a.jpg'],
            'credentials' => ['https://user:pw@example.com/a.jpg'],
            'decimal' => ['http://2130706433/a.jpg'],
            'hex' => ['http://0x7f.0.0.1/a.jpg'],
            'loopback v6' => ['http://[::1]/a.jpg'],
        ];
    }

    #[DataProvider('refusedUrls')]
    public function testRefusedUrls(string $url): void
    {
        $this->assertRefused($this->guard(), $url, ImageUrlGuard::NOT_ALLOWED);
    }

    public static function blockedIps(): array
    {
        return [
            ['127.0.0.1'], ['10.1.2.3'], ['172.16.0.1'], ['192.168.1.1'], ['169.254.169.254'],
            ['100.100.100.200'], ['198.18.0.1'], ['192.0.0.8'], ['224.0.0.1'], ['240.0.0.1'], ['0.0.0.0'],
            ['::1'], ['::'], ['fd00::1'], ['fe80::1'], ['ff02::1'], ['2001:db8::1'],
            ['::ffff:127.0.0.1'], ['64:ff9b::a9fe:a9fe'], ['64:ff9b::7f00:1'], ['64:ff9b:1::a00:1'],
            ['2002:7f00:1::'], ['2002:a00:1::'], ['2001:0:4136:e378:8000:63bf:3fff:fdd2'], ['168.63.129.16'],
        ];
    }

    #[DataProvider('blockedIps')]
    public function testBlockedIps(string $ip): void
    {
        $this->assertFalse($this->guard()->isPublicIp($ip), $ip);
    }

    public static function publicIps(): array
    {
        return [['1.1.1.1'], ['104.16.132.229'], ['2606:4700:4700::1111'], ['64:ff9b::808:808'], ['2002:808:808::']];
    }

    #[DataProvider('publicIps')]
    public function testPublicIps(string $ip): void
    {
        $this->assertTrue($this->guard()->isPublicIp($ip), $ip);
    }
}
