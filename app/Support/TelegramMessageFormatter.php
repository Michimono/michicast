<?php

namespace App\Support;

/**
 * Escapes a prepared message for Telegram's parse modes so the Bot API
 * accepts it, and fits it into the 4096-character limit: cut to one message,
 * or split into several without breaking an escape, an HTML entity or a
 * MarkdownV2 formatting entity across parts.
 *
 * MarkdownV2 preserves intentional formatting (*bold*, _italic_, ...) while
 * escaping reserved characters in plain text and inside entities. CommonMark
 * **bold** is normalized to Telegram's single-asterisk bold.
 */
class TelegramMessageFormatter
{
    public const MAX_LENGTH = 4096;

    public const PARSE_MODE_HTML = 'HTML';

    public const PARSE_MODE_MARKDOWN_V2 = 'MarkdownV2';

    /**
     * @return array{text: string, parse_mode: string}
     */
    public function format(PreparedMessage $message, string $parseMode): array
    {
        $parseMode = $this->normalizeParseMode($parseMode);

        $escaped = implode('', array_map(
            fn (array $segment): string => $segment['open'].$segment['body'].$segment['close'],
            $this->segments($this->plainText($message), $parseMode),
        ));

        return [
            'text' => $this->truncate($escaped, $parseMode),
            'parse_mode' => $parseMode,
        ];
    }

    /**
     * The message as one or more Telegram messages. When $split is false it
     * is the single truncated message format() gives; when true the full
     * text is spread over as many messages as it needs, in order.
     *
     * @return array{parts: list<string>, parse_mode: string}
     */
    public function formatParts(PreparedMessage $message, string $parseMode, bool $split): array
    {
        if (! $split) {
            $formatted = $this->format($message, $parseMode);

            return ['parts' => [$formatted['text']], 'parse_mode' => $formatted['parse_mode']];
        }

        $parseMode = $this->normalizeParseMode($parseMode);
        $parts = $this->split($this->segments($this->plainText($message), $parseMode), $parseMode);

        return ['parts' => $parts === [] ? [''] : $parts, 'parse_mode' => $parseMode];
    }

    private function plainText(PreparedMessage $message): string
    {
        $plain = $message->body;

        if (is_string($message->link) && trim($message->link) !== '') {
            $plain .= "\n\n".trim($message->link);
        }

        return $plain;
    }

    /**
     * The escaped text as a run of segments. A formatting entity keeps its
     * delimiters apart from its body so a split can close and reopen it; an
     * atomic segment (a link) is never split.
     *
     * @return list<array{open: string, body: string, close: string, atomic: bool}>
     */
    private function segments(string $plain, string $parseMode): array
    {
        if ($parseMode === self::PARSE_MODE_MARKDOWN_V2) {
            return $this->markdownV2Segments($this->normalizeCommonMarkBold($plain));
        }

        return [$this->plainSegment($this->escapeHtml($plain))];
    }

    /**
     * @return array{open: string, body: string, close: string, atomic: bool}
     */
    private function plainSegment(string $escaped): array
    {
        return ['open' => '', 'body' => $escaped, 'close' => '', 'atomic' => false];
    }

