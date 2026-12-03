<?php

namespace App\Support;

use App\Enums\ConfigurationFieldType;
use App\Exceptions\SourceFetchFailedException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * POSTs each prepared message as JSON to a URL the member configures, so a
 * pipeline can reach any service that accepts a webhook (n8n, Zapier, Make, a
 * custom endpoint). The URL and the optional headers usually carry tokens, so
 * both are stored as credentials.
 *
 * The body has a fixed, documented shape:
 * {"event": "message"|"test", "title", "text", "link", "image", "published_at"}.
 *
 * Only public http(s) addresses are called, through the same check sources use,
 * and the connection is pinned to the address that passed it. Redirects are
 * never followed.
 */
class WebhookDestinationProvider implements DestinationProvider
{
    private const TIMEOUT_SECONDS = 10;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const RETRY_TIMES = 2;

    private const RETRY_SLEEP_MS = 200;

    public const MAX_URL_LENGTH = 2000;

    public const MAX_HEADERS = 20;

    public const MAX_HEADERS_LENGTH = 4000;

    public const EVENT_MESSAGE = 'message';

    public const EVENT_TEST = 'test';

    public const USER_AGENT = 'Michicast-Webhook/1.0';

    /**
     * Headers the HTTP client sets itself; a member may not override them.
     */
    private const RESERVED_HEADERS = [
        'host', 'content-length', 'content-type', 'transfer-encoding', 'connection', 'expect', 'te', 'upgrade',
    ];

    public function __construct(
        private PublicUrl $urls = new PublicUrl,
        private SecretRedactor $secrets = new SecretRedactor,
    ) {}

    public function type(): string
    {
        return 'webhook';
    }

    public function label(): string
    {
        return 'Webhook';
    }

    /**
     * @return array<string, mixed>
     */
    public function configurationRules(): array
    {
        return [];
    }

    /**
     * @return list<ConfigurationField>
     */
    public function configurationFields(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function credentialRules(): array
    {
        return [
            'webhook_url' => ['required', 'string', 'max:'.self::MAX_URL_LENGTH, 'url:http,https'],
            'headers' => ['nullable', 'string', 'max:'.self::MAX_HEADERS_LENGTH, $this->headersRule()],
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
                placeholder: 'https://hooks.example.com/…',
                required: true,
                type: ConfigurationFieldType::Password,
                hint: 'Each message is sent here as JSON with title, text, link, image and published_at.',
            ),
            new ConfigurationField(
                name: 'headers',
                label: 'Headers',
                placeholder: 'Authorization: Bearer …',
                optional: true,
                type: ConfigurationFieldType::Textarea,
                hint: 'One per line, as Name: value. Sent with every request.',
            ),
        ];
    }

    public function capabilities(): DestinationProviderCapabilities
    {
        return new DestinationProviderCapabilities(
            supportsConnectionTest: true,
            // The first picture is sent as "image".
            media: DestinationMediaSupport::of([MediaList::TYPE_IMAGE], 1),
        );
    }

    public function testConnection(DestinationDefinition $destination): ConnectionTestResult
    {
        if ($this->webhookUrl($destination) === null) {
            return ConnectionTestResult::failure('The webhook destination has no URL.');
        }

        $result = $this->deliver($destination, [
            'event' => self::EVENT_TEST,
            'title' => 'Michicast test',
            'text' => '[Michicast test] Connection check. This is not a real message.',
            'link' => null,
            'image' => null,
            'published_at' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
        ]);

        if ($result->successful) {
            return ConnectionTestResult::success('Sent a test payload to the webhook.');
        }

        return ConnectionTestResult::failure($result->failureReason ?? 'The webhook connection test failed.');
    }

    public function publish(DestinationDefinition $destination, PreparedMessage $message): DeliveryResult
    {
        $payload = $this->payload($message);

        if ($payload['text'] === null && $payload['title'] === null && $payload['link'] === null && $payload['image'] === null) {
            return DeliveryResult::permanentFailure('The webhook message was empty.');
        }

        return $this->deliver($destination, $payload);
    }

