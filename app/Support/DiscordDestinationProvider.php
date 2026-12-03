<?php

namespace App\Support;

use App\Enums\ConfigurationFieldType;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Publishes a prepared message to a Discord channel through a channel webhook.
 * The webhook URL carries its own token, so it is stored as a credential.
 */
class DiscordDestinationProvider implements DestinationProvider
{
    private const TIMEOUT_SECONDS = 10;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const RETRY_TIMES = 2;

    private const RETRY_SLEEP_MS = 200;

    /**
     * The longest message content Discord accepts.
     */
    public const MAX_CONTENT_LENGTH = 2000;

    /**
     * The longest embed title Discord accepts.
     */
    public const MAX_TITLE_LENGTH = 256;

    public const MAX_USERNAME_LENGTH = 80;

    public const LAYOUT_CARD = 'card';

    public const LAYOUT_TEXT = 'text';

    /**
     * A channel webhook URL as Discord hands it out, on any of its hosts.
     */
    public const WEBHOOK_URL_PATTERN = '#^https://(?:(?:ptb|canary)\.)?discord(?:app)?\.com/api/(?:v\d+/)?webhooks/\d+/[A-Za-z0-9_-]+/?$#';

    public function __construct(
        private SecretRedactor $secrets = new SecretRedactor,
    ) {}

    public function type(): string
    {
        return 'discord';
    }

    public function label(): string
    {
        return 'Discord';
    }

