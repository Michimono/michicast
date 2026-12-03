<?php

namespace Tests\Feature;

use App\Enums\DeliveryFailure;
use App\Support\DestinationDefinition;
use App\Support\DestinationProviderRegistry;
use App\Support\DestinationTypePresentation;
use App\Support\DiscordDestinationProvider;
use App\Support\Mapping\DefaultMappings;
use App\Support\Mapping\LogicalMessageAdapter;
use App\Support\Mapping\MappingEngine;
use App\Support\Mapping\ProviderSchemas;
use App\Support\PreparedMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DiscordDestinationProviderTest extends TestCase
{
    private const WEBHOOK = 'https://discord.com/api/webhooks/123456789012345678/AbCdEf_secret-webhook-token-0123456789';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_the_discord_provider_is_registered(): void
    {
        $registry = $this->app->make(DestinationProviderRegistry::class);

        $this->assertTrue($registry->has('discord'));
        $this->assertInstanceOf(DiscordDestinationProvider::class, $registry->get('discord'));
        $this->assertSame('Discord', $registry->options()['discord']);
        $this->assertTrue($registry->capabilities('discord')->supportsConnectionTest);
        $this->assertSame(['image'], $registry->mediaSupport('discord')->types);
        $this->assertSame(2000, $registry->capabilities('discord')->maxTextLength);
        $this->assertSame('DC', DestinationTypePresentation::for('discord', 'Discord')['icon']);
    }

    public function test_a_message_posts_text_and_a_card_and_returns_the_message_id(): void
    {
        Http::fake([
            'discord.com/api/webhooks/*' => Http::response(['id' => '1180000000000000001'], 200),
        ]);

        $result = $this->provider()->publish(
            $this->definition(['username' => 'News bot']),
            new PreparedMessage('Launch day is here.', 'https://example.com/launch', [
                ['type' => 'video', 'url' => 'https://cdn.example.com/clip.mp4'],
                ['type' => 'image', 'url' => 'https://cdn.example.com/one.jpg'],
            ], [
                'title' => 'We launched',
                'timestamp' => '2026-12-03T17:00:00+01:00',
            ]),
        );

        $this->assertTrue($result->successful);
        $this->assertSame('1180000000000000001', $result->externalReference);

        Http::assertSent(function (Request $request): bool {
            $data = $request->data();

            return $request->method() === 'POST'
                && str_starts_with($request->url(), self::WEBHOOK.'?')
                && str_contains($request->url(), 'wait=true')
                && $data['content'] === 'Launch day is here.'
                && $data['username'] === 'News bot'
                && $data['allowed_mentions'] === ['parse' => []]
                && $data['embeds'] === [[
                    'title' => 'We launched',
                    'url' => 'https://example.com/launch',
                    'image' => ['url' => 'https://cdn.example.com/one.jpg'],
                    'timestamp' => '2026-12-03T16:00:00Z',
                ]];
        });
    }

    public function test_without_a_title_or_image_the_link_follows_the_text(): void
    {
        Http::fake(['discord.com/*' => Http::response(['id' => '1'], 200)]);

        $this->provider()->publish($this->definition(), new PreparedMessage('Short post', 'https://x.com/a/status/1'));

        Http::assertSent(fn (Request $request): bool => $request->data()['content'] === "Short post\n\nhttps://x.com/a/status/1"
            && ! array_key_exists('embeds', $request->data())
            && ! array_key_exists('username', $request->data()));
    }

    public function test_a_link_already_in_the_text_is_not_repeated(): void
    {
        Http::fake(['discord.com/*' => Http::response(['id' => '1'], 200)]);

        $this->provider()->publish($this->definition(), new PreparedMessage('Read https://example.com/a now', 'https://example.com/a'));

        Http::assertSent(fn (Request $request): bool => $request->data()['content'] === 'Read https://example.com/a now');
    }

    public function test_text_only_layout_sends_no_card(): void
    {
        Http::fake(['discord.com/*' => Http::response(['id' => '1'], 200)]);

        $this->provider()->publish(
            $this->definition(['layout' => DiscordDestinationProvider::LAYOUT_TEXT]),
            new PreparedMessage('Body', 'https://example.com/a', [['type' => 'image', 'url' => 'https://cdn.example.com/one.jpg']], ['title' => 'Title']),
        );

        Http::assertSent(fn (Request $request): bool => ! array_key_exists('embeds', $request->data())
            && $request->data()['content'] === "Body\n\nhttps://example.com/a");
    }

    public function test_an_image_alone_makes_a_card_and_an_empty_text_is_allowed(): void
    {
        Http::fake(['discord.com/*' => Http::response(['id' => '1'], 200)]);

        $result = $this->provider()->publish(
            $this->definition(),
            new PreparedMessage('', null, [['type' => 'image', 'url' => 'https://cdn.example.com/one.jpg']], ['timestamp' => 'not a date']),
        );

        $this->assertTrue($result->successful);
        Http::assertSent(fn (Request $request): bool => $request->data()['content'] === ''
            && $request->data()['embeds'] === [['image' => ['url' => 'https://cdn.example.com/one.jpg']]]);
    }

    public function test_an_empty_message_is_a_permanent_failure_without_a_request(): void
    {
        Http::fake();

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('   '));

        $this->assertSame(DeliveryFailure::Permanent, $result->failure);
        $this->assertSame('The Discord message was empty.', $result->failureReason);
        Http::assertNothingSent();
    }

    public function test_content_is_cut_to_discords_limit_keeping_the_link(): void
    {
        Http::fake(['discord.com/*' => Http::response(['id' => '1'], 200)]);

        $this->provider()->publish($this->definition(), new PreparedMessage(str_repeat('a', 2500), 'https://example.com/long'));

        Http::assertSent(function (Request $request): bool {
            $content = $request->data()['content'];

            return mb_strlen($content) === 2000
                && str_ends_with($content, "…\n\nhttps://example.com/long");
        });
    }

    public function test_a_long_title_is_cut_to_discords_limit(): void
    {
        Http::fake(['discord.com/*' => Http::response(['id' => '1'], 200)]);

        $this->provider()->publish($this->definition(), new PreparedMessage('Body', null, [], ['title' => str_repeat('t', 300)]));

        Http::assertSent(fn (Request $request): bool => mb_strlen($request->data()['embeds'][0]['title']) === 256);
    }

    public function test_a_rate_limit_is_transient_and_carries_discords_retry_after(): void
    {
        Http::fake([
            'discord.com/*' => Http::response(['message' => 'You are being rate limited.', 'retry_after' => 3.2, 'global' => false], 429),
        ]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hello'));

        $this->assertSame(DeliveryFailure::Transient, $result->failure);
        $this->assertTrue($result->isRetryable());
        $this->assertSame(4, $result->retryAfterSeconds);
        $this->assertSame('You are being rate limited.', $result->failureReason);
        Http::assertSentCount(1);
    }

    public function test_a_rate_limit_without_a_body_uses_the_retry_after_header(): void
    {
        Http::fake(['discord.com/*' => Http::response('', 429, ['Retry-After' => '7'])]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hello'));

        $this->assertSame(7, $result->retryAfterSeconds);
        $this->assertSame('Discord rate-limited the webhook.', $result->failureReason);
    }

    public function test_a_deleted_webhook_is_a_permanent_failure_with_a_clear_message(): void
    {
        Http::fake(['discord.com/*' => Http::response(['message' => 'Unknown Webhook', 'code' => 10015], 404)]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hello'));

        $this->assertSame(DeliveryFailure::Permanent, $result->failure);
        $this->assertFalse($result->isRetryable());
        $this->assertStringContainsString('did not accept the webhook URL (HTTP 404)', (string) $result->failureReason);
        $this->assertStringContainsString('Integrations', (string) $result->failureReason);
        Http::assertSentCount(1);
    }

    public function test_a_rejected_message_is_a_permanent_failure_with_discords_reason(): void
    {
        Http::fake(['discord.com/*' => Http::response(['message' => 'Invalid Form Body', 'code' => 50035], 400)]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hello'));

        $this->assertSame(DeliveryFailure::Permanent, $result->failure);
        $this->assertSame('Discord rejected the message (HTTP 400): Invalid Form Body', $result->failureReason);
    }

    public function test_a_server_error_is_transient(): void
    {
        Http::fake(['discord.com/*' => Http::response('', 502)]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hello'));

        $this->assertSame(DeliveryFailure::Transient, $result->failure);
        $this->assertSame('Discord returned HTTP 502.', $result->failureReason);
    }

    public function test_a_timeout_is_transient_and_never_shows_the_webhook_url(): void
    {
        Http::fake([
            'discord.com/*' => function () {
                throw new ConnectionException('cURL error 28: Operation timed out for '.self::WEBHOOK.'?wait=true');
            },
        ]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hello'));

        $this->assertSame(DeliveryFailure::Transient, $result->failure);
        $this->assertStringContainsString('did not answer in time', (string) $result->failureReason);
        $this->assertStringNotContainsString('secret-webhook-token', (string) $result->failureReason);
        $this->assertStringContainsString('[redacted]', (string) $result->failureReason);
    }

    public function test_the_connection_test_posts_a_marked_test_message(): void
    {
        Http::fake(['discord.com/*' => Http::response(['id' => '55'], 200)]);

        $result = $this->provider()->testConnection($this->definition());

        $this->assertTrue($result->successful);
        $this->assertSame('Sent a test message to Discord (message 55).', $result->message);
        Http::assertSent(fn (Request $request): bool => str_contains($request->data()['content'], '[Michicast test]'));
    }

    public function test_the_connection_test_reports_a_missing_webhook(): void
    {
        Http::fake();

        $result = $this->provider()->testConnection($this->definition(credentials: []));

        $this->assertFalse($result->successful);
        $this->assertSame('The Discord destination has no webhook URL.', $result->message);
        Http::assertNothingSent();
    }

    public function test_only_discord_webhook_urls_are_accepted(): void
    {
        $rules = $this->provider()->credentialRules();

        foreach ([
            self::WEBHOOK,
            'https://discordapp.com/api/webhooks/123456789012345678/token_value',
            'https://canary.discord.com/api/v10/webhooks/123456789012345678/token-value/',
        ] as $url) {
            $this->assertFalse(validator(['webhook_url' => $url], $rules)->fails(), $url);
        }

        foreach ([
            '',
            'http://discord.com/api/webhooks/123/abc',
            'https://example.com/api/webhooks/123/abc',
            'https://discord.com/api/webhooks/abc/def',
            'https://discord.com.evil.test/api/webhooks/123/abc',
        ] as $url) {
            $this->assertTrue(validator(['webhook_url' => $url], $rules)->fails(), $url);
        }
    }

    public function test_the_settings_accept_only_their_options(): void
    {
        $rules = $this->provider()->configurationRules();

        $this->assertFalse(validator([], $rules)->fails());
        $this->assertFalse(validator(['username' => 'News', 'layout' => 'card'], $rules)->fails());
        $this->assertFalse(validator(['layout' => 'text'], $rules)->fails());
        $this->assertTrue(validator(['layout' => 'fancy'], $rules)->fails());
        $this->assertTrue(validator(['username' => str_repeat('n', 81)], $rules)->fails());
    }

    public function test_the_default_rss_mapping_fills_the_text_and_the_card(): void
    {
        $schemas = new ProviderSchemas;
        $definition = (new DefaultMappings)->for('rss', 'discord');

        $this->assertNotNull($definition);

        $result = (new MappingEngine)->evaluate(
            destinationSchema: $schemas->destinationSchema('discord'),
            definition: $definition,
            sourceData: [
                'title' => 'Hello Discord',
                'body' => 'The body',
                'link' => 'https://example.com/post',
                'published_at' => '2026-12-03T10:00:00+00:00',
                'media' => [['type' => 'image', 'url' => 'https://cdn.example.com/p.jpg']],
            ],
            sourceSchema: $schemas->sourceSchema('rss'),
        );

        $this->assertTrue($result->isValid());
        $message = (new LogicalMessageAdapter)->toPreparedMessage($result->data);
        $payload = $this->provider()->payload($this->definition(), $message);

        $this->assertSame('The body', $payload['content']);
        $this->assertSame('Hello Discord', $payload['embeds'][0]['title']);
        $this->assertSame('https://example.com/post', $payload['embeds'][0]['url']);
        $this->assertSame('https://cdn.example.com/p.jpg', $payload['embeds'][0]['image']['url']);
        $this->assertSame('2026-12-03T10:00:00Z', $payload['embeds'][0]['timestamp']);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $credentials
     */
    private function definition(array $config = [], array $credentials = ['webhook_url' => self::WEBHOOK]): DestinationDefinition
    {
        return new DestinationDefinition('discord', $config, $credentials, 1, 9);
    }

    private function provider(): DiscordDestinationProvider
    {
        return $this->app->make(DiscordDestinationProvider::class);
    }
}