    /**
     * Pack segments into messages of at most MAX_LENGTH characters, breaking
     * at a blank line, line break or space where one is close to the limit.
     *
     * @param  list<array{open: string, body: string, close: string, atomic: bool}>  $segments
     * @return list<string>
     */
    private function split(array $segments, string $parseMode): array
    {
        $parts = [];
        $current = '';

        foreach ($segments as $segment) {
            $body = $segment['body'];

            while (true) {
                $wrap = mb_strlen($segment['open']) + mb_strlen($segment['close']);
                $room = self::MAX_LENGTH - mb_strlen($current) - $wrap;

                if (mb_strlen($body) <= $room) {
                    $current .= $segment['open'].$body.$segment['close'];

                    break;
                }

                if ($segment['atomic']) {
                    if ($current !== '') {
                        $parts[] = $current;
                        $current = '';

                        continue;
                    }

                    // A single link longer than a whole message: send it as text.
                    $segment = $this->plainSegment($segment['open'].$body.$segment['close']);
                    $body = $segment['body'];

                    continue;
                }

                $cut = $this->cutPoint($body, $room, $parseMode, $current === '');

                if ($cut === 0) {
                    $parts[] = $current;
                    $current = '';

                    continue;
                }

                $piece = rtrim(mb_substr($body, 0, $cut));
                $parts[] = $current.($piece === '' ? '' : $segment['open'].$piece.$segment['close']);
                $current = '';
                $body = ltrim(mb_substr($body, $cut));

                if ($body === '') {
                    break;
                }
            }
        }

        if ($current !== '') {
            $parts[] = $current;
        }

        return array_values(array_filter(
            array_map(fn (string $part): string => trim($part), $parts),
            fn (string $part): bool => $part !== '',
        ));
    }

    /**
     * How many characters of $body go into the current message. Prefers a
     * blank line, then a line break, then a space in the second half of the
     * room. With nothing natural to break on, a message that already holds
     * text is closed instead ($force false, returns 0); an empty one is cut
     * at the limit. Never ends inside an HTML entity or after a lone escape.
     */
    private function cutPoint(string $body, int $room, string $parseMode, bool $force): int
    {
        if ($room <= 0) {
            return 0;
        }

        $window = mb_substr($body, 0, $room);
        $cut = 0;

        foreach (["\n\n", "\n", ' '] as $separator) {
            $position = mb_strrpos($window, $separator);

            if ($position !== false && $position > 0 && $position >= intdiv($room, 2)) {
                $cut = $position + mb_strlen($separator);

                break;
            }
        }

        if ($cut === 0) {
            if (! $force) {
                return 0;
            }

            $cut = mb_strlen($window);
        }

        $head = mb_substr($body, 0, $cut);

        if ($parseMode === self::PARSE_MODE_HTML && preg_match('/&[^;\s]*$/u', $head, $match, PREG_OFFSET_CAPTURE)) {
            $cut = mb_strlen(substr($head, 0, $match[0][1]));
        }

        if ($parseMode === self::PARSE_MODE_MARKDOWN_V2 && preg_match('/\\\\+$/', $head, $match) && strlen($match[0]) % 2 === 1) {
            $cut--;
        }

        return $cut > 0 ? $cut : ($force ? 1 : 0);
    }

    public function normalizeParseMode(string $parseMode): string
    {
        return match ($parseMode) {
            self::PARSE_MODE_MARKDOWN_V2, 'Markdown' => self::PARSE_MODE_MARKDOWN_V2,
            default => self::PARSE_MODE_HTML,
        };
    }

    public function escapeHtml(string $text): string
    {
        return str_replace(
            ['&', '<', '>'],
            ['&amp;', '&lt;', '&gt;'],
            $text,
        );
    }

    /**
     * Escape every MarkdownV2 reserved character. Use for plain segments and
     * entity interiors — not for formatting delimiters themselves.
     */
    public function escapeMarkdownV2(string $text): string
    {
        return preg_replace(
            '/([_*\\[\\]()~`>#+\\-=|{}.!\\\\])/',
            '\\\\$1',
            $text,
        ) ?? $text;
    }

    /**
     * Ready a body for MarkdownV2: CommonMark **bold** -> *bold*, then escape
     * reserved chars while keeping intentional formatting entities intact.
     */
    public function prepareMarkdownV2(string $text): string
    {
        return $this->escapeMarkdownV2PreservingMarkup(
            $this->normalizeCommonMarkBold($text),
        );
    }

    /**
     * Convert unescaped **...** pairs to Telegram MarkdownV2 *...* bold.
     */
    public function normalizeCommonMarkBold(string $text): string
    {
        return preg_replace(
            '/(?<!\\\\)\*\*((?:\\\\.|[^*\\\\])+?)(?<!\\\\)\*\*/u',
            '*$1*',
            $text,
        ) ?? $text;
    }

