# Filament Markdown editor

The generated component replaces the matching stock Markdown asset from
Filament. Versions 5.12.3 and 5.12.4 have the same stock asset bytes. The normal
Filament publisher copies the replacement into the same public path. The URL
includes the new file's SHA-256 prefix, so publishing it also changes the
browser cache key. Host-provided assets and upstream builds with different
bytes keep their registrations. The repository test flags an upstream asset
change so maintainers can verify the fixes on the next build or retire the
replacement when Filament carries them.

The build starts from [Filament v5.12.3](https://github.com/filamentphp/filament/tree/v5.12.3)
and [CodeMirror 5.65.21](https://github.com/codemirror/codemirror5/tree/5.65.21)
at commit `24ee74bbf433e8d484097a6ea421818a621ca13c`. Apply
`codemirror-editor-correctness.patch` to CodeMirror with `git apply --unidiff-zero`,
install its build dependencies, then run `npm run build`. In the Filament checkout, install the
locked JavaScript dependencies and copy the resulting CodeMirror
`lib/codemirror.js` into `node_modules/codemirror/lib/`. Run
`npm run build:js`. The replacement is
`packages/forms/dist/components/markdown-editor.js` with the Filament,
CodeMirror and EasyMDE MIT notices followed by the unmodified build output.
These tools are needed only to rebuild the checked-in asset.

| Artifact | SHA-256 |
| --- | --- |
| Stock Filament component | `29d131ef50287d5e9c62f166dc15802e1553a9bcaa03e61c4ff705d30668c26b` |
| Patched Filament build before notices | `3db1d55d92849d46d3e4407dc4d1bd3b47bc0fe7e80c7172f5e1c8babec259b4` |
| Packaged component with notices | `a0cfb9e47abb06a73ac33f73955ab4a6e4e4cb169f43816014f527eb6c5805c9` |

The patch covers offscreen measurement after resize, selection join geometry,
offset document iteration and page movement with a collapsed viewport.
[Measurement #373](https://github.com/adamgreenwell/kitsune/issues/373) ·
[Selection #374](https://github.com/adamgreenwell/kitsune/issues/374) ·
[Iteration #375](https://github.com/adamgreenwell/kitsune/issues/375) ·
[Page movement #376](https://github.com/adamgreenwell/kitsune/issues/376)
