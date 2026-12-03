<?php

namespace App\Support;

use App\Enums\ConfigurationFieldType;
use App\Exceptions\SourceFetchFailedException;
use App\Models\ContentItem;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Reads a YouTube channel's or playlist's public Atom feed, so no API key is
 * needed. An @handle or older /c/ or /user/ address is turned into its channel
 * ID once, when the source is saved, and only the feed is read after that.
 */
class YouTubeSourceProvider implements ResolvesSourceConfiguration, SourceProvider
{
    private const FEED_URL = 'https://www.youtube.com/feeds/videos.xml';

    private const TIMEOUT_SECONDS = 10;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const RETRY_TIMES = 2;

    private const RETRY_SLEEP_MS = 200;

    private const USER_AGENT = 'Michicast/1.0 (+https://github.com/Michimono/michicast)';

    /**
     * Accepts YouTube's cookie notice up front, so a channel page is served
     * instead of the consent screen some regions get.
     */
    private const CONSENT_COOKIE = 'SOCS=CAI';

    private const INVALID_REFERENCE = 'Enter a YouTube channel URL, an @handle, a channel ID (UC…) or a playlist URL.';

    public function __construct(private YouTubeFeedParser $parser = new YouTubeFeedParser) {}

    public function type(): string
    {
        return 'youtube';
    }

    public function label(): string
    {
        return 'YouTube channel';
    }

