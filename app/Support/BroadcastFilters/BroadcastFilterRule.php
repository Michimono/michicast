<?php

namespace App\Support\BroadcastFilters;

use App\Enums\BroadcastFilterRuleType;
use App\Models\ContentItem;
use App\Support\Mapping\ContentItemSourceData;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * One closed filter rule. Built from the broadcast's JSON; never invent a type
 * outside BroadcastFilterRuleType.
 */
readonly class BroadcastFilterRule
{
    public function __construct(
        public BroadcastFilterRuleType $type,
        public ?string $field = null,
        public ?string $value = null,
        public ?int $hours = null,
    ) {}

    /**
     * @param  array<string, mixed>  $rule
     */
    public static function fromArray(array $rule): ?self
    {
        $type = BroadcastFilterRuleType::tryFrom((string) ($rule['type'] ?? ''));

        if ($type === null) {
            return null;
        }

        $field = isset($rule['field']) && is_string($rule['field']) ? $rule['field'] : null;
        $value = isset($rule['value']) && is_string($rule['value']) ? $rule['value'] : null;
        $hours = isset($rule['hours']) && is_numeric($rule['hours']) ? (int) $rule['hours'] : null;

        return new self($type, $field, $value, $hours);
    }

    public function matches(ContentItem $item, CarbonInterface $now): bool
    {
        return match ($this->type) {
            BroadcastFilterRuleType::Contains => $this->fieldContains($item, true),
            BroadcastFilterRuleType::DoesNotContain => $this->fieldContains($item, false),
            BroadcastFilterRuleType::TitleMatches => $this->titleMatches($item),
            BroadcastFilterRuleType::PublishedAfter => $this->publishedWithinHours($item, $now),
            BroadcastFilterRuleType::PublishedBefore => $this->publishedOlderThanHours($item, $now),
            BroadcastFilterRuleType::AuthorEquals => $this->authorEquals($item),
            BroadcastFilterRuleType::IsSet => $this->isPresent($item),
            BroadcastFilterRuleType::IsNotSet => ! $this->isPresent($item),
        };
    }

    /**
     * Skip reason for an item this rule rejected. Says so when the rule could
     * not be checked at all (no publish date, invalid pattern) instead of
     * implying the item failed it on content.
     */
    public function describeFor(ContentItem $item): string
    {
        $timeRule = $this->type === BroadcastFilterRuleType::PublishedAfter
            || $this->type === BroadcastFilterRuleType::PublishedBefore;

        if ($timeRule && $item->published_at === null) {
            return 'The source gave no publish date, so time filters can’t match it';
        }

        if ($this->type === BroadcastFilterRuleType::TitleMatches
            && ($this->value ?? '') !== ''
            && ! BoundedRegex::isValid((string) $this->value)) {
            return sprintf('The pattern “%s” isn’t a valid regular expression, so nothing matches it', $this->value);
        }

        return $this->describe();
    }

    /**
     * Sentence naming this rule for a skip reason.
     */
    public function describe(): string
    {
        return match ($this->type) {
            BroadcastFilterRuleType::Contains => sprintf(
                '%s does not contain “%s”',
                $this->fieldLabel(),
                $this->value ?? '',
            ),
            BroadcastFilterRuleType::DoesNotContain => sprintf(
                '%s contains “%s”',
                $this->fieldLabel(),
                $this->value ?? '',
            ),
            BroadcastFilterRuleType::TitleMatches => sprintf(
                '%s does not match “%s”',
                $this->fieldLabel(),
                $this->value ?? '',
            ),
            BroadcastFilterRuleType::PublishedAfter => sprintf(
                'Not published within the last %d hours',
                $this->hours ?? 0,
            ),
            BroadcastFilterRuleType::PublishedBefore => sprintf(
                'Not published more than %d hours ago',
                $this->hours ?? 0,
            ),
            BroadcastFilterRuleType::AuthorEquals => sprintf(
                '%s is not “%s”',
                $this->field === null ? 'Author' : $this->fieldLabel(),
                $this->value ?? '',
            ),
            BroadcastFilterRuleType::IsSet => sprintf('%s is empty', $this->fieldLabel()),
            BroadcastFilterRuleType::IsNotSet => sprintf('%s is set', $this->fieldLabel()),
        };
    }

    /**
     * A list field contains the value when any of its elements does, so
     * "does not contain" holds only when none of them do.
     */
    private function fieldContains(ContentItem $item, bool $mustContain): bool
    {
        $needle = (string) ($this->value ?? '');

        if ($needle === '') {
            return ! $mustContain;
        }

        $found = false;

        foreach ($this->textsOf($item) as $haystack) {
            if (Str::contains(Str::lower($haystack), Str::lower($needle))) {
                $found = true;

                break;
            }
        }

        return $mustContain ? $found : ! $found;
    }

    private function titleMatches(ContentItem $item): bool
    {
        $pattern = (string) ($this->value ?? '');

        if ($pattern === '' || ! BoundedRegex::isValid($pattern)) {
            return false;
        }

        foreach ($this->textsOf($item) as $text) {
            if (BoundedRegex::matches($pattern, $text)) {
                return true;
            }
        }

        return false;
    }

    private function publishedWithinHours(ContentItem $item, CarbonInterface $now): bool
    {
        if ($item->published_at === null || $this->hours === null || $this->hours < 1) {
            return false;
        }

        return $item->published_at->gte($now->copy()->subHours($this->hours));
    }

    private function publishedOlderThanHours(ContentItem $item, CarbonInterface $now): bool
    {
        if ($item->published_at === null || $this->hours === null || $this->hours < 1) {
            return false;
        }

        return $item->published_at->lte($now->copy()->subHours($this->hours));
    }

    private function authorEquals(ContentItem $item): bool
    {
        $expected = trim((string) ($this->value ?? ''));

        if ($expected === '') {
            return false;
        }

        $actuals = $this->field === null || $this->field === 'author'
            ? [(string) ($item->author ?? '')]
            : $this->textsOf($item);

        foreach ($actuals as $actual) {
            if (Str::lower(trim($actual)) === Str::lower($expected)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A field is present when it is not null, not blank text and not an
     * empty list. The value is read the same way a mapping reads it.
     */
    private function isPresent(ContentItem $item): bool
    {
        $data = ContentItemSourceData::from($item);
        $value = $data[$this->field ?? 'title'] ?? null;

        if (is_string($value)) {
            return trim($value) !== '';
        }

        if (is_array($value)) {
            return $value !== [];
        }

        return $value !== null;
    }

    /**
     * The texts a rule checks. The shared fields are read straight off the
     * item; any other field is read the way a mapping reads it. A list gives
     * one text per element (a media entry gives its URL), and a field the
     * item does not have gives none.
     *
     * @return list<string>
     */
    private function textsOf(ContentItem $item): array
    {
        $shared = match ($this->field) {
            null, '', 'title' => (string) ($item->title ?? ''),
            'body' => (string) ($item->body ?? ''),
            'author' => (string) ($item->author ?? ''),
            'link' => (string) ($item->canonical_url ?? ''),
            default => null,
        };

        if ($shared !== null) {
            return [$shared];
        }

        $value = ContentItemSourceData::from($item)[(string) $this->field] ?? null;

        if (! is_array($value)) {
            $text = self::textOfScalar($value);

            return $text === null ? [] : [$text];
        }

        if (! array_is_list($value)) {
            $value = [$value];
        }

        $texts = [];

        foreach ($value as $element) {
            $text = is_array($element)
                ? self::textOfScalar($element['url'] ?? null)
                : self::textOfScalar($element);

            if ($text !== null) {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    private static function textOfScalar(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return null;
    }

    private function fieldLabel(): string
    {
        return match ($this->field) {
            'body' => 'Body',
            'author' => 'Author',
            'link' => 'Link',
            'published_at' => 'Published',
            'text' => 'Text',
            'linked_url' => 'Linked URL',
            'preview_image' => 'Preview image',
            'categories' => 'Categories',
            'media' => 'Media',
            null, '', 'title' => 'Title',
            default => $this->humanField((string) $this->field),
        };
    }

    private function humanField(string $field): string
    {
        return Str::ucfirst(str_replace(' url', ' URL', str_replace('_', ' ', $field)));
    }
}
