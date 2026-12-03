<?php

namespace App\Support\Mapping\Schemas;

use App\Support\Mapping\ContentSchema;
use App\Support\Mapping\FieldType;
use App\Support\Mapping\SchemaField;

/**
 * Logical Discord input — not the raw webhook payload. The text is the
 * message; title, link, image and timestamp make up its card.
 */
final class DiscordDestinationSchema
{
    public static function make(): ContentSchema
    {
        return new ContentSchema(
            version: 1,
            providerType: 'discord',
            label: 'Discord',
            fields: [
                new SchemaField('text', 'Message text', FieldType::Text, 'The message body, up to 2000 characters', false),
                new SchemaField('title', 'Card title', FieldType::Text, 'Shown in bold on the card, linked to the link', false),
                new SchemaField('link', 'Link', FieldType::Url, 'Where the card title points', false),
                new SchemaField(
                    name: 'media',
                    label: 'Media',
                    type: FieldType::Array,
                    description: 'The first image is shown on the card',
                    required: false,
                    itemSchema: new SchemaField('item', 'Media item', FieldType::Media),
                ),
                new SchemaField('timestamp', 'Date', FieldType::Datetime, 'Shown at the bottom of the card', false),
            ],
        );
    }
}
