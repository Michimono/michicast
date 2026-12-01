<?php

namespace Tests\Feature\Support;

use App\Exceptions\SourceFetchFailedException;
use App\Support\HostAddressResolver;
use App\Support\PublicHttp;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_a_public_redirect_is_followed_and_the_final_body_is_returned(): void
    {
        Http::fake([
            'https://example.com/start' => Http::response('', 302, ['Location' => 'https://cdn.example.com/feed.xml']),
            'https://cdn.example.com/feed.xml' => Http::response('<rss></rss>', 200),
        ]);

        $response = $this->client()->get(...$this->request('https://example.com/start'));

        $this->assertSame('<rss></rss>', $response->body());
        Http::assertSentCount(2);
    }

    public function test_a_private_url_is_refused_before_a_connection(): void
    {
        Http::fake();

        try {
            $this->client()->get(...$this->request('http://127.0.0.1/feed'));
            $this->fail('A loopback address was fetched.');
        } catch (SourceFetchFailedException $exception) {
            $this->assertSame(PublicUrl::NOT_PUBLIC, $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_a_redirect_to_a_private_address_is_refused_before_that_connection(): void
    {
        Http::fake([
            'https://example.com/start' => Http::response('', 302, ['Location' => 'http://10.0.0.5/feed']),
        ]);

        try {
            $this->client()->get(...$this->request('https://example.com/start'));
            $this->fail('A redirect to a private address was fetched.');
        } catch (SourceFetchFailedException $exception) {
            $this->assertSame(PublicUrl::NOT_PUBLIC, $exception->getMessage());
        }

        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '10.0.0.5'));
    }

    public function test_a_relative_redirect_stays_on_the_public_host(): void
    {
        Http::fake([
            'https://example.com/old' => Http::response('', 301, ['Location' => '/feed.xml']),
            'https://example.com/feed.xml' => Http::response('ok', 200),
        ]);

        $response = $this->client()->get(...$this->request('https://example.com/old'));

        $this->assertSame('ok', $response->body());
    }

    public function test_too_many_redirects_are_refused(): void
    {
        Http::fake([
            'https://example.com/*' => Http::response('', 302, ['Location' => 'https://example.com/again']),
        ]);

        $this->expectException(SourceFetchFailedException::class);
        $this->expectExceptionMessage(PublicHttp::TOO_MANY_REDIRECTS);

        $this->client()->get(...$this->request('https://example.com/start'));
    }

    public function test_a_response_over_the_byte_cap_is_refused(): void
    {
        Http::fake([
            'https://example.com/feed' => Http::response('short', 200, ['Content-Length' => '9']),
        ]);

        $this->expectException(SourceFetchFailedException::class);
        $this->expectExceptionMessage('The feed is larger than the 8 byte limit.');

        $this->client()->get(...$this->request('https://example.com/feed', maxResponseBytes: 8));
    }

    public function test_a_body_over_the_byte_cap_is_refused_without_a_length_header(): void
    {
        Http::fake([
            'https://example.com/feed' => Http::response('123456789', 200),
        ]);

        $this->expectException(SourceFetchFailedException::class);
        $this->expectExceptionMessage('The feed is larger than the 8 byte limit.');

        $this->client()->get(...$this->request('https://example.com/feed', maxResponseBytes: 8));
    }

    private function client(): PublicHttp
    {
        return new PublicHttp(new PublicUrl(new class implements HostAddressResolver
        {
            public function addresses(string $host): array
            {
                return match ($host) {
                    'example.com', 'cdn.example.com' => ['93.184.216.34'],
                    default => [],
                };
            }
        }));
    }

    /**
     * @return array{0: string, 1: array<string, string>, 2: int, 3: int, 4: int, 5: int, 6: string, 7: string, 8?: int}
     */
    private function request(string $url, int $maxResponseBytes = PublicHttp::MAX_RESPONSE_BYTES): array
    {
        return [
            $url,
            ['Accept' => 'application/xml'],
            5,
            2,
            0,
            0,
            'Michicast/1.0',
            'The feed is larger than the '.$maxResponseBytes.' byte limit.',
            $maxResponseBytes,
        ];
    }
}