    /**
     * @return array<string, mixed>
     */
    public function configurationRules(): array
    {
        return [
            'channel' => [
                'required',
                'string',
                'max:300',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (YouTubeChannelReference::parse($value) === null) {
                        $fail(self::INVALID_REFERENCE);
                    }
                },
            ],
        ];
    }

    /**
     * @return list<ConfigurationField>
     */
    public function configurationFields(): array
    {
        return [
            new ConfigurationField(
                name: 'channel',
                label: 'Channel or playlist',
                type: ConfigurationFieldType::Text,
                hint: 'A channel URL, @handle, channel ID or playlist URL. Reads YouTube\'s free public feed, which lists the 15 newest videos.',
                placeholder: '@PokemonTCGPocket',
                required: true,
            ),
        ];
    }

    public function capabilities(): SourceProviderCapabilities
    {
        return new SourceProviderCapabilities(supportsConnectionTest: true);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $previous
     * @return array<string, mixed>
     */
    public function resolveConfiguration(array $config, array $previous = []): array
    {
        $input = is_string($config['channel'] ?? null) ? trim($config['channel']) : '';
        $reference = YouTubeChannelReference::parse($input);

        if ($reference === null) {
            throw new SourceFetchFailedException(self::INVALID_REFERENCE);
        }

        // An unchanged handle keeps the ID it was saved with, so renaming the
        // source never depends on reaching YouTube.
        $stored = $this->storedTarget($previous, $input);

        [$parameter, $id] = $stored ?? $this->target($reference);

        return [
            'channel' => $input,
            $parameter => $id,
            'resolved_from' => $input,
        ];
    }

    public function testConnection(SourceDefinition $source): ConnectionTestResult
    {
        try {
            $feed = $this->download($source);
        } catch (SourceFetchFailedException $exception) {
            return ConnectionTestResult::failure($exception->getMessage());
        }

        $count = count($feed['videos']);
        $name = $feed['channel_title'] ?? 'the channel';

        return ConnectionTestResult::success(
            $count === 1
                ? "Reached {$name} on YouTube and found 1 video."
                : "Reached {$name} on YouTube and found {$count} videos.",
        );
    }

    /**
     * @return list<ContentItem>
     */
    public function fetch(SourceDefinition $source): array
    {
        $items = [];

        foreach ($this->download($source)['videos'] as $video) {
            $thumbnail = $video['thumbnail'];
            $media = $thumbnail === null ? [] : [array_filter([
                'type' => MediaList::TYPE_IMAGE,
                'url' => $thumbnail['url'],
                'width' => $thumbnail['width'],
                'height' => $thumbnail['height'],
            ], static fn (mixed $value): bool => $value !== null)];

            $items[] = ContentItem::normalize([
                'project_id' => $source->projectId,
                'source_id' => $source->sourceId,
                // The video ID is the item's identity, so the same video is
                // never sent twice, whether it was read from a channel or a playlist.
                'external_id' => $video['video_id'],
                'canonical_url' => $video['link'],
                'title' => $video['title'],
                'body' => $video['description'],
                'author' => $video['channel'],
                'published_at' => $video['published_at'],
                'media' => $media === [] ? null : $media,
                'metadata' => [
                    'provider' => $this->type(),
                    'source_fields' => [
                        'description' => $video['description'],
                        'channel' => $video['channel'],
                        'video_id' => $video['video_id'],
                    ],
                ],
                'raw_payload' => [
                    'video_id' => $video['video_id'],
                    'channel_id' => $video['channel_id'],
                ],
            ]);
        }

        return $items;
    }

    /**
     * @return array{channel_title: string|null, videos: list<array<string, mixed>>}
     */
    private function download(SourceDefinition $source): array
    {
        $input = $source->config('channel');
        $input = is_string($input) ? trim($input) : '';
        $reference = YouTubeChannelReference::parse($input);

        if ($reference === null) {
            throw new SourceFetchFailedException(
                $input === '' ? 'The YouTube source has no channel to read.' : self::INVALID_REFERENCE,
            );
        }

        [$parameter, $id] = $this->storedTarget($source->config, $input) ?? $this->target($reference);

        $response = $this->get(self::FEED_URL, [$parameter => $id], [
            'Accept' => 'application/atom+xml, application/xml;q=0.9, text/xml;q=0.8',
        ]);

        if ($response->status() === 404) {
            throw new SourceFetchFailedException($parameter === 'playlist_id'
                ? "YouTube has no public playlist with the ID {$id}. Check the playlist URL."
                : "YouTube has no channel with the ID {$id}. Check the channel URL.");
        }

        if ($response->failed() || $response->redirect()) {
            throw new SourceFetchFailedException($this->httpFailureMessage($response));
        }

        /** @var array{channel_title: string|null, videos: list<array<string, mixed>>} */
        return $this->parser->parse($response->body());
    }

    /**
     * The feed parameter and ID saved with the source, when they were looked
     * up from what the channel field still says.
     *
     * @param  array<string, mixed>  $config
     * @return array{0: string, 1: string}|null
     */
    private function storedTarget(array $config, string $input): ?array
    {
        if (($config['resolved_from'] ?? null) !== $input) {
            return null;
        }

        $channelId = $config['channel_id'] ?? null;

        if (is_string($channelId) && YouTubeChannelReference::parse($channelId)?->kind === YouTubeChannelReference::CHANNEL) {
            return ['channel_id', $channelId];
        }

        $playlistId = $config['playlist_id'] ?? null;

        if (is_string($playlistId) && YouTubeChannelReference::parse($playlistId)?->kind === YouTubeChannelReference::PLAYLIST) {
            return ['playlist_id', $playlistId];
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function target(YouTubeChannelReference $reference): array
    {
        return match ($reference->kind) {
            YouTubeChannelReference::CHANNEL => ['channel_id', $reference->value],
            YouTubeChannelReference::PLAYLIST => ['playlist_id', $reference->value],
            default => ['channel_id', $this->lookUpChannelId($reference)],
        };
    }

    private function lookUpChannelId(YouTubeChannelReference $reference): string
    {
        $response = $this->get((string) $reference->pageUrl(), [], [
            'Accept' => 'text/html',
            'Accept-Language' => 'en',
            'Cookie' => self::CONSENT_COOKIE,
        ]);

        $name = $reference->describe();

        if ($response->status() === 404 || $response->status() === 410) {
            throw new SourceFetchFailedException("YouTube has no channel called {$name}. Check the spelling.");
        }

        if ($response->redirect()) {
            $location = strtolower((string) $response->header('Location'));

            throw new SourceFetchFailedException(str_contains($location, 'consent.')
                ? "YouTube showed a cookie notice instead of the page for {$name}. Paste the channel's /channel/UC… URL instead."
                : "YouTube redirected the page for {$name} instead of showing it. Paste the channel's /channel/UC… URL instead.");
        }

        if ($response->failed()) {
            throw new SourceFetchFailedException($this->httpFailureMessage($response));
        }

        $channelId = $this->channelIdFromPage($response->body());

        if ($channelId === null) {
            throw new SourceFetchFailedException(
                "Could not find the channel ID on the YouTube page for {$name}. Paste the channel's /channel/UC… URL instead.",
            );
        }

        return $channelId;
    }

    private function channelIdFromPage(string $html): ?string
    {
        $patterns = [
            '~<link\s+rel="canonical"\s+href="https://www\.youtube\.com/channel/(UC[A-Za-z0-9_-]{22})"~',
            '~<meta\s+itemprop="identifier"\s+content="(UC[A-Za-z0-9_-]{22})"~',
            '~"externalId"\s*:\s*"(UC[A-Za-z0-9_-]{22})"~',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $html, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, string>  $headers
     */
    private function get(string $url, array $query, array $headers): Response
    {
        try {
            return Http::timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->retry(
                    self::RETRY_TIMES,
                    self::RETRY_SLEEP_MS,
                    // Redirects reach this callback without an exception; they are never retried.
                    fn (?Throwable $exception): bool => $exception !== null && $this->shouldRetry($exception),
                    throw: false,
                )
                ->withoutRedirecting()
                ->withUserAgent(self::USER_AGENT)
                ->withHeaders($headers)
                ->get($url, $query);
        } catch (ConnectionException $exception) {
            throw new SourceFetchFailedException($this->connectionFailureMessage($exception), previous: $exception);
        } catch (Throwable $exception) {
            throw new SourceFetchFailedException('YouTube could not be reached.', previous: $exception);
        }
    }

    private function shouldRetry(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if (! $exception instanceof RequestException) {
            return false;
        }

        $status = $exception->response->status();

        return $status === 408 || $status >= 500;
    }

    private function connectionFailureMessage(ConnectionException $exception): string
    {
        $detail = strtolower($exception->getMessage());

        if (str_contains($detail, 'ssl') || str_contains($detail, 'certificate')) {
            return 'YouTube could not be reached because of an SSL certificate problem on this machine.';
        }

        if (str_contains($detail, 'timed out') || str_contains($detail, 'timeout')) {
            return 'YouTube timed out before it could be reached.';
        }

        return 'YouTube could not be reached.';
    }

    private function httpFailureMessage(Response $response): string
    {
        $status = $response->status();

        return match (true) {
            $status === 403 => 'YouTube refused access (HTTP 403). Try again later.',
            $status === 429 => 'YouTube rate-limited the request (HTTP 429). Wait a moment and try again.',
            $response->redirect() => "YouTube redirected the request instead of answering it (HTTP {$status}).",
            default => "YouTube returned HTTP {$status}.",
        };
    }
}
