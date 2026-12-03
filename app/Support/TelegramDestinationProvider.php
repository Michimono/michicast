<?php

namespace App\Support;

use App\Enums\ConfigurationFieldType;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Publishes a prepared message to a Telegram chat through the Bot API.
 */
class TelegramDestinationProvider implements DestinationProvider
{
    private const TIMEOUT_SECONDS = 10;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const RETRY_TIMES = 2;

    private const RETRY_SLEEP_MS = 200;

    private const API_BASE = 'https://api.telegram.org';

    /**
     * The longest photo caption Telegram accepts.
     */
    public const MAX_CAPTION_LENGTH = 1024;

    public const SEND_IMAGES_ON = 'on';

    public const SEND_IMAGES_OFF = 'off';

    public const LONG_MESSAGES_TRUNCATE = 'truncate';

    public const LONG_MESSAGES_SPLIT = 'split';

    public const LINK_PREVIEWS_ON = 'on';

    public const LINK_PREVIEWS_OFF = 'off';

    public function __construct(
        private TelegramMessageFormatter $formatter = new TelegramMessageFormatter,
        private SecretRedactor $secrets = new SecretRedactor,
    ) {}

    public function type(): string
    {
        return 'telegram';
    }

    public function label(): string
    {
        return 'Telegram';
    }

    /**
     * @return array<string, mixed>
     */
    public function configurationRules(): array
    {
        return [
            'chat_id' => ['required', 'string', 'max:255'],
            'parse_mode' => ['nullable', 'string', Rule::in([
                TelegramMessageFormatter::PARSE_MODE_HTML,
                TelegramMessageFormatter::PARSE_MODE_MARKDOWN_V2,
            ])],
            'send_images' => ['nullable', 'string', Rule::in([
                self::SEND_IMAGES_ON,
                self::SEND_IMAGES_OFF,
            ])],
            'long_messages' => ['nullable', 'string', Rule::in([
                self::LONG_MESSAGES_TRUNCATE,
                self::LONG_MESSAGES_SPLIT,
            ])],
            'link_previews' => ['nullable', 'string', Rule::in([
                self::LINK_PREVIEWS_ON,
                self::LINK_PREVIEWS_OFF,
            ])],
        ];
    }

