<?php

namespace App\Support;

/**
 * What a member typed into a YouTube source: a channel ID, an @handle, a
 * playlist ID, or a youtube.com URL that names one of them. Older /c/ and
 * /user/ addresses are kept as a page to look the channel ID up from.
 */
final readonly class YouTubeChannelReference
{
    public const CHANNEL = 'channel';

    public const PLAYLIST = 'playlist';

    public const HANDLE = 'handle';

    public const PAGE = 'page';

    private const CHANNEL_ID = '/^UC[A-Za-z0-9_-]{22}$/';

    private const PLAYLIST_ID = '/^(PL|UU|FL|OLAK5uy_)[A-Za-z0-9_-]{10,}$/';

    private const HANDLE_NAME = '/^@[\p{L}\p{N}._-]{3,100}$/u';

    private const LEGACY_NAME = '/^[\p{L}\p{N}._-]{1,100}$/u';

    private const HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com'];

    private function __construct(
        public string $kind,
        public string $value,
    ) {}

    public static function parse(mixed $input): ?self
    {
        if (! is_string($input)) {
            return null;
        }

        $input = trim($input);

        if ($input === '' || mb_strlen($input) > 300) {
            return null;
        }

        if (preg_match(self::CHANNEL_ID, $input) === 1) {
            return new self(self::CHANNEL, $input);
        }

        if (preg_match(self::PLAYLIST_ID, $input) === 1) {
            return new self(self::PLAYLIST, $input);
        }

        if (preg_match(self::HANDLE_NAME, $input) === 1) {
            return new self(self::HANDLE, $input);
        }

        return self::fromUrl($input);
    }

    /**
     * The address to look a channel ID up from, for a handle or an older page.
     */
    public function pageUrl(): ?string
    {
        return match ($this->kind) {
            self::HANDLE => 'https://www.youtube.com/@'.rawurlencode(mb_substr($this->value, 1)),
            self::PAGE => 'https://www.youtube.com/'.implode('/', array_map('rawurlencode', explode('/', $this->value))),
            default => null,
        };
    }

    /**
     * How the reference reads in a message to the member.
     */
    public function describe(): string
    {
        return match ($this->kind) {
            self::HANDLE => $this->value,
            self::PAGE => 'youtube.com/'.$this->value,
            self::PLAYLIST => 'playlist '.$this->value,
            default => 'channel '.$this->value,
        };
    }

    private static function fromUrl(string $input): ?self
    {
        $url = preg_match('~^[a-z][a-z0-9+.-]*://~i', $input) === 1 ? $input : 'https://'.$input;
        $parts = parse_url($url);

        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        if (! in_array(strtolower($parts['host'] ?? ''), self::HOSTS, true)) {
            return null;
        }

        parse_str($parts['query'] ?? '', $query);
        $list = $query['list'] ?? null;

        if (is_string($list) && preg_match(self::PLAYLIST_ID, $list) === 1) {
            return new self(self::PLAYLIST, $list);
        }

        $segments = array_values(array_filter(
            explode('/', rawurldecode($parts['path'] ?? '')),
            static fn (string $segment): bool => $segment !== '',
        ));

        $first = $segments[0] ?? null;
        $second = $segments[1] ?? null;

        if ($first === 'channel' && is_string($second) && preg_match(self::CHANNEL_ID, $second) === 1) {
            return new self(self::CHANNEL, $second);
        }

        if (is_string($first) && preg_match(self::HANDLE_NAME, $first) === 1) {
            return new self(self::HANDLE, $first);
        }

        if (in_array($first, ['c', 'user'], true) && is_string($second) && preg_match(self::LEGACY_NAME, $second) === 1) {
            return new self(self::PAGE, $first.'/'.$second);
        }

        return null;
    }
}
