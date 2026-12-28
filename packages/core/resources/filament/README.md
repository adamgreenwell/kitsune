# Filament Markdown editor

The generated component replaces matching stock Markdown assets from Filament
5.12.3 through 5.12.7. Versions 5.12.3 and 5.12.4 share one replacement.
Versions 5.12.5 through 5.12.7 share the later build. The normal
Filament publisher copies the replacement into the same public path. The URL
includes the new file's SHA-256 prefix, so publishing it also changes the
browser cache key. Host-provided assets and upstream builds with different
bytes keep their registrations. The repository test flags an upstream asset
change so maintainers can verify the fixes on the next build or retire the
replacement when Filament carries them.

The build starts from [Filament v5.12.3](https://github.com/filamentphp/filament/tree/v5.12.3)
and [CodeMirror 5.65.21](https://github.com/codemirror/codemirror5/tree/5.65.21)
at commit `24ee74bbf433e8d484097a6ea421818a621ca13c`. Apply
`codemirror-editor-correctness.patch` and `codemirror-number-terminators.patch`
to CodeMirror in that order with `git apply --unidiff-zero`,
install its build dependencies, then run `npm run build`. Apply
`filament-markdown-strikethrough.patch` to Filament with `git apply --unidiff-zero`
and install the locked JavaScript dependencies. Copy the resulting CodeMirror
`lib/codemirror.js` and `addon/search/searchcursor.js` to the matching paths under
`node_modules/codemirror/`. Run
`npm run build:js`. The replacement is
`packages/forms/dist/components/markdown-editor.js` with the Filament,
CodeMirror and EasyMDE MIT notices followed by the unmodified build output.
These tools are needed only to rebuild the checked-in asset.

| Artifact | SHA-256 |
| --- | --- |
| Stock Filament component | `29d131ef50287d5e9c62f166dc15802e1553a9bcaa03e61c4ff705d30668c26b` |
| Patched Filament build before notices | `048cdb5c8268d0c801d96e9b435929980c30048ea7c66e999b00d10bbbcc44d6` |
| Packaged component with notices | `bd67d691d901586f4ab037b1f6cb008ef02cce6391692d4820df2b0520853e7b` |

## Filament 5.12.5

Repeat the build above from [Filament 5.12.5](https://github.com/filamentphp/filament/tree/4dca05875d56df4bb63d3f6fbce75ee813b8d611).
Its lock still uses CodeMirror 5.65.21. Apply the same CodeMirror patches, then
apply `filament-markdown-strikethrough-5.12.5.patch` to Filament with normal
`git apply`. The earlier zero-context Filament patch lands its early return
outside the `stat[type]` branch on 5.12.5, which disables adding strike
markers to plain text. The version-specific patch keeps that return inside
the struck branch. Prepend the notices in `markdown-editor-5.12.5.js` to the
output.
The stock 5.12.5 component changed, so its replacement has a separate digest
and browser cache key; the 5.12.3/5.12.4 asset remains available.

| Artifact | SHA-256 |
| --- | --- |
| Stock Filament component | `7427006770abe0f4639c53ec34a1014facec67747dc317ce3b43058edbe012c2` |
| Patched Filament build before notices | `559a6e8d66e3f31b04fda86699bcc678bf440e2e40fad9796e38f4e946b23c1b` |
| Packaged component with notices | `69de726ed730d4bb4ba3471bc03a406dd8dc1b06170b1d58990b146fc8aed547` |

The patch covers offscreen measurement after resize, selection join geometry,
offset document iteration, page movement with a collapsed viewport, backward
codepoint deletion, CRLF literal search, normalized backward search offsets,
and cursor movement through a number followed by an adjacent percent sign.
The Filament patch removes the selected strike delimiters while preserving other
formatting and the selection, including across lines.
[Measurement #373](https://github.com/adamgreenwell/kitsune/issues/373) ·
[Selection #374](https://github.com/adamgreenwell/kitsune/issues/374) ·
[Iteration #375](https://github.com/adamgreenwell/kitsune/issues/375) ·
[Page movement #376](https://github.com/adamgreenwell/kitsune/issues/376) ·
[Deletion #377](https://github.com/adamgreenwell/kitsune/issues/377) ·
[CRLF search #378](https://github.com/adamgreenwell/kitsune/issues/378) ·
[Normalized search #379](https://github.com/adamgreenwell/kitsune/issues/379) ·
[Strikethrough #380](https://github.com/adamgreenwell/kitsune/issues/380) ·
[Numeric bidi ordering #372](https://github.com/adamgreenwell/kitsune/issues/372)
