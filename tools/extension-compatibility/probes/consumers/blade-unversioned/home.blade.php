{{--
    This Source Code Form is subject to the terms of the Mozilla Public
    License, v. 2.0. If a copy of the MPL was not distributed with this
    file, You can obtain one at https://mozilla.org/MPL/2.0/.
--}}
<main lang="{{ $locale }}" dir="{{ $direction }}"><h1>{{ $site->name }}</h1>
@foreach ($menu('main') as $link)
    <a href="{{ $link['path'] }}">{{ $link['label'] }}</a>
    @foreach ($link['children'] as $child)
        <a data-child href="{{ $child['path'] }}">{{ $child['label'] }}</a>
    @endforeach
@endforeach
</main>