    /**
     * @return array<string, mixed>
     */
    public function configurationRules(): array
    {
        return [
            'username' => ['nullable', 'string', 'max:'.self::MAX_USERNAME_LENGTH],
            'layout' => ['nullable', 'string', Rule::in([
                self::LAYOUT_CARD,
                self::LAYOUT_TEXT,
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
                name: 'username',
                label: 'Post as',
                placeholder: 'Michicast',
                optional: true,
                type: ConfigurationFieldType::Text,
                hint: 'The name shown on each message. Leave empty to use the webhook\'s own name.',
            ),
            new ConfigurationField(
                name: 'layout',
                label: 'Layout',
                optional: true,
                type: ConfigurationFieldType::Select,
                hint: 'A card shows the title as a link, the image and the date under the text. Discord allows 2000 characters of text; longer text is cut to fit.',
                options: [
                    self::LAYOUT_CARD => 'Text with a card',
                    self::LAYOUT_TEXT => 'Text only',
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
            'webhook_url' => ['required', 'string', 'max:500', 'regex:'.self::WEBHOOK_URL_PATTERN],
        ];
    }

    /**
     * @return list<ConfigurationField>
     */
    public function credentialFields(): array
    {
        return [
            new ConfigurationField(
                name: 'webhook_url',
                label: 'Webhook URL',
                placeholder: 'https://discord.com/api/webhooks/…',
                required: true,
                type: ConfigurationFieldType::Password,
                hint: 'In Discord: channel settings, Integrations, Webhooks, New Webhook, Copy Webhook URL.',
            ),
        ];
    }

    public function capabilities(): DestinationProviderCapabilities
    {
        return new DestinationProviderCapabilities(
            supportsConnectionTest: true,
            // One picture per message, shown in the card.
            media: DestinationMediaSupport::of([MediaList::TYPE_IMAGE], 1),
            maxTextLength: self::MAX_CONTENT_LENGTH,
        );
    }

    public function testConnection(DestinationDefinition $destination): ConnectionTestResult
    {
        if ($this->webhookUrl($destination) === null) {
            return ConnectionTestResult::failure('The Discord destination has no webhook URL.');
        }

        $result = $this->publish($destination, new PreparedMessage(
            '[Michicast test] Connection check — you can delete this message.',
        ));

        if ($result->successful) {
            return ConnectionTestResult::success(
                'Sent a test message to Discord (message '.$result->externalReference.').',
            );
        }

        return ConnectionTestResult::failure($result->failureReason ?? 'The Discord connection test failed.');
    }

    public function publish(DestinationDefinition $destination, PreparedMessage $message): DeliveryResult
    {
        $url = $this->webhookUrl($destination);

        if ($url === null) {
            return DeliveryResult::permanentFailure('The Discord destination has no webhook URL.');
        }

        $payload = $this->payload($destination, $message);

        if (($payload['content'] ?? '') === '' && ! isset($payload['embeds'])) {
            return DeliveryResult::permanentFailure('The Discord message was empty.');
        }

        try {
            $response = $this->send($url, $payload);
        } catch (ConnectionException $exception) {
            return DeliveryResult::transientFailure(
                $this->failureDetail('Discord did not answer in time.', $url, $exception),
            );
        } catch (Throwable $exception) {
            return DeliveryResult::transientFailure(
                $this->failureDetail('Discord could not be reached.', $url, $exception),
            );
        }

        return $this->deliveryFromResponse($response, $url);
    }

    /**
     * The webhook body: text as content, plus a card built from the mapped
     * title, link, image and timestamp when the layout allows one.
     *
     * @return array<string, mixed>
     */
    public function payload(DestinationDefinition $destination, PreparedMessage $message): array
    {
        $text = trim($message->body);
        $link = $message->link;
        $embed = $destination->config('layout') === self::LAYOUT_TEXT
            ? null
            : $this->embed($message);

        // The card's title carries the link; otherwise it goes after the text,
        // where Discord shows its own preview of it.
        $linkInCard = $embed !== null && isset($embed['url']);
        $suffix = $link !== null && ! $linkInCard && ! str_contains($text, $link)
            ? ($text === '' ? $link : "\n\n".$link)
            : '';

        $payload = [
            'content' => $this->fit($text, self::MAX_CONTENT_LENGTH - mb_strlen($suffix)).$suffix,
            // Never ping @everyone, @here, roles or users from mapped content.
            'allowed_mentions' => ['parse' => []],
        ];

        if (mb_strlen($payload['content']) > self::MAX_CONTENT_LENGTH) {
            $payload['content'] = $this->fit($payload['content'], self::MAX_CONTENT_LENGTH);
        }

        if ($embed !== null) {
            $payload['embeds'] = [$embed];
        }

        $username = $destination->config('username');

        if (is_string($username) && trim($username) !== '') {
            $payload['username'] = mb_substr(trim($username), 0, self::MAX_USERNAME_LENGTH);
        }

        return $payload;
    }

    /**
     * A card needs a title or an image to be worth showing.
     *
     * @return array<string, mixed>|null
     */
    private function embed(PreparedMessage $message): ?array
    {
        $title = $this->stringField($message, 'title');
        $image = $this->imageUrl($message);

        if ($title === null && $image === null) {
            return null;
        }

        $embed = [];

        if ($title !== null) {
            $embed['title'] = $this->fit($title, self::MAX_TITLE_LENGTH);

            if ($message->link !== null && $this->isHttpUrl($message->link)) {
                $embed['url'] = $message->link;
            }
        }

        if ($image !== null) {
            $embed['image'] = ['url' => $image];
        }

        $timestamp = $this->timestamp($message);

        if ($timestamp !== null) {
            $embed['timestamp'] = $timestamp;
        }

        return $embed;
    }

    private function imageUrl(PreparedMessage $message): ?string
    {
        foreach (MediaList::normalize($message->media) as $entry) {
            if ($entry['type'] === MediaList::TYPE_IMAGE && $this->isHttpUrl($entry['url'])) {
                return $entry['url'];
            }
        }

        return null;
    }

    private function timestamp(PreparedMessage $message): ?string
    {
        $value = $message->fields['timestamp'] ?? null;

        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->toIso8601ZuluString();
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($value))->utc()->toIso8601ZuluString();
        } catch (Throwable) {
            return null;
        }
    }

    private function stringField(PreparedMessage $message, string $field): ?string
    {
        $value = $message->fields[$field] ?? null;

        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function isHttpUrl(string $url): bool
    {
        return preg_match('#^https?://\S+$#i', $url) === 1;
    }

    /**
     * Cut text to a length, ending on an ellipsis when anything was dropped.
     */
    private function fit(string $text, int $length): string
    {
        if ($length <= 0) {
            return '';
        }

        if (mb_strlen($text) <= $length) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $length - 1)).'…';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(#[\SensitiveParameter] string $url, array $payload): Response
    {
        return Http::timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->retry(
                self::RETRY_TIMES,
                self::RETRY_SLEEP_MS,
                // A rate limit waits for the engine's retry with Discord's own
                // delay, and a rejection will not pass by sending it again.
                fn (Throwable $exception): bool => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException && $exception->response->serverError()),
                throw: false,
            )
            ->asJson()
            ->withQueryParameters(['wait' => 'true'])
            ->post($url, $payload);
    }

    private function deliveryFromResponse(Response $response, #[\SensitiveParameter] string $url): DeliveryResult
    {
        $status = $response->status();
        $body = $response->json();
        $detail = is_array($body) && is_string($body['message'] ?? null) && $body['message'] !== ''
            ? $this->failureDetail($body['message'], $url)
            : null;

        if ($response->successful()) {
            $id = is_array($body) ? ($body['id'] ?? null) : null;

            return DeliveryResult::success(is_string($id) || is_int($id) ? (string) $id : null);
        }

        if ($status === 429) {
            return DeliveryResult::transientFailure(
                $detail ?? 'Discord rate-limited the webhook.',
                $this->retryAfter($response, $body),
            );
        }

        if ($status >= 500) {
            return DeliveryResult::transientFailure($detail ?? 'Discord returned HTTP '.$status.'.');
        }

        if (in_array($status, [401, 403, 404], true)) {
            return DeliveryResult::permanentFailure(
                'Discord did not accept the webhook URL (HTTP '.$status.'). The webhook may have been deleted; copy a new URL from the channel\'s Integrations settings.',
            );
        }

        return DeliveryResult::permanentFailure(
            'Discord rejected the message (HTTP '.$status.')'.($detail !== null ? ': '.$detail : '.'),
        );
    }

    private function retryAfter(Response $response, mixed $body): ?int
    {
        $seconds = is_array($body) ? ($body['retry_after'] ?? null) : null;

        if (! is_numeric($seconds)) {
            $seconds = $response->header('Retry-After');
        }

        return is_numeric($seconds) ? max(1, (int) ceil((float) $seconds)) : null;
    }

    private function webhookUrl(DestinationDefinition $destination): ?string
    {
        $url = $destination->credential('webhook_url');

        if (! is_string($url)) {
            return null;
        }

        $url = rtrim(trim($url), '/');

        return $url === '' ? null : $url;
    }

    /**
     * The webhook URL is the secret, and the HTTP client puts it into its
     * connection error messages.
     */
    private function failureDetail(string $message, #[\SensitiveParameter] string $url, ?Throwable $exception = null): string
    {
        $detail = $exception?->getMessage();

        if (is_string($detail) && $detail !== '') {
            $message .= ' '.$detail;
        }

        return (string) $this->secrets->redact($message, [$url]);
    }
}
