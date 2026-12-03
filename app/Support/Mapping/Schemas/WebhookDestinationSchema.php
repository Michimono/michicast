<?php

namespace App\Support\Mapping\Schemas;

use App\Support\Mapping\ContentSchema;
use App\Support\Mapping\FieldType;
use App\Support\Mapping\SchemaField;

/**
 * Logical webhook input. The JSON body sent to the URL has the same names:
 * title, text, link, image (the first picture) and published_at.
 */
final class WebhookDestinationSchema
{
    public static function make(): ContentSchema
    {
        return new ContentSchema(
            version: 1,
            providerType: 'webhook',
            label: 'Webhook',
            fields: [
                new SchemaField('title', 'Title', FieldType::Text, 'Sent as "title"', false),
                new SchemaField('text', 'Text', FieldType::Text, 'Sent as "text"', false),
                new SchemaField('link', 'Link', FieldType::Url, 'Sent as "link"', false),
                new SchemaField(
                    name: 'media',
                    label: 'Media',
                    type: FieldType::Array,
                    description: 'The first image is sent as "image"',
                    required: false,
                    itemSchema: new SchemaField('item', 'Media item', FieldType::Media),
                ),
                new SchemaField('published_at', 'Published at', FieldType::Datetime, 'Sent as "published_at" in UTC', false),
            ],
        );
    }
}
