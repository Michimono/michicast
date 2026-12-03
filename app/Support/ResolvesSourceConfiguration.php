<?php

namespace App\Support;

use App\Exceptions\SourceFetchFailedException;

/**
 * A source provider that looks something up once, when a source is saved,
 * instead of on every fetch. The source form calls it after validation and
 * stores what it returns as the source's config.
 */
interface ResolvesSourceConfiguration
{
    /**
     * @param  array<string, mixed>  $config  The validated config the member submitted.
     * @param  array<string, mixed>  $previous  The config stored before this save, empty for a new source.
     * @return array<string, mixed>
     *
     * @throws SourceFetchFailedException with a message for the member when the lookup fails.
     */
    public function resolveConfiguration(array $config, array $previous = []): array;
}
