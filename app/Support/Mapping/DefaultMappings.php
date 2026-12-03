<?php

namespace App\Support\Mapping;

use Illuminate\Support\Str;

/**
 * Provider-aware default step sequences for common source → destination pairs.
 * Defaults use Set field templates; legacy multi-step map/add_text/concatenate
 * sequences are no longer emitted for new mappings.
 */
final class DefaultMappings
{
    /**
     * Suggested Set field mappings for the provider pairs the editor can draw.
     *
     * @param  list<string>  $sourceTypes
     * @param  list<string>  $destinationTypes
     * @return array<string, array<string, mixed>>
     */
    public function catalog(array $sourceTypes, array $destinationTypes): array
    {
        $catalog = [];

        foreach ($sourceTypes as $sourceType) {
            foreach ($destinationTypes as $destinationType) {
                $definition = $this->for($sourceType, $destinationType);

                if ($definition !== null) {
                    $catalog[$sourceType.'->'.$destinationType] = $definition->toArray();
                }
            }
        }

        return $catalog;
    }

    public function for(string $sourceType, string $destinationType): ?MappingDefinition
    {
        return match ($sourceType.'->'.$destinationType) {
            'rss->telegram', 'fake->telegram', 'web_page->telegram' => $this->rssToTelegram($sourceType),
            'reddit->telegram' => $this->redditToTelegram(),
            'twitter->telegram' => $this->twitterToTelegram(),
            'rss->discord', 'fake->discord', 'web_page->discord' => $this->toDiscord($sourceType, '{{body}}', '{{title}}'),
            'reddit->discord' => $this->toDiscord('reddit', '{{text}}', '{{title}}'),
            'twitter->discord' => $this->toDiscord('twitter', '{{body}}', null),
            'rss->webhook', 'fake->webhook', 'web_page->webhook' => $this->toWebhook($sourceType, '{{body}}', '{{title}}'),
            'reddit->webhook' => $this->toWebhook('reddit', '{{text}}', '{{title}}'),
            'twitter->webhook' => $this->toWebhook('twitter', '{{body}}', null),
            'rss->recording', 'fake->recording', 'web_page->recording' => $this->rssToRecording($sourceType),
            'reddit->recording' => $this->redditToRecording(),
            'twitter->recording' => $this->twitterToRecording(),
            'youtube->telegram' => $this->youTubeToTelegram(),
            'youtube->discord' => $this->toDiscord('youtube', 'New video from {{channel}}', '{{title}}'),
            'youtube->webhook' => $this->toWebhook('youtube', '{{description}}', '{{title}}'),
            'youtube->recording' => $this->youTubeToRecording(),
            default => null,
        };
    }

    private function rssToTelegram(string $sourceType): MappingDefinition
    {
        return $this->definition($sourceType, 'telegram', [
            ['set_field', [
                'field' => 'text',
                'value' => "{{title}}\n\n{{body}}\n\nRead more: {{link}}",
            ]],
            ['set_field', [
                'field' => 'media',
                'value' => '{{media}}',
            ]],
        ]);
    }

    private function redditToTelegram(): MappingDefinition
    {
        return $this->definition('reddit', 'telegram', [
            ['set_field', [
                'field' => 'text',
                'value' => "{{title}}{% if text %}\n\n{{text}}{% endif %}\n\nRead more: {{link}}",
            ]],
            ['set_field', [
                'field' => 'media',
                'value' => '{{media}}',
            ]],
        ]);
    }

    /**
     * Text as the message, and the title, link, first image and date as its card.
     */
    private function toDiscord(string $sourceType, string $text, ?string $title): MappingDefinition
    {
        $steps = [['set_field', ['field' => 'text', 'value' => $text]]];

        if ($title !== null) {
            $steps[] = ['set_field', ['field' => 'title', 'value' => $title]];
        }

        $steps[] = ['set_field', ['field' => 'link', 'value' => '{{link}}']];
        $steps[] = ['set_field', ['field' => 'media', 'value' => '{{media}}']];
        $steps[] = ['set_field', ['field' => 'timestamp', 'value' => '{{published_at}}']];

        return $this->definition($sourceType, 'discord', $steps);
    }

