<?php

namespace Tests\Unit\Support;

use App\Exceptions\SourceFetchFailedException;
use App\Support\HostAddressResolver;
use App\Support\PublicUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicUrlTest extends TestCase
{
    #[DataProvider('refusedAddresses')]
    public function test_non_public_addresses_are_refused(string $url): void
    {
        $guard = new PublicUrl($this->resolver(['intranet.example' => ['10.0.0.5']]));

        $this->expectException(SourceFetchFailedException::class);
        $this->expectExceptionMessage(PublicUrl::NOT_PUBLIC);

        $guard->resolveDirective($url);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedAddresses(): array
    {
        return [
            'loopback' => ['http://127.0.0.1/feed'],
            'unspecified' => ['http://0.0.0.0/feed'],
            'private class A' => ['http://10.1.2.3/feed'],
            'private class B' => ['http://172.16.0.1/feed'],
            'private class C' => ['http://192.168.1.20/feed'],
            'link local' => ['http://169.254.169.254/latest'],
            'shared cgnat' => ['http://100.64.0.1/feed'],
            'multicast' => ['http://224.0.0.1/feed'],
            'ipv6 loopback' => ['http://[::1]/feed'],
            'ipv6 unique local' => ['http://[fc00::1]/feed'],
            'ipv6 link local' => ['http://[fe80::1]/feed'],
            'ipv4 mapped loopback' => ['http://[::ffff:127.0.0.1]/feed'],
            'name pointing at a private address' => ['https://intranet.example/feed'],
        ];
    }

    #[DataProvider('refusedUrls')]
    public function test_only_plain_http_and_https_urls_can_be_fetched(string $url): void
    {
        $guard = new PublicUrl($this->resolver(['example.com' => ['93.184.216.34']]));

        $this->expectException(SourceFetchFailedException::class);
        $this->expectExceptionMessage(PublicUrl::NOT_HTTP);

        $guard->resolveDirective($url);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedUrls(): array
    {
        return [
            'ftp' => ['ftp://example.com/feed'],
            'file' => ['file:///tmp/feed.xml'],
            'embedded credentials' => ['https://user:secret@example.com/feed'],
            'missing host' => ['http:///feed'],
        ];
    }

    public function test_an_unresolved_name_is_refused(): void
    {
        $guard = new PublicUrl($this->resolver([]));

        $this->expectException(SourceFetchFailedException::class);
        $this->expectExceptionMessage(PublicUrl::UNRESOLVED);

        $guard->resolveDirective('https://missing.example/feed');
    }

    public function test_a_public_address_is_pinned_for_the_connection(): void
    {
        $guard = new PublicUrl($this->resolver([
            'example.com' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
        ]));

        $this->assertSame(
            'example.com:443:93.184.216.34',
            $guard->resolveDirective('https://example.com/feed.xml'),
        );
        $this->assertSame(
            '8.8.8.8:80:8.8.8.8',
            $guard->resolveDirective('http://8.8.8.8/feed'),
        );
    }

    public function test_any_private_address_among_the_records_refuses_the_name(): void
    {
        $guard = new PublicUrl($this->resolver([
            'example.com' => ['93.184.216.34', '10.0.0.5'],
        ]));

        $this->expectException(SourceFetchFailedException::class);
        $this->expectExceptionMessage(PublicUrl::NOT_PUBLIC);

        $guard->resolveDirective('https://example.com/feed');
    }

    /**
     * @param  array<string, list<string>>  $map
     */
    private function resolver(array $map): HostAddressResolver
    {
        return new class($map) implements HostAddressResolver
        {
            /**
             * @param  array<string, list<string>>  $map
             */
            public function __construct(private array $map) {}

            public function addresses(string $host): array
            {
                return $this->map[$host] ?? [];
            }
        };
    }
}
