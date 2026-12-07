{{--
    This Source Code Form is subject to the terms of the Mozilla Public
    License, v. 2.0. If a copy of the MPL was not distributed with this
    file, You can obtain one at https://mozilla.org/MPL/2.0/.
--}}
<main lang="{{ $locale }}" dir="{{ $direction }}">
    <h1>{{ $entry->title }}</h1>
    <a href="{{ $entryPath }}">This article</a>
    @foreach ($related['links'] as $target)
        <a href="{{ $relatedPaths[$target->id] }}">{{ $target->title }}</a>
    @endforeach
</main>
