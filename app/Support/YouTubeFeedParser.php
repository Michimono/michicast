<?php

namespace App\Support;

use App\Exceptions\SourceFetchFailedException;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Throwable;

/**
 * Reads YouTube's public Atom feed for a channel or playlist
 * (/feeds/videos.xml) into one entry per video.
 */
class YouTubeFeedParser
{
    private const ATOM = 'http://www.w3.org/2005/Atom';

    private const YT = 'http://www.youtube.com/xml/schemas/2015';

    private const MEDIA = 'http://search.yahoo.com/mrss/';

    /**
     * @return array{
     *     channel_title: string|null,
     *     videos: list<array{
     *         video_id: string,
     *         title: string|null,
     *         description: string|null,
     *         link: string,
     *         channel: string|null,
     *         channel_id: string|null,
     *         thumbnail: array{url: string, width: int|null, height: int|null}|null,
     *         published_at: CarbonImmutable|null,
     *     }>
     * }
     */
    public function parse(string $xml): array
    {
        $xpath = new DOMXPath($this->document($xml));
        $xpath->registerNamespace('a', self::ATOM);
        $xpath->registerNamespace('yt', self::YT);
        $xpath->registerNamespace('media', self::MEDIA);

        $feeds = $xpath->query('/a:feed');

        if ($feeds === false || $feeds->length !== 1) {
            throw new SourceFetchFailedException('YouTube did not return a video feed.');
        }

        $videos = [];
        $seen = [];

        foreach ($xpath->query('/a:feed/a:entry') ?: [] as $entry) {
            if (! $entry instanceof DOMElement) {
                continue;
            }

            $videoId = $this->text($xpath, 'yt:videoId', $entry);

            if ($videoId === null || isset($seen[$videoId])) {
                continue;
            }

            $seen[$videoId] = true;

            $videos[] = [
                'video_id' => $videoId,
                'title' => $this->text($xpath, 'a:title', $entry) ?? $this->text($xpath, 'media:group/media:title', $entry),
                'description' => $this->text($xpath, 'media:group/media:description', $entry),
                'link' => $this->link($xpath, $entry) ?? 'https://www.youtube.com/watch?v='.rawurlencode($videoId),
                'channel' => $this->text($xpath, 'a:author/a:name', $entry),
                'channel_id' => $this->text($xpath, 'yt:channelId', $entry),
                'thumbnail' => $this->thumbnail($xpath, $entry),
                'published_at' => $this->date($this->text($xpath, 'a:published', $entry)),
            ];
        }

        return [
            'channel_title' => $this->text($xpath, '/a:feed/a:author/a:name') ?? $this->text($xpath, '/a:feed/a:title'),
            'videos' => $videos,
        ];
    }

    private function document(string $xml): DOMDocument
    {
        if (trim($xml) === '') {
            throw new SourceFetchFailedException('YouTube returned an empty feed.');
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $document = new DOMDocument;
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (! $loaded) {
            throw new SourceFetchFailedException('YouTube returned a feed that could not be read.');
        }

        return $document;
    }

    private function first(DOMXPath $xpath, string $query, ?DOMElement $context = null): ?DOMNode
    {
        $nodes = $xpath->query($query, $context);

        return $nodes === false ? null : $nodes->item(0);
    }

    private function text(DOMXPath $xpath, string $query, ?DOMElement $context = null): ?string
    {
        $node = $this->first($xpath, $query, $context);

        if ($node === null) {
            return null;
        }

        $value = trim($node->textContent);

        return $value === '' ? null : $value;
    }

    private function link(DOMXPath $xpath, DOMElement $entry): ?string
    {
        $node = $this->first($xpath, 'a:link[@rel="alternate"]', $entry);
        $href = $node instanceof DOMElement ? trim($node->getAttribute('href')) : '';

        return str_starts_with($href, 'https://') ? $href : null;
    }

    /**
     * @return array{url: string, width: int|null, height: int|null}|null
     */
    private function thumbnail(DOMXPath $xpath, DOMElement $entry): ?array
    {
        $node = $this->first($xpath, 'media:group/media:thumbnail', $entry);

        if (! $node instanceof DOMElement) {
            return null;
        }

        $url = trim($node->getAttribute('url'));

        if (! str_starts_with($url, 'https://')) {
            return null;
        }

        $width = $node->getAttribute('width');
        $height = $node->getAttribute('height');

        return [
            'url' => $url,
            'width' => ctype_digit($width) ? (int) $width : null,
            'height' => ctype_digit($height) ? (int) $height : null,
        ];
    }

    private function date(?string $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
