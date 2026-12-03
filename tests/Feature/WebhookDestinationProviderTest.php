<?php

namespace Tests\Feature;

use App\Enums\DeliveryFailure;
use App\Support\DestinationDefinition;
use App\Support\DestinationProviderRegistry;
use App\Support\DestinationTypePresentation;
use App\Support\HostAddressResolver;
use App\Support\Mapping\DefaultMappings;
use App\Support\Mapping\LogicalMessageAdapter;
use App\Support\Mapping\MappingEngine;
use App\Support\Mapping\ProviderSchemas;
use App\Support\PreparedMessage;
use App\Support\PublicUrl;
use App\Support\SecretRedactor;
use App\Support\WebhookDestinationProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebhookDestinationProviderTest extends TestCase
{
    private const URL = 'https://hooks.example.com/in/whk-secret-path-token-0123456789';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_the_webhook_provider_is_registered(): void
    {
        $registry = $this->app->make(DestinationProviderRegistry::class);

        $this->assertTrue($registry->has('webhook'));
        $this->assertInstanceOf(WebhookDestinationProvider::class, $registry->get('webhook'));
        $this->assertSame('Webhook', $registry->options()['webhook']);
        $this->assertTrue($registry->capabilities('webhook')->supportsConnectionTest);
        $this->assertSame(['image'], $registry->mediaSupport('webhook')->types);
        $this->assertContains('webhook', $registry->selectableTypes());
        $this->assertSame('WH', DestinationTypePresentation::for('webhook', 'Webhook')['icon']);
    }

    public function test_a_message_posts_the_documented_json_with_the_headers(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response(['id' => 'evt_42'], 200)]);

        $result = $this->provider()->publish(
            $this->definition(['headers' => "Authorization: Bearer whk-header-secret-1\nX-Source: michicast"]),
            new PreparedMessage('Launch day is here.', 'https://example.com/launch', [
                ['type' => 'video', 'url' => 'https://cdn.example.com/clip.mp4'],
                ['type' => 'image', 'url' => 'https://cdn.example.com/one.jpg'],
            ], [
                'title' => 'We launched',
                'published_at' => '2026-12-03T17:00:00+01:00',
            ]),
        );

        $this->assertTrue($result->successful);
        $this->assertSame('evt_42', $result->externalReference);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === self::URL
                && $request->hasHeader('Authorization', 'Bearer whk-header-secret-1')
                && $request->hasHeader('X-Source', 'michicast')
                && $request->hasHeader('Content-Type', 'application/json')
                && $request->data() === [
                    'event' => 'message',
                    'title' => 'We launched',
                    'text' => 'Launch day is here.',
                    'link' => 'https://example.com/launch',
                    'image' => 'https://cdn.example.com/one.jpg',
                    'published_at' => '2026-12-03T16:00:00Z',
                ];
        });
    }

    public function test_missing_values_are_sent_as_null(): void
    {
        $payload = $this->provider()->payload(new PreparedMessage('Only text'));

        $this->assertSame([
            'event' => 'message',
            'title' => null,
            'text' => 'Only text',
            'link' => null,
            'image' => null,
            'published_at' => null,
        ], $payload);
    }

    public function test_an_empty_message_is_a_permanent_failure_without_a_request(): void
    {
        Http::fake();

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('   '));

        $this->assertSame(DeliveryFailure::Permanent, $result->failure);
        $this->assertSame('The webhook message was empty.', $result->failureReason);
        Http::assertNothingSent();
    }

    public function test_a_rate_limit_is_transient_and_honours_retry_after(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response(['message' => 'Slow down'], 429, ['Retry-After' => '30'])]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hi'));

        $this->assertSame(DeliveryFailure::Transient, $result->failure);
        $this->assertSame(30, $result->retryAfterSeconds);
        $this->assertSame('The webhook rate-limited the request (HTTP 429): Slow down', $result->failureReason);
    }

    public function test_a_server_error_is_transient_and_honours_an_http_date_retry_after(): void
    {
        $this->travelTo(now()->startOfMinute());
        Http::fake(['hooks.example.com/*' => Http::response('', 503, [
            'Retry-After' => now()->addSeconds(120)->toRfc7231String(),
        ])]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hi'));

        $this->assertSame(DeliveryFailure::Transient, $result->failure);
        $this->assertSame('The webhook returned HTTP 503.', $result->failureReason);
        $this->assertSame(120, $result->retryAfterSeconds);
    }

    public function test_another_client_error_is_permanent_with_the_status(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response(['error' => 'Missing field'], 422)]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hi'));

        $this->assertSame(DeliveryFailure::Permanent, $result->failure);
        $this->assertSame('The webhook rejected the message (HTTP 422): Missing field', $result->failureReason);
    }

    public function test_a_redirect_is_not_followed(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('', 302, ['Location' => 'http://10.0.0.5/in'])]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hi'));

        $this->assertSame(DeliveryFailure::Permanent, $result->failure);
        $this->assertStringContainsString('redirect (HTTP 302)', (string) $result->failureReason);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '10.0.0.5'));
    }

    #[DataProvider('nonPublicUrls')]
    public function test_a_non_public_url_is_refused_before_a_connection(string $url, string $reason): void
    {
        Http::fake();

        $result = $this->provider()->publish($this->definition([], $url), new PreparedMessage('Hi'));

        $this->assertSame(DeliveryFailure::Permanent, $result->failure);
        $this->assertSame('The webhook URL cannot be used: '.$reason, $result->failureReason);
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function nonPublicUrls(): array
    {
        return [
            'loopback' => ['http://127.0.0.1/hook', PublicUrl::NOT_PUBLIC],
            'private range' => ['http://192.168.1.10/hook', PublicUrl::NOT_PUBLIC],
            'metadata address' => ['http://169.254.169.254/latest', PublicUrl::NOT_PUBLIC],
            'name resolving to a private address' => ['https://internal.example.com/hook', PublicUrl::NOT_PUBLIC],
            'not http' => ['ftp://hooks.example.com/hook', PublicUrl::NOT_HTTP],
        ];
    }

    public function test_an_unresolved_host_is_transient(): void
    {
        Http::fake();

        $result = $this->provider()->publish($this->definition([], 'https://nowhere.example.com/hook'), new PreparedMessage('Hi'));

        $this->assertSame(DeliveryFailure::Transient, $result->failure);
        Http::assertNothingSent();
    }

    public function test_a_timeout_is_transient_and_never_shows_the_url_or_headers(): void
    {
        Http::fake([
            'hooks.example.com/*' => function () {
                throw new ConnectionException('cURL error 28: timed out for '.self::URL.' with Bearer whk-header-secret-1');
            },
        ]);

        $result = $this->provider()->publish(
            $this->definition(['headers' => 'Authorization: Bearer whk-header-secret-1']),
            new PreparedMessage('Hi'),
        );

        $this->assertSame(DeliveryFailure::Transient, $result->failure);
        $this->assertStringContainsString('did not answer in time', (string) $result->failureReason);
        $this->assertStringNotContainsString('whk-secret-path-token', (string) $result->failureReason);
        $this->assertStringNotContainsString('whk-header-secret-1', (string) $result->failureReason);
        $this->assertStringContainsString('[redacted]', (string) $result->failureReason);
    }

    public function test_header_values_are_remembered_for_later_redaction(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('', 200)]);

        $this->provider()->publish(
            $this->definition(['headers' => 'X-Api-Key: whk-api-key-value-987']),
            new PreparedMessage('Hi'),
        );

        $this->assertSame(
            'key [redacted]',
            $this->app->make(SecretRedactor::class)->redact('key whk-api-key-value-987'),
        );
    }

    public function test_the_connection_test_sends_a_marked_test_payload(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('', 200)]);

        $result = $this->provider()->testConnection($this->definition());

        $this->assertTrue($result->successful);
        Http::assertSent(fn (Request $request): bool => $request['event'] === 'test'
            && str_contains((string) $request['text'], '[Michicast test]'));
    }

    public function test_the_connection_test_reports_a_missing_url(): void
    {
        Http::fake();

        $result = $this->provider()->testConnection(new DestinationDefinition('webhook', [], [], 1, 9));

        $this->assertFalse($result->successful);
        $this->assertSame('The webhook destination has no URL.', $result->message);
        Http::assertNothingSent();
    }

    public function test_the_credentials_accept_only_http_urls_and_well_formed_headers(): void
    {
        $rules = $this->provider()->credentialRules();

        $this->assertFalse(validator(['webhook_url' => self::URL], $rules)->fails());
        $this->assertFalse(validator(['webhook_url' => 'http://hooks.example.com/x', 'headers' => "Authorization: Bearer a\n\nX-Key: b"], $rules)->fails());
        $this->assertTrue(validator([], $rules)->fails());
        $this->assertTrue(validator(['webhook_url' => 'ftp://hooks.example.com/x'], $rules)->fails());
        $this->assertTrue(validator(['webhook_url' => 'not a url'], $rules)->fails());
        $this->assertTrue(validator(['webhook_url' => self::URL, 'headers' => 'no colon here'], $rules)->fails());
        $this->assertTrue(validator(['webhook_url' => self::URL, 'headers' => 'Bad Name: x'], $rules)->fails());
        $this->assertTrue(validator(['webhook_url' => self::URL, 'headers' => 'Host: evil.example'], $rules)->fails());
        $this->assertTrue(validator(['webhook_url' => self::URL, 'headers' => implode("\n", array_map(fn (int $i): string => 'X-H'.$i.': v', range(1, 21)))], $rules)->fails());
    }

    public function test_headers_are_parsed_one_per_line(): void
    {
        $this->assertSame(
            ['Authorization' => 'Bearer a:b', 'X-Key' => 'v'],
            WebhookDestinationProvider::parseHeaders("Authorization: Bearer a:b\r\n\n  X-Key :v  \nbroken"),
        );
    }

    public function test_the_default_rss_mapping_fills_every_key(): void
    {
        $schemas = new ProviderSchemas;
        $definition = (new DefaultMappings)->for('rss', 'webhook');

        $this->assertNotNull($definition);

        $result = (new MappingEngine)->evaluate(
            destinationSchema: $schemas->destinationSchema('webhook'),
            definition: $definition,
            sourceData: [
                'title' => 'Hello',
                'body' => 'The body',
                'link' => 'https://example.com/post',
                'published_at' => '2026-12-03T10:00:00+00:00',
                'media' => [['type' => 'image', 'url' => 'https://cdn.example.com/p.jpg']],
            ],
            sourceSchema: $schemas->sourceSchema('rss'),
        );

        $this->assertTrue($result->isValid());
        $payload = $this->provider()->payload((new LogicalMessageAdapter)->toPreparedMessage($result->data));

        $this->assertSame([
            'event' => 'message',
            'title' => 'Hello',
            'text' => 'The body',
            'link' => 'https://example.com/post',
            'image' => 'https://cdn.example.com/p.jpg',
            'published_at' => '2026-12-03T10:00:00Z',
        ], $payload);
    }

    public function test_reddit_and_twitter_have_default_mappings(): void
    {
        $this->assertNotNull((new DefaultMappings)->for('reddit', 'webhook'));
        $this->assertNotNull((new DefaultMappings)->for('twitter', 'webhook'));
        $this->assertNotNull((new DefaultMappings)->for('web_page', 'webhook'));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function definition(array $extra = [], string $url = self::URL): DestinationDefinition
    {
        return new DestinationDefinition('webhook', [], ['webhook_url' => $url, ...$extra], 1, 9);
    }

    private function provider(): WebhookDestinationProvider
    {
        return new WebhookDestinationProvider(
            new PublicUrl(new class implements HostAddressResolver
            {
                public function addresses(string $host): array
                {
                    return match ($host) {
                        'hooks.example.com' => ['93.184.216.34'],
                        'internal.example.com' => ['10.1.2.3'],
                        default => [],
                    };
                }
            }),
            $this->app->make(SecretRedactor::class),
        );
    }
}