    /**
     * @return list<ConfigurationField>
     */
    public function configurationFields(): array
    {
        return [
            new ConfigurationField(
                name: 'chat_id',
                label: 'Chat ID',
                placeholder: '@mychannel',
                required: true,
                type: ConfigurationFieldType::Text,
                hint: 'A numeric chat id or a channel username such as @mychannel.',
            ),
            new ConfigurationField(
                name: 'parse_mode',
                label: 'Parse mode',
                optional: true,
                type: ConfigurationFieldType::Select,
                hint: 'HTML uses tags like <b>bold</b>. Markdown V2 uses *bold* and _italic_ (single markers, not **). Special characters in content are escaped; formatting markers you type are kept.',
                options: [
                    TelegramMessageFormatter::PARSE_MODE_HTML => 'HTML',
                    TelegramMessageFormatter::PARSE_MODE_MARKDOWN_V2 => 'Markdown V2',
                ],
            ),
            new ConfigurationField(
                name: 'send_images',
                label: 'Images',
                optional: true,
                type: ConfigurationFieldType::Select,
                hint: 'Sends the first image as a photo with the text as its caption. Text longer than 1024 characters, or an image Telegram cannot load, is sent as a plain message instead.',
                options: [
                    self::SEND_IMAGES_ON => 'Send the image with the message',
                    self::SEND_IMAGES_OFF => 'Text only',
                ],
            ),
            new ConfigurationField(
                name: 'long_messages',
                label: 'Long messages',
                optional: true,
                type: ConfigurationFieldType::Select,
                hint: 'Telegram allows 4096 characters per message. Longer text is cut to fit, or sent in full as several messages in a row.',
                options: [
                    self::LONG_MESSAGES_TRUNCATE => 'Cut to one message',
                    self::LONG_MESSAGES_SPLIT => 'Split into several messages',
                ],
            ),
            new ConfigurationField(
                name: 'link_previews',
                label: 'Link previews',
                optional: true,
                type: ConfigurationFieldType::Select,
                hint: 'Whether Telegram shows a preview card for the first link in a text message.',
                options: [
                    self::LINK_PREVIEWS_ON => 'Show link previews',
                    self::LINK_PREVIEWS_OFF => 'No link previews',
                ],
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function credentialRules(): array
    {
        return [
            'bot_token' => ['required', 'string'],
        ];
    }

    /**
     * @return list<ConfigurationField>
     */
    public function credentialFields(): array
    {
        return [
            new ConfigurationField(
                name: 'bot_token',
                label: 'Bot token',
                placeholder: '123456:ABC-DEF1234ghIkl',
                required: true,
                type: ConfigurationFieldType::Password,
                hint: 'From BotFather.',
            ),
        ];
    }

    public function capabilities(): DestinationProviderCapabilities
    {
        return new DestinationProviderCapabilities(
            supportsConnectionTest: true,
            // One picture per message, sent as a photo with the text as its caption.
            media: DestinationMediaSupport::of([MediaList::TYPE_IMAGE], 1),
            maxTextLength: TelegramMessageFormatter::MAX_LENGTH,
        );
    }

    public function testConnection(DestinationDefinition $destination): ConnectionTestResult
    {
        $token = $this->token($destination);

        if ($token === null) {
            return ConnectionTestResult::failure('The Telegram destination has no bot token.');
        }

        $chatId = $this->chatId($destination);

        if ($chatId === null) {
            return ConnectionTestResult::failure('The Telegram destination has no chat id.');
        }

        $result = $this->publish($destination, new PreparedMessage(
            '[Michicast test] Connection check — you can delete this message.',
        ));

        if ($result->successful) {
            return ConnectionTestResult::success(
                'Sent a test message to Telegram (message '.$result->externalReference.').',
            );
        }

        return ConnectionTestResult::failure($result->failureReason ?? 'The Telegram connection test failed.');
    }

    public function publish(DestinationDefinition $destination, PreparedMessage $message): DeliveryResult
    {
        $token = $this->token($destination);

        if ($token === null) {
            return DeliveryResult::permanentFailure('The Telegram destination has no bot token.');
        }

        $chatId = $this->chatId($destination);

        if ($chatId === null) {
            return DeliveryResult::permanentFailure('The Telegram destination has no chat id.');
        }

        $formatted = $this->formatter->formatParts(
            $message,
            is_string($destination->config('parse_mode'))
                ? $destination->config('parse_mode')
                : TelegramMessageFormatter::PARSE_MODE_HTML,
            $destination->config('long_messages') === self::LONG_MESSAGES_SPLIT,
        );
        $parts = $formatted['parts'];

        $image = $this->imageUrl($destination, $message);

        if ($image !== null && count($parts) === 1 && mb_strlen($parts[0]) <= self::MAX_CAPTION_LENGTH) {
            $photo = $this->attempt($token, 'sendPhoto', [
                'chat_id' => $chatId,
                'photo' => $image,
                'caption' => $parts[0],
                'parse_mode' => $formatted['parse_mode'],
            ]);

            // Telegram answers 400 when it cannot load or use the picture
            // (bad URL, too large, wrong type). The text still goes out.
            if (! $photo instanceof Response || $photo->status() !== 400) {
                return $photo instanceof Response ? $this->deliveryFromResponse($photo, $token) : $photo;
            }
        }

        $first = null;

        foreach ($parts as $index => $text) {
            $response = $this->attempt($token, 'sendMessage', [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => $formatted['parse_mode'],
                'link_preview_options' => [
                    'is_disabled' => $destination->config('link_previews') === self::LINK_PREVIEWS_OFF,
                ],
            ]);
            $result = $response instanceof Response ? $this->deliveryFromResponse($response, $token) : $response;

            if (! $result->successful) {
                // Once a part is out, retrying would send it twice, so a later
                // failure stops here and says how far the message got.
                return $index === 0 ? $result : DeliveryResult::permanentFailure(sprintf(
                    'Sent %d of %d parts, then Telegram failed on the next one: %s',
                    $index,
                    count($parts),
                    $result->failureReason ?? 'no reason given.',
                ));
            }

            $first ??= $result;
        }

        return $first ?? DeliveryResult::permanentFailure('The Telegram message was empty.');
    }

    /**
     * The picture to send as a photo: the first image the message carries,
     * unless the destination is set to text only.
     */
    private function imageUrl(DestinationDefinition $destination, PreparedMessage $message): ?string
    {
        if ($destination->config('send_images') === self::SEND_IMAGES_OFF) {
            return null;
        }

        foreach (MediaList::normalize($message->media) as $entry) {
            if ($entry['type'] === MediaList::TYPE_IMAGE) {
                return $entry['url'];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function attempt(#[\SensitiveParameter] string $token, string $method, array $payload): Response|DeliveryResult
    {
        try {
            return $this->send($token, $method, $payload);
        } catch (ConnectionException $exception) {
            return DeliveryResult::transientFailure(
                $this->failureDetail('Telegram did not answer in time.', $token, $exception),
            );
        } catch (Throwable $exception) {
            return DeliveryResult::transientFailure(
                $this->failureDetail('Telegram could not be reached.', $token, $exception),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(#[\SensitiveParameter] string $token, string $method, array $payload): Response
    {
        return Http::baseUrl(self::API_BASE)
            ->timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->retry(self::RETRY_TIMES, self::RETRY_SLEEP_MS, throw: false)
            ->asJson()
            ->post($this->methodPath($token, $method), $payload);
    }

    private function methodPath(#[\SensitiveParameter] string $token, string $method): string
    {
        return '/bot'.$token.'/'.$method;
    }

    private function deliveryFromResponse(Response $response, #[\SensitiveParameter] string $token): DeliveryResult
    {
        $status = $response->status();
        $body = $response->json();
        $description = is_array($body) && is_string($body['description'] ?? null)
            ? $this->failureDetail($body['description'], $token)
            : null;

        if ($response->successful() && is_array($body) && ($body['ok'] ?? false) === true) {
            $messageId = data_get($body, 'result.message_id');

            return DeliveryResult::success(
                is_numeric($messageId) ? (string) $messageId : null,
            );
        }

        if ($status === 429) {
            $retryAfter = data_get($body, 'parameters.retry_after');

            return DeliveryResult::transientFailure(
                $description ?? 'Telegram rate-limited the request.',
                is_numeric($retryAfter) ? (int) $retryAfter : null,
            );
        }

        if ($status >= 500) {
            return DeliveryResult::transientFailure(
                $description ?? 'Telegram returned HTTP '.$status.'.',
            );
        }

        return DeliveryResult::permanentFailure(
            $description ?? 'Telegram rejected the message (HTTP '.$status.').',
        );
    }

    private function token(DestinationDefinition $destination): ?string
    {
        $token = $destination->credential('bot_token');

        if (! is_string($token)) {
            return null;
        }

        $token = trim($token);

        return $token === '' ? null : $token;
    }

    private function chatId(DestinationDefinition $destination): ?string
    {
        $chatId = $destination->config('chat_id');

        if (! is_string($chatId) && ! is_numeric($chatId)) {
            return null;
        }

        $chatId = trim((string) $chatId);

        return $chatId === '' ? null : $chatId;
    }

    /**
     * The failed request's URL carries the token, and the HTTP client puts
     * that URL into its connection error message.
     */
    private function failureDetail(string $message, #[\SensitiveParameter] string $token, ?Throwable $exception = null): string
    {
        $detail = $exception?->getMessage();

        if (is_string($detail) && $detail !== '') {
            $message .= ' '.$detail;
        }

        return (string) $this->secrets->redact($message, [$token]);
    }
}
