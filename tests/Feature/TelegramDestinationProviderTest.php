<?php

namespace Tests\Feature;

use App\Enums\DeliveryFailure;
use App\Support\DestinationDefinition;
use App\Support\DestinationProviderRegistry;
use App\Support\PreparedMessage;
use App\Support\TelegramDestinationProvider;
use App\Support\TelegramMessageFormatter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TelegramDestinationProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_the_telegram_provider_is_registered(): void
    {
        $registry = $this->app->make(DestinationProviderRegistry::class);

        $this->assertTrue($registry->has('telegram'));
        $this->assertInstanceOf(TelegramDestinationProvider::class, $registry->get('telegram'));
        $this->assertSame('Telegram', $registry->options()['telegram']);
        $this->assertTrue($registry->capabilities('telegram')->supportsConnectionTest);
    }

    public function test_a_message_publishes_and_returns_the_telegram_message_id(): void
    {
        Http::fake([
            'api.telegram.org/bot*/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 42, 'text' => 'Hello'],
            ], 200),
        ]);

        $result = $this->provider()->publish(
            $this->definition(),
            new PreparedMessage('Hello world', 'https://example.com/posts/1'),
        );

        $this->assertTrue($result->successful);
        $this->assertSame('42', $result->externalReference);

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return str_contains($request->url(), '/botsecret-bot-token/sendMessage')
                && $data['chat_id'] === '@pocketnews'
                && $data['parse_mode'] === 'HTML'
                && str_contains($data['text'], 'Hello world')
                && str_contains($data['text'], 'https://example.com/posts/1');
        });
    }

    public function test_a_message_with_an_image_is_sent_as_a_photo_with_a_caption(): void
    {
        Http::fake([
            'api.telegram.org/bot*/sendPhoto' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 77],
            ], 200),
        ]);

        $result = $this->provider()->publish(
            $this->definition(),
            new PreparedMessage('Launch day', 'https://example.com/launch', [
                ['type' => 'video', 'url' => 'https://cdn.example.com/clip.mp4'],
                ['type' => 'image', 'url' => 'https://cdn.example.com/one.jpg'],
                ['type' => 'image', 'url' => 'https://cdn.example.com/two.jpg'],
            ]),
        );

        $this->assertTrue($result->successful);
        $this->assertSame('77', $result->externalReference);

        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return str_contains($request->url(), '/botsecret-bot-token/sendPhoto')
                && $data['chat_id'] === '@pocketnews'
                && $data['photo'] === 'https://cdn.example.com/one.jpg'
                && $data['parse_mode'] === 'HTML'
                && str_contains($data['caption'], 'Launch day')
                && str_contains($data['caption'], 'https://example.com/launch')
                && ! array_key_exists('text', $data);
        });
    }

    public function test_a_message_without_an_image_is_sent_as_text(): void
    {
        Http::fake([
            'api.telegram.org/bot*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 5]], 200),
        ]);

        $result = $this->provider()->publish(
            $this->definition(),
            new PreparedMessage('Launch day', null, [
                ['type' => 'video', 'url' => 'https://cdn.example.com/clip.mp4'],
            ]),
        );

        $this->assertTrue($result->successful);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/sendPhoto'));
    }

    public function test_text_longer_than_a_caption_is_sent_as_a_plain_message(): void
    {
        Http::fake([
            'api.telegram.org/bot*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 6]], 200),
        ]);

        $body = str_repeat('a', TelegramDestinationProvider::MAX_CAPTION_LENGTH + 1);

        $result = $this->provider()->publish(
            $this->definition(),
            new PreparedMessage($body, null, [['type' => 'image', 'url' => 'https://cdn.example.com/one.jpg']]),
        );

        $this->assertTrue($result->successful);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/sendMessage')
            && $request->data()['text'] === $body);
    }

    public function test_a_caption_at_the_limit_still_goes_with_the_photo(): void
    {
        Http::fake([
            'api.telegram.org/bot*/sendPhoto' => Http::response(['ok' => true, 'result' => ['message_id' => 8]], 200),
        ]);

        $body = str_repeat('a', TelegramDestinationProvider::MAX_CAPTION_LENGTH);

        $result = $this->provider()->publish(
            $this->definition(),
            new PreparedMessage($body, null, [['type' => 'image', 'url' => 'https://cdn.example.com/one.jpg']]),
        );

        $this->assertTrue($result->successful);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/sendPhoto')
            && $request->data()['caption'] === $body);
    }

    public function test_a_rejected_image_falls_back_to_the_text(): void
    {
        Http::fake([
            'api.telegram.org/bot*/sendPhoto' => Http::response([
                'ok' => false,
                'error_code' => 400,
                'description' => 'Bad Request: wrong file identifier/HTTP URL specified',
            ], 400),
            'api.telegram.org/bot*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 9]], 200),
        ]);

        $result = $this->provider()->publish(
            $this->definition(),
            new PreparedMessage('Launch day', 'https://example.com/launch', [
                ['type' => 'image', 'url' => 'https://cdn.example.com/missing.jpg'],
            ]),
        );

        $this->assertTrue($result->successful);
        $this->assertSame('9', $result->externalReference);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains($request->data()['text'], 'Launch day'));
    }

    public function test_a_photo_that_cannot_reach_telegram_is_retried_later_not_sent_as_text(): void
    {
        Http::fake([
            'api.telegram.org/bot*/sendPhoto' => Http::response([
                'ok' => false,
                'error_code' => 429,
                'description' => 'Too Many Requests: retry after 7',
                'parameters' => ['retry_after' => 7],
            ], 429),
        ]);

        $result = $this->provider()->publish(
            $this->definition(),
            new PreparedMessage('Launch day', null, [['type' => 'image', 'url' => 'https://cdn.example.com/one.jpg']]),
        );

        $this->assertFalse($result->successful);
        $this->assertSame(DeliveryFailure::Transient, $result->failure);
        $this->assertSame(7, $result->retryAfterSeconds);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/sendMessage'));
    }

    public function test_images_can_be_turned_off_for_a_destination(): void
    {
        Http::fake([
            'api.telegram.org/bot*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 10]], 200),
        ]);

        $result = $this->provider()->publish(
            $this->definition(['chat_id' => '@pocketnews', 'send_images' => TelegramDestinationProvider::SEND_IMAGES_OFF]),
            new PreparedMessage('Launch day', null, [['type' => 'image', 'url' => 'https://cdn.example.com/one.jpg']]),
        );

        $this->assertTrue($result->successful);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/sendPhoto'));
    }

    public function test_the_images_setting_accepts_only_on_or_off(): void
    {
        $rules = $this->provider()->configurationRules();

        $this->assertFalse(validator(['chat_id' => '@a', 'send_images' => 'on'], $rules)->fails());
        $this->assertFalse(validator(['chat_id' => '@a', 'send_images' => 'off'], $rules)->fails());
        $this->assertFalse(validator(['chat_id' => '@a'], $rules)->fails());
        $this->assertTrue(validator(['chat_id' => '@a', 'send_images' => 'sometimes'], $rules)->fails());
    }

    public function test_html_special_characters_are_escaped(): void
    {
        $formatted = (new TelegramMessageFormatter)->format(
            new PreparedMessage('A <B> & C'),
            TelegramMessageFormatter::PARSE_MODE_HTML,
        );

        $this->assertSame('A &lt;B&gt; &amp; C', $formatted['text']);
        $this->assertSame('HTML', $formatted['parse_mode']);
    }

    public function test_markdown_v2_reserved_characters_are_escaped(): void
    {
        $formatted = (new TelegramMessageFormatter)->format(
            new PreparedMessage('Hello_world and 2 * 3'),
            TelegramMessageFormatter::PARSE_MODE_MARKDOWN_V2,
        );

        $this->assertSame('Hello\\_world and 2 \\* 3', $formatted['text']);
        $this->assertSame('MarkdownV2', $formatted['parse_mode']);
    }

    public function test_markdown_v2_preserves_bold_and_normalizes_commonmark(): void
    {
        $formatter = new TelegramMessageFormatter;

        $single = $formatter->format(
            new PreparedMessage('*Hello_world*'),
            TelegramMessageFormatter::PARSE_MODE_MARKDOWN_V2,
        );
        $this->assertSame('*Hello\\_world*', $single['text']);

        $double = $formatter->format(
            new PreparedMessage('**Hello_world**'),
            TelegramMessageFormatter::PARSE_MODE_MARKDOWN_V2,
        );
        $this->assertSame('*Hello\\_world*', $double['text']);

        $mixed = $formatter->format(
            new PreparedMessage('See **title** and plain_text'),
            TelegramMessageFormatter::PARSE_MODE_MARKDOWN_V2,
        );
        $this->assertSame('See *title* and plain\\_text', $mixed['text']);
    }

    public function test_over_long_content_is_truncated_to_telegram_limit(): void
    {
        $formatter = new TelegramMessageFormatter;
        $body = str_repeat('a', TelegramMessageFormatter::MAX_LENGTH + 50);
        $formatted = $formatter->format(new PreparedMessage($body), TelegramMessageFormatter::PARSE_MODE_HTML);

        $this->assertSame(TelegramMessageFormatter::MAX_LENGTH, mb_strlen($formatted['text']));
        $this->assertTrue(str_ends_with($formatted['text'], '…'));
    }

    public function test_html_truncation_does_not_leave_a_broken_entity(): void
    {
        $formatter = new TelegramMessageFormatter;
        // Fill almost to the limit, then end with an ampersand that would start an entity.
        $body = str_repeat('a', TelegramMessageFormatter::MAX_LENGTH - 2).'&';
        $escaped = $formatter->escapeHtml($body);
        $truncated = $formatter->truncate($escaped, TelegramMessageFormatter::PARSE_MODE_HTML);

        $this->assertLessThanOrEqual(TelegramMessageFormatter::MAX_LENGTH, mb_strlen($truncated));
        $this->assertDoesNotMatchRegularExpression('/&[^;]*$/', $truncated);
    }

    public function test_long_text_is_still_cut_to_one_message_by_default(): void
    {
        Http::fake([
            'api.telegram.org/bot*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200),
        ]);

        $result = $this->provider()->publish(
            $this->definition(),
            new PreparedMessage(str_repeat('word ', 2000)),
        );

        $this->assertTrue($result->successful);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => mb_strlen($request->data()['text']) === TelegramMessageFormatter::MAX_LENGTH);
    }

    public function test_split_mode_sends_the_full_text_in_order_as_several_messages(): void
    {
        Http::fake([
            'api.telegram.org/bot*/sendMessage' => Http::sequence()
                ->push(['ok' => true, 'result' => ['message_id' => 101]], 200)
                ->push(['ok' => true, 'result' => ['message_id' => 102]], 200)
                ->push(['ok' => true, 'result' => ['message_id' => 103]], 200),
        ]);

        $paragraphs = [];

        for ($i = 1; $i <= 30; $i++) {
            $paragraphs[] = 'Paragraph '.$i.' '.str_repeat('lorem ipsum ', 25);
        }

        $body = implode("\n\n", $paragraphs);

        $result = $this->provider()->publish(
            $this->definition(['chat_id' => '@pocketnews', 'long_messages' => TelegramDestinationProvider::LONG_MESSAGES_SPLIT]),
            new PreparedMessage($body, 'https://example.com/posts/1'),
        );

        $this->assertTrue($result->successful);
        $this->assertSame('101', $result->externalReference);

        $sent = Http::recorded()->map(fn (array $pair): string => $pair[0]->data()['text'])->all();

        $this->assertCount(3, $sent);

        foreach ($sent as $text) {
            $this->assertLessThanOrEqual(TelegramMessageFormatter::MAX_LENGTH, mb_strlen($text));
        }

        $this->assertStringStartsWith('Paragraph 1 ', $sent[0]);
        $this->assertStringEndsWith('https://example.com/posts/1', $sent[2]);
        $this->assertSame(
            preg_replace('/\s+/', '', $body.'https://example.com/posts/1'),
            preg_replace('/\s+/', '', implode('', $sent)),
        );
    }

    public function test_split_mode_keeps_markdown_v2_formatting_balanced_across_parts(): void
    {
        $formatter = new TelegramMessageFormatter;
        $body = 'Intro. *'.trim(str_repeat('bold words ', 700)).'* outro.';

        $formatted = $formatter->formatParts(new PreparedMessage($body), TelegramMessageFormatter::PARSE_MODE_MARKDOWN_V2, true);

        $this->assertCount(2, $formatted['parts']);
        $this->assertStringStartsWith('Intro\\. *bold words', $formatted['parts'][0]);
        $this->assertStringEndsWith('*', $formatted['parts'][0]);
        $this->assertStringStartsWith('*', $formatted['parts'][1]);
        $this->assertStringEndsWith('* outro\\.', $formatted['parts'][1]);

        foreach ($formatted['parts'] as $part) {
            $this->assertLessThanOrEqual(TelegramMessageFormatter::MAX_LENGTH, mb_strlen($part));
            $this->assertSame(0, substr_count($part, '*') % 2);
        }
    }

    public function test_split_mode_never_breaks_an_escape_or_an_html_entity(): void
    {
        $formatter = new TelegramMessageFormatter;

        $html = $formatter->formatParts(new PreparedMessage(str_repeat('&', 3000)), TelegramMessageFormatter::PARSE_MODE_HTML, true);

        $this->assertGreaterThan(1, count($html['parts']));

        foreach ($html['parts'] as $part) {
            $this->assertLessThanOrEqual(TelegramMessageFormatter::MAX_LENGTH, mb_strlen($part));
            $this->assertMatchesRegularExpression('/^(&amp;)+$/', $part);
        }

        $markdown = $formatter->formatParts(new PreparedMessage(str_repeat('.', 5000)), TelegramMessageFormatter::PARSE_MODE_MARKDOWN_V2, true);

        $this->assertGreaterThan(1, count($markdown['parts']));

        foreach ($markdown['parts'] as $part) {
            $this->assertLessThanOrEqual(TelegramMessageFormatter::MAX_LENGTH, mb_strlen($part));
            $this->assertMatchesRegularExpression('/^(\\\\\.)+$/', $part);
        }

        $this->assertSame(5000, array_sum(array_map(fn (string $part): int => substr_count($part, '.'), $markdown['parts'])));
    }

    public function test_a_short_message_in_split_mode_is_one_message(): void
    {
        $formatter = new TelegramMessageFormatter;

        $formatted = $formatter->formatParts(new PreparedMessage('See *title*'), TelegramMessageFormatter::PARSE_MODE_MARKDOWN_V2, true);

        $this->assertSame(['See *title*'], $formatted['parts']);
    }

    public function test_a_later_part_failing_is_not_retried_and_says_how_far_it_got(): void
    {
        Http::fake([
            'api.telegram.org/bot*/sendMessage' => Http::sequence()
                ->push(['ok' => true, 'result' => ['message_id' => 7]], 200)
                ->whenEmpty(Http::response(['ok' => false, 'description' => 'Bad Request: chat not found'], 400)),
        ]);

        $result = $this->provider()->publish(
            $this->definition(['chat_id' => '@pocketnews', 'long_messages' => TelegramDestinationProvider::LONG_MESSAGES_SPLIT]),
            new PreparedMessage(str_repeat('word ', 2000)),
        );

        $this->assertFalse($result->successful);
        $this->assertSame(DeliveryFailure::Permanent, $result->failure);
        $this->assertStringContainsString('Sent 1 of 3 parts', (string) $result->failureReason);
        $this->assertStringContainsString('chat not found', (string) $result->failureReason);
    }

    public function test_link_previews_are_on_by_default_and_can_be_turned_off(): void
    {
        Http::fake([
            'api.telegram.org/bot*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200),
        ]);

        $this->provider()->publish($this->definition(), new PreparedMessage('Read https://example.com'));
        $this->provider()->publish(
            $this->definition(['chat_id' => '@pocketnews', 'link_previews' => TelegramDestinationProvider::LINK_PREVIEWS_OFF]),
            new PreparedMessage('Read https://example.com'),
        );

        $sent = Http::recorded()->map(fn (array $pair): array => $pair[0]->data())->all();

        $this->assertSame(['is_disabled' => false], $sent[0]['link_preview_options']);
        $this->assertSame(['is_disabled' => true], $sent[1]['link_preview_options']);
        $this->assertArrayNotHasKey('disable_web_page_preview', $sent[0]);
    }

    public function test_the_long_message_and_link_preview_settings_accept_only_their_options(): void
    {
        $rules = $this->provider()->configurationRules();

        $this->assertFalse(validator(['chat_id' => '@a', 'long_messages' => 'truncate', 'link_previews' => 'on'], $rules)->fails());
        $this->assertFalse(validator(['chat_id' => '@a', 'long_messages' => 'split', 'link_previews' => 'off'], $rules)->fails());
        $this->assertFalse(validator(['chat_id' => '@a'], $rules)->fails());
        $this->assertTrue(validator(['chat_id' => '@a', 'long_messages' => 'sometimes'], $rules)->fails());
        $this->assertTrue(validator(['chat_id' => '@a', 'link_previews' => 'maybe'], $rules)->fails());
    }

    public function test_a_bad_chat_id_is_a_permanent_failure(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => false,
                'error_code' => 400,
                'description' => 'Bad Request: chat not found',
            ], 400),
        ]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hello'));

        $this->assertFalse($result->successful);
        $this->assertSame(DeliveryFailure::Permanent, $result->failure);
        $this->assertSame('Bad Request: chat not found', $result->failureReason);
        $this->assertFalse($result->isRetryable());
    }

    public function test_a_timeout_is_a_transient_failure(): void
    {
        Http::fake([
            'api.telegram.org/*' => function () {
                throw new ConnectionException('cURL error 28: Operation timed out');
            },
        ]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hello'));

        $this->assertFalse($result->successful);
        $this->assertSame(DeliveryFailure::Transient, $result->failure);
        $this->assertTrue($result->isRetryable());
        $this->assertStringContainsString('did not answer in time', (string) $result->failureReason);
    }

    public function test_a_rate_limit_is_transient_and_carries_retry_after(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => false,
                'error_code' => 429,
                'description' => 'Too Many Requests: retry after 12',
                'parameters' => ['retry_after' => 12],
            ], 429),
        ]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hello'));

        $this->assertFalse($result->successful);
        $this->assertSame(DeliveryFailure::Transient, $result->failure);
        $this->assertTrue($result->isRetryable());
        $this->assertSame(12, $result->retryAfterSeconds);
    }

    public function test_the_connection_test_sends_a_marked_test_message(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 7],
            ], 200),
        ]);

        $result = $this->provider()->testConnection($this->definition());

        $this->assertTrue($result->successful);
        $this->assertSame('Sent a test message to Telegram (message 7).', $result->message);

        Http::assertSent(function ($request): bool {
            return str_contains($request->data()['text'] ?? '', '[Michicast test]');
        });
    }

    public function test_the_bot_token_never_appears_in_failure_reasons(): void
    {
        $token = '123456:ABC-DEF_secret-token';

        Http::fake([
            'api.telegram.org/*' => function () use ($token) {
                throw new ConnectionException('Failed to connect to https://api.telegram.org/bot'.$token.'/sendMessage');
            },
        ]);

        $result = $this->provider()->publish(
            $this->definition(credentials: ['bot_token' => $token]),
            new PreparedMessage('Hello'),
        );

        $this->assertFalse($result->successful);
        $this->assertStringNotContainsString($token, (string) $result->failureReason);
        $this->assertStringContainsString('[redacted]', (string) $result->failureReason);
    }

    public function test_a_blocked_bot_is_a_permanent_failure(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => false,
                'error_code' => 403,
                'description' => 'Forbidden: bot was blocked by the user',
            ], 403),
        ]);

        $result = $this->provider()->publish($this->definition(), new PreparedMessage('Hello'));

        $this->assertSame(DeliveryFailure::Permanent, $result->failure);
        $this->assertFalse($result->isRetryable());
    }

    #[DataProvider('parseModeDefaults')]
    public function test_parse_mode_defaults_to_html_when_unset(?string $configured, string $expected): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 1],
            ], 200),
        ]);

        $config = ['chat_id' => '@pocketnews'];

        if ($configured !== null) {
            $config['parse_mode'] = $configured;
        }

        $this->provider()->publish($this->definition($config), new PreparedMessage('Hi'));

        Http::assertSent(fn ($request): bool => ($request->data()['parse_mode'] ?? null) === $expected);
    }

    /**
     * @return array<string, array{0: string|null, 1: string}>
     */
    public static function parseModeDefaults(): array
    {
        return [
            'unset' => [null, 'HTML'],
            'html' => ['HTML', 'HTML'],
            'markdown v2' => ['MarkdownV2', 'MarkdownV2'],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $credentials
     */
    private function definition(
        array $config = ['chat_id' => '@pocketnews', 'parse_mode' => 'HTML'],
        array $credentials = ['bot_token' => 'secret-bot-token'],
    ): DestinationDefinition {
        return new DestinationDefinition('telegram', $config, $credentials, 1, 9);
    }

    private function provider(): TelegramDestinationProvider
    {
        return $this->app->make(TelegramDestinationProvider::class);
    }
}