    /**
     * The JSON body for one message. Keys are always present; missing values are null.
     *
     * @return array{event: string, title: ?string, text: ?string, link: ?string, image: ?string, published_at: ?string}
     */
    public function payload(PreparedMessage $message): array
    {
        $text = trim($message->body);

        return [
            'event' => self::EVENT_MESSAGE,
            'title' => $this->stringField($message, 'title'),
            'text' => $text === '' ? null : $text,
            'link' => $message->link,
            'image' => $this->imageUrl($message),
            'published_at' => $this->publishedAt($message),
        ];
    }

    /**
     * Parse the headers credential: one "Name: value" per line, blank lines ignored.
     *
     * @return array<string, string>
     */
    public static function parseHeaders(?string $headers): array
    {
        $parsed = [];

        foreach (preg_split('/\R/', (string) $headers) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }

            [$name, $value] = array_map('trim', explode(':', $line, 2));

            if ($name !== '') {
                $parsed[$name] = $value;
            }
        }

        return $parsed;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function deliver(DestinationDefinition $destination, array $payload): DeliveryResult
    {
        $url = $this->webhookUrl($destination);

        if ($url === null) {
            return DeliveryResult::permanentFailure('The webhook destination has no URL.');
        }

        $headers = self::parseHeaders($this->headersCredential($destination));
        $secrets = [$url, ...array_values(array_filter($headers, fn (string $value): bool => $value !== ''))];
        // Header values are secrets on their own, not only as the whole field.
        $this->secrets->remember($secrets);

        try {
            $directive = $this->urls->resolveDirective($url);
        } catch (SourceFetchFailedException $exception) {
            $reason = 'The webhook URL cannot be used: '.$exception->getMessage();

            return $exception->getMessage() === PublicUrl::UNRESOLVED
                ? DeliveryResult::transientFailure($reason)
                : DeliveryResult::permanentFailure($reason);
        }

        try {
            $response = $this->send($url, $directive, $headers, $payload);
        } catch (ConnectionException $exception) {
            return DeliveryResult::transientFailure(
                $this->failureDetail('The webhook did not answer in time.', $secrets, $exception),
            );
        } catch (Throwable $exception) {
            return DeliveryResult::transientFailure(
                $this->failureDetail('The webhook could not be reached.', $secrets, $exception),
            );
        }

        return $this->deliveryFromResponse($response, $secrets);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $payload
     */
    private function send(#[\SensitiveParameter] string $url, string $directive, #[\SensitiveParameter] array $headers, array $payload): Response
    {
        return Http::withOptions([
            'curl' => [CURLOPT_RESOLVE => [$directive]],
        ])
            ->withoutRedirecting()
            ->timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->retry(
                self::RETRY_TIMES,
                self::RETRY_SLEEP_MS,
                // A rate limit waits for the engine's retry with the server's
                // own delay, and a rejection will not pass by sending it again.
                // The client passes no exception for a redirect, which is never retried.
                fn (?Throwable $exception): bool => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException && $exception->response->serverError()),
                throw: false,
            )
            ->withUserAgent(self::USER_AGENT)
            ->withHeaders($headers)
            ->asJson()
            ->acceptJson()
            ->post($url, $payload);
    }

    /**
     * @param  list<string>  $secrets
     */
    private function deliveryFromResponse(Response $response, #[\SensitiveParameter] array $secrets): DeliveryResult
    {
        $status = $response->status();

        if ($response->successful()) {
            $body = $response->json();
            $id = is_array($body) ? ($body['id'] ?? null) : null;

            return DeliveryResult::success(is_string($id) || is_int($id) ? (string) $id : null);
        }

        $detail = $this->responseMessage($response, $secrets);

        if ($response->redirect()) {
            return DeliveryResult::permanentFailure(
                'The webhook answered with a redirect (HTTP '.$status.'). Michicast does not follow redirects; use the final URL.',
            );
        }

        if ($status === 429) {
            return DeliveryResult::transientFailure(
                'The webhook rate-limited the request (HTTP 429)'.$this->suffix($detail),
                $this->retryAfter($response),
            );
        }

        if ($status >= 500) {
            return DeliveryResult::transientFailure(
                'The webhook returned HTTP '.$status.$this->suffix($detail),
                $this->retryAfter($response),
            );
        }

        return DeliveryResult::permanentFailure('The webhook rejected the message (HTTP '.$status.')'.$this->suffix($detail));
    }

    private function suffix(?string $detail): string
    {
        return $detail !== null ? ': '.$detail : '.';
    }

    /**
     * A short reason from the response, when the server sent one.
     *
     * @param  list<string>  $secrets
     */
    private function responseMessage(Response $response, #[\SensitiveParameter] array $secrets): ?string
    {
        $body = $response->json();
        $message = null;

        if (is_array($body)) {
            foreach (['message', 'error', 'detail'] as $key) {
                if (is_string($body[$key] ?? null) && trim($body[$key]) !== '') {
                    $message = $body[$key];

                    break;
                }
            }
        }

        if ($message === null) {
            return null;
        }

        $message = trim((string) preg_replace('/\s+/', ' ', strip_tags($message)));

        if (mb_strlen($message) > 200) {
            $message = rtrim(mb_substr($message, 0, 199)).'…';
        }

        return $message === '' ? null : (string) $this->secrets->redact($message, $secrets);
    }

    /**
     * Retry-After as seconds or an HTTP date.
     */
    private function retryAfter(Response $response): ?int
    {
        $value = trim((string) $response->header('Retry-After'));

        if ($value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return max(1, (int) ceil((float) $value));
        }

        try {
            $at = CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }

        return max(1, (int) ceil(CarbonImmutable::now()->diffInSeconds($at, false)));
    }

    private function imageUrl(PreparedMessage $message): ?string
    {
        foreach (MediaList::normalize($message->media) as $entry) {
            if ($entry['type'] === MediaList::TYPE_IMAGE && preg_match('#^https?://\S+$#i', $entry['url']) === 1) {
                return $entry['url'];
            }
        }

        return null;
    }

    private function publishedAt(PreparedMessage $message): ?string
    {
        $value = $message->fields['published_at'] ?? null;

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

    private function webhookUrl(DestinationDefinition $destination): ?string
    {
        $url = $destination->credential('webhook_url');

        if (! is_string($url)) {
            return null;
        }

        $url = trim($url);

        return $url === '' ? null : $url;
    }

    private function headersCredential(DestinationDefinition $destination): ?string
    {
        $headers = $destination->credential('headers');

        return is_string($headers) ? $headers : null;
    }

    /**
     * Every line must be a valid "Name: value" header, none of them reserved.
     */
    private function headersRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            $count = 0;

            foreach (preg_split('/\R/', $value) ?: [] as $line) {
                $line = trim($line);

                if ($line === '') {
                    continue;
                }

                $count++;
                [$name, $headerValue] = array_pad(array_map('trim', explode(':', $line, 2)), 2, null);

                if (! str_contains($line, ':') || preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', (string) $name) !== 1) {
                    $fail('Write each header on its own line as Name: value.');

                    return;
                }

                if (in_array(strtolower((string) $name), self::RESERVED_HEADERS, true)) {
                    $fail('The '.$name.' header is set by Michicast and cannot be changed.');

                    return;
                }

                if (preg_match('/[\x00-\x1F\x7F]/', (string) $headerValue) === 1) {
                    $fail('Header values cannot contain control characters.');

                    return;
                }
            }

            if ($count > self::MAX_HEADERS) {
                $fail('Use at most '.self::MAX_HEADERS.' headers.');
            }
        };
    }

    /**
     * The URL and header values are secrets, and the HTTP client puts the URL
     * into its connection error messages.
     *
     * @param  list<string>  $secrets
     */
    private function failureDetail(string $message, #[\SensitiveParameter] array $secrets, ?Throwable $exception = null): string
    {
        $detail = $exception?->getMessage();

        if (is_string($detail) && $detail !== '') {
            $message .= ' '.$detail;
        }

        return (string) $this->secrets->redact($message, $secrets);
    }
}
