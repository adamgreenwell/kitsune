{{--
    This Source Code Form is subject to the terms of the Mozilla Public
    License, v. 2.0. If a copy of the MPL was not distributed with this
    file, You can obtain one at https://mozilla.org/MPL/2.0/.
--}}
<main lang="{{ $kitsune->locale }}" dir="{{ $kitsune->direction }}" data-home="{{ $kitsune->entry === null ? 'yes' : 'no' }}">
    <h1>{{ $kitsune->siteName }}</h1>
    <a href="{{ $kitsune->homePath }}">{{ $kitsune->hostData['badge'] }}</a>
    @foreach ($kitsune->menu(handle: 'main') as $item)
        <a href="{{ $item['path'] }}">{{ $item['label'] }}</a>
        @foreach ($item['children'] as $child)
            <a href="{{ $child['path'] }}" data-children="{{ count($child['children']) }}">{{ $child['label'] }}</a>
        @endforeach
    @endforeach
</main>
