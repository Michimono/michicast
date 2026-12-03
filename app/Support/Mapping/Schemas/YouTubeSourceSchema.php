<?php

namespace App\Support\Mapping\Schemas;

use App\Support\Mapping\ContentSchema;
use App\Support\Mapping\FieldType;
use App\Support\Mapping\SchemaField;

final class YouTubeSourceSchema
{
    public static function make(): ContentSchema
    {
        return new ContentSchema(
            version: 1,
            providerType: 'youtube',
            label: 'YouTube channel',
            fields: [
                new SchemaField('title', 'Title', FieldType::Text, 'Video title', false),
                new SchemaField('description', 'Description', FieldType::Text, 'Video description. Often empty for Shorts', false),
                new SchemaField('link', 'Link', FieldType::Url, 'Link to the video on YouTube', false),
                MediaSchemaField::make('The video\'s thumbnail. Empty when YouTube lists none'),
                new SchemaField('published_at', 'Published', FieldType::Datetime, 'When the video was published', false),
                new SchemaField('channel', 'Channel', FieldType::Text, 'Name of the channel that posted the video', false),
                new SchemaField('video_id', 'Video ID', FieldType::Text, 'YouTube\'s ID for the video, as in watch?v=…', false),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function sample(): array
    {
        return [
            'title' => 'Pokémon TCG Pocket: new expansion trailer',
            'description' => 'A first look at the cards in the next expansion.',
            'link' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'media' => [
                [
                    'type' => 'image',
                    'url' => 'https://i1.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg',
                ],
            ],
            'published_at' => '2026-10-05T12:00:00+00:00',
            'channel' => 'Pokémon TCG Pocket',
            'video_id' => 'dQw4w9WgXcQ',
        ];
    }
}
