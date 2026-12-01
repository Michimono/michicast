<?php

namespace App\Support;

use App\Exceptions\SourceFetchFailedException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * GET for a member-supplied URL. Redirects are followed one hop at a time so
 * each target is checked and pinned before a connection is opened. The body
 * is refused once it passes the same byte cap the web page source already used.
 */
class PublicHttp
{
    public const MAX_RESPONSE_BYTES = 2_097_152;

    public const MAX_REDIRECTS = 5;

    public const TOO_MANY_REDIRECTS = 'The address redirected too many times.';

    public function __construct(private PublicUrl $urls = new PublicUrl) {}

    /**
     * @param  array<string, string>  $headers
     */
    public function get(
        string $url,
        array $headers,
        int $timeoutSeconds,
        int $connectTimeoutSeconds,
        int $retries,
        int $retrySleepMilliseconds,
        string $userAgent,
        string $oversizedMessage,
        int $maxResponseBytes = self::MAX_RESPONSE_BYTES,
    ): Response {
        $current = trim($url);

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $response = Http::withOptions([
                'curl' => [CURLOPT_RESOLVE => [$this->urls->resolveDirective($current)]],
            ])
                ->withoutRedirecting()
                ->timeout($timeoutSeconds)
                ->connectTimeout($connectTimeoutSeconds)
                ->retry($retries, $retrySleepMilliseconds, throw: false)
                ->withUserAgent($userAgent)
                ->withHeaders($headers)
                ->get($current);

            if (! $this->isRedirect($response)) {
                $this->assertSize($response, $oversizedMessage, $maxResponseBytes);

                return $response;
            }

            if ($hop === self::MAX_REDIRECTS) {
                throw new SourceFetchFailedException(self::TOO_MANY_REDIRECTS);
            }

            $current = $this->nextUrl($current, $response->header('Location'));
        }

        throw new SourceFetchFailedException(self::TOO_MANY_REDIRECTS);
    }

    private function isRedirect(Response $response): bool
    {
        return in_array($response->status(), [301, 302, 303, 307, 308], true);
    }

    private function assertSize(Response $response, string $message, int $maxResponseBytes): void
    {
        $length = $response->header('Content-Length');

        if ((is_numeric($length) && (int) $length > $maxResponseBytes) || strlen($response->body()) > $maxResponseBytes) {
            throw new SourceFetchFailedException($message);
        }
    }

    private function nextUrl(string $current, mixed $location): string
    {
        if (! is_string($location) || trim($location) === '') {
            throw new SourceFetchFailedException(PublicUrl::NOT_HTTP);
        }

        try {
            return (string) UriResolver::resolve(new Uri($current), new Uri(trim($location)));
        } catch (Throwable) {
            throw new SourceFetchFailedException(PublicUrl::NOT_HTTP);
        }
    }
}