    /**
     * Each documented key of the webhook body, straight from the item.
     */
    private function toWebhook(string $sourceType, string $text, ?string $title): MappingDefinition
    {
        $steps = [];

        if ($title !== null) {
            $steps[] = ['set_field', ['field' => 'title', 'value' => $title]];
        }

        $steps[] = ['set_field', ['field' => 'text', 'value' => $text]];
        $steps[] = ['set_field', ['field' => 'link', 'value' => '{{link}}']];
        $steps[] = ['set_field', ['field' => 'media', 'value' => '{{media}}']];
        $steps[] = ['set_field', ['field' => 'published_at', 'value' => '{{published_at}}']];

        return $this->definition($sourceType, 'webhook', $steps);
    }

    private function redditToRecording(): MappingDefinition
    {
        return $this->definition('reddit', 'recording', [
            ['set_field', [
                'field' => 'text',
                'value' => "{{title}}{% if text %}\n\n{{text}}{% endif %}",
            ]],
            ['set_field', [
                'field' => 'link',
                'value' => '{{link}}',
            ]],
            ['set_field', [
                'field' => 'media',
                'value' => '{{media}}',
            ]],
        ]);
    }

    /**
     * The title and a watch link with the thumbnail; descriptions are often
     * long lists of links, so they are left for the member to add.
     */
    private function youTubeToTelegram(): MappingDefinition
    {
        return $this->definition('youtube', 'telegram', [
            ['set_field', [
                'field' => 'text',
                'value' => "{{title}}\n\nWatch: {{link}}",
            ]],
            ['set_field', [
                'field' => 'media',
                'value' => '{{media}}',
            ]],
        ]);
    }

    private function youTubeToRecording(): MappingDefinition
    {
        return $this->definition('youtube', 'recording', [
            ['set_field', [
                'field' => 'text',
                'value' => "{{title}}{% if description %}\n\n{{description}}{% endif %}",
            ]],
            ['set_field', [
                'field' => 'link',
                'value' => '{{link}}',
            ]],
            ['set_field', [
                'field' => 'media',
                'value' => '{{media}}',
            ]],
        ]);
    }

    private function twitterToTelegram(): MappingDefinition
    {
        return $this->definition('twitter', 'telegram', [
            ['set_field', [
                'field' => 'text',
                'value' => "{{body}}\n\n{{link}}",
            ]],
            ['set_field', [
                'field' => 'media',
                'value' => '{{media}}',
            ]],
        ]);
    }

    private function rssToRecording(string $sourceType): MappingDefinition
    {
        return $this->definition($sourceType, 'recording', [
            ['set_field', [
                'field' => 'text',
                'value' => "{{title}}\n\n{{body}}",
            ]],
            ['set_field', [
                'field' => 'link',
                'value' => '{{link}}',
            ]],
            ['set_field', [
                'field' => 'media',
                'value' => '{{media}}',
            ]],
        ]);
    }

    private function twitterToRecording(): MappingDefinition
    {
        return $this->definition('twitter', 'recording', [
            ['set_field', [
                'field' => 'text',
                'value' => '{{body}}',
            ]],
            ['set_field', [
                'field' => 'link',
                'value' => '{{link}}',
            ]],
            ['set_field', [
                'field' => 'media',
                'value' => '{{media}}',
            ]],
        ]);
    }

    /**
     * @param  list<array{0: string, 1: array<string, mixed>}>  $rawSteps
     */
    private function definition(string $sourceType, string $destinationType, array $rawSteps): MappingDefinition
    {
        $steps = [];

        foreach ($rawSteps as $index => [$operation, $config]) {
            $steps[] = new MappingStep(
                id: (string) Str::uuid(),
                operation: $operation,
                order: $index,
                config: $config,
            );
        }

        return new MappingDefinition(
            steps: $steps,
            sourceProvider: $sourceType,
            destinationProvider: $destinationType,
            sourceSchemaVersion: 1,
            destinationSchemaVersion: 1,
        );
    }
}