    /**
     * Escape reserved characters outside and inside MarkdownV2 entities, but
     * leave entity delimiters alone so *bold* and friends still render.
     */
    public function escapeMarkdownV2PreservingMarkup(string $text): string
    {
        return implode('', array_map(
            fn (array $segment): string => $segment['open'].$segment['body'].$segment['close'],
            $this->markdownV2Segments($text),
        ));
    }

    /**
     * @return list<array{open: string, body: string, close: string, atomic: bool}>
     */
    private function markdownV2Segments(string $text): array
    {
        // Order matters: fenced/code/spoiler/underline before single markers.
        $pattern = '/```([\s\S]*?)```'
            .'|`([^`]+)`'
            .'|\|\|(.+?)\|\|'
            .'|__([^_]+?)__'
            .'|\*((?:\\\\.|[^*\\\\])+)\*'
            .'|_((?:\\\\.|[^_\\\\])+)_'
            .'|~((?:\\\\.|[^~\\\\])+?)~'
            .'|\[([^\]]+)\]\(([^)]+)\)'
            .'/u';

        if (! preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return [$this->plainSegment($this->escapeMarkdownV2($text))];
        }

        $segments = [];
        $offset = 0;

        foreach ($matches as $match) {
            $full = $match[0][0];
            $start = $match[0][1];

            if ($start > $offset) {
                $segments[] = $this->plainSegment($this->escapeMarkdownV2(substr($text, $offset, $start - $offset)));
            }

            $segments[] = $this->markdownV2EntitySegment($match);
            $offset = $start + strlen($full);
        }

        if ($offset < strlen($text)) {
            $segments[] = $this->plainSegment($this->escapeMarkdownV2(substr($text, $offset)));
        }

        return $segments;
    }

    /**
     * @param  array<int, array{0: string, 1: int}>  $match
     * @return array{open: string, body: string, close: string, atomic: bool}
     */
    private function markdownV2EntitySegment(array $match): array
    {
        $delimiters = [1 => '```', 2 => '`', 3 => '||', 4 => '__', 5 => '*', 6 => '_', 7 => '~'];

        foreach ($delimiters as $group => $delimiter) {
            if (($match[$group][1] ?? -1) >= 0) {
                return [
                    'open' => $delimiter,
                    'body' => $this->escapeMarkdownV2($match[$group][0]),
                    'close' => $delimiter,
                    'atomic' => false,
                ];
            }
        }

        if (($match[8][1] ?? -1) >= 0) {
            $label = $this->escapeMarkdownV2($match[8][0]);
            $url = $this->escapeMarkdownV2LinkUrl($match[9][0] ?? '');

            return ['open' => '', 'body' => '['.$label.']('.$url.')', 'close' => '', 'atomic' => true];
        }

        return $this->plainSegment($this->escapeMarkdownV2($match[0][0]));
    }

    /**
     * Link URLs in MarkdownV2 only need ) and \ escaped inside the (...).
     */
    private function escapeMarkdownV2LinkUrl(string $url): string
    {
        return str_replace(
            ['\\', ')'],
            ['\\\\', '\\)'],
            $url,
        );
    }

    public function truncate(string $text, string $parseMode = self::PARSE_MODE_HTML): string
    {
        if (mb_strlen($text) <= self::MAX_LENGTH) {
            return $text;
        }

        $truncated = mb_substr($text, 0, self::MAX_LENGTH - 1).'…';

        if ($parseMode === self::PARSE_MODE_HTML) {
            $truncated = (string) preg_replace('/&[^;]*$/', '', $truncated);
        }

        if ($parseMode === self::PARSE_MODE_MARKDOWN_V2 && str_ends_with($truncated, '\\')) {
            $truncated = mb_substr($truncated, 0, -1);
        }

        return $truncated;
    }
}
