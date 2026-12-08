{{--
    This Source Code Form is subject to the terms of the Mozilla Public
    License, v. 2.0. If a copy of the MPL was not distributed with this
    file, You can obtain one at https://mozilla.org/MPL/2.0/.
--}}
<main lang="{{ $kitsune->locale }}" dir="{{ $kitsune->direction }}">
    <h1 data-type="{{ $kitsune->entry['type'] }}">{{ $kitsune->entry['title'] ?? $kitsune->siteName }}</h1>
    <a href="{{ $kitsune->entry['path'] }}">{{ $kitsune->hostData['badge'] }}</a>
    @if ($blurb = $kitsune->field(handle: 'blurb'))
        <p data-field="{{ $blurb['type'] }}" data-multiple="{{ $blurb['multiple'] ? 'yes' : 'no' }}">{{ $blurb['value'] }}</p>
    @endif
    @if ($topics = $kitsune->field(handle: 'topics'))
        <p data-field="{{ $topics['type'] }}" data-multiple="{{ $topics['multiple'] ? 'yes' : 'no' }}">{{ implode(' / ', $topics['value']) }}</p>
    @endif
    @if ($body = $kitsune->richText(handle: 'body'))
        <section>{{ $body }}</section>
    @endif
    @if ($plainBody = $kitsune->field(handle: 'body'))
        <pre data-plain-rich-text>{{ $plainBody['value'] }}</pre>
    @endif
    @foreach ($kitsune->related(handle: 'links') as $link)
        <a href="{{ $link['path'] }}">{{ $link['title'] ?? 'Untitled link' }}</a>
    @endforeach
</main>
