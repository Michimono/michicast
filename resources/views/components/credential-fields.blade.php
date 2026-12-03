@props(['fields', 'masks' => [], 'preserving' => false, 'size' => 'md', 'idPrefix' => null, 'grid' => false])

{{--
    Secrets are typed in, never shown. A stored one appears only as a short masked suffix.
    An empty edit keeps the stored value, so required applies to new destinations only.
    idPrefix keeps ids unique when several types' groups share one page.
--}}
@foreach ($fields as $field)
    @php
        $mask = $masks[$field->name] ?? null;
        $id = $idPrefix ? $idPrefix.'-credentials-'.$field->name : null;
    @endphp

    @if ($grid)
        <div class="min-w-0 sm:col-span-2">
    @endif

    @if ($field->type === \App\Enums\ConfigurationFieldType::Textarea)
        @php
            $inputName = 'credentials['.$field->name.']';
            $errorKey = 'credentials.'.$field->name;
            $textareaId = $id ?? $errorKey;
            $hint = $preserving ? ($mask ? 'Stored value '.$mask.'. ' : '').'Leave blank to keep the stored value.' : $field->hint;
            $described = array_filter([$hint ? $textareaId.'-hint' : null, $errors->has($errorKey) ? $textareaId.'-error' : null]);
        @endphp

        {{-- A multi-line secret (such as headers): typed in, never shown back. --}}
        <div class="flex flex-col gap-1.5">
            <label class="text-sm font-medium" for="{{ $textareaId }}">{{ $field->label }}</label>

            <textarea
                id="{{ $textareaId }}"
                name="{{ $inputName }}"
                rows="3"
                autocomplete="off"
                spellcheck="false"
                @if (! $preserving && $field->placeholder) placeholder="{{ $field->placeholder }}" @endif
                @error($errorKey) aria-invalid="true" @enderror
                @if ($described) aria-describedby="{{ implode(' ', $described) }}" @endif
                @class([
                    'w-full rounded-md border bg-paper-raised px-3 py-2 font-mono text-sm text-ink focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent',
                    'border-line' => ! $errors->has($errorKey),
                    'border-state-fail' => $errors->has($errorKey),
                ])
            ></textarea>

            @if ($hint)
                <p id="{{ $textareaId }}-hint" class="text-sm text-muted">{{ $hint }}</p>
            @endif

            @error($errorKey)
                <p id="{{ $textareaId }}-error" class="text-sm text-state-fail">{{ $message }}</p>
            @enderror
        </div>
    @else
        <x-input
            :name="'credentials['.$field->name.']'"
            :id="$id"
            :label="$field->label"
            :hint="$preserving ? ($mask ? 'Stored value '.$mask.'. ' : '').'Leave blank to keep the stored value.' : $field->hint"
            type="password"
            autocomplete="new-password"
            value=""
            :size="$size"
            :placeholder="$preserving ? null : $field->placeholder"
            :required="! $preserving && $field->required"
        />
    @endif

    @if ($grid)
        </div>
    @endif
@endforeach
