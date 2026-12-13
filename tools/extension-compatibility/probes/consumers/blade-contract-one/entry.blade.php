{{--
    This Source Code Form is subject to the terms of the Mozilla Public
    License, v. 2.0. If a copy of the MPL was not distributed with this
    file, You can obtain one at https://mozilla.org/MPL/2.0/.
--}}
<main lang="{{ $kitsune->locale }}" dir="{{ $kitsune->direction }}" data-field-selection="{{ $kitsune->field(handle: 'blurb') === null ? 'empty' : 'present' }}">
    <h1 data-fallback="{{ $kitsune->entry['type'] }}">{{ $kitsune->entry['title'] ?? $kitsune->siteName }}</h1>
    <a href="{{ $kitsune->entry['path'] }}">{{ $kitsune->hostData['badge'] }}</a>
</main>
