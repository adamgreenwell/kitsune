# Filament Rich Editor

Kitsune replaces qualified stock Rich Editor components from Filament 5.12.3
through 5.12.7 when the installed path and stock digest match. Versions 5.12.3
and 5.12.4 share one replacement. Versions 5.12.5 through 5.12.7 share the later build. The Filament asset
publisher uses the existing path and adds the new SHA-256 prefix to its URL.

1. Start with [Filament v5.12.3](https://github.com/filamentphp/filament/tree/v5.12.3)
   at `632b4ce7c165bfc0eeb61781f06b0c1e8dff3fc6`. Apply
   `filament-rich-editor-dependencies.patch` with `git apply --unidiff-zero`.
   Install the resulting lock with `npm ci`. It pins Tiptap 3.35.0 and its
   compatible ProseMirror packages. That release includes the image
   resizer's update listener cleanup.
2. Apply `tiptap-closest-attributes.patch` to
   [Tiptap v3.35.0](https://github.com/ueberdosis/tiptap/tree/v3.35.0) at
   `5bd25988b47578133c6f19b6e29b92018cd17c4c`. Use the patched
   `NodePos.closest` implementation in the installed
   `node_modules/@tiptap/core/dist/index.js`. Keep the rest of the
   locked package's bytes.
3. Apply `prosemirror-tables-rowspan.patch` to the maintained
   [ProseMirror Tables](https://github.com/ProseMirror/prosemirror-tables)
   source at `eb522f25959a1e4515a4ff5ce7e3a939f19c55e9`. Update the matching
   `clipCells` calculation in
   `node_modules/prosemirror-tables/dist/index.js` using the patch. The
   installed 1.8.5 build still contains the original calculation.
4. Run `npm run build:js` in Filament. Take
   `packages/forms/dist/components/rich-editor.js` and prepend the notices
   for Filament and each dependency to which esbuild attributes bytes.
   The checked-in file groups packages that have identical notices.

| Artifact | SHA-256 |
| --- | --- |
| Stock Filament component | `31462fc7e681b09d3612a653e21871b8601b56ff7b811fcf8f0650be7191d0fd` |
| Patched Filament build before notices | `8b925d206c2824e02fa9b316bb9e8fd297a379ed992f66b119e82563d3aeae68` |
| Packaged component with notices | `5122f7020fe6af15ce51e14821758dcf97dcd68cc63c4693caf614625bb16684` |

## Filament 5.12.5

Start from [Filament 5.12.5](https://github.com/filamentphp/filament/tree/4dca05875d56df4bb63d3f6fbce75ee813b8d611)
and run `npm ci --ignore-scripts`. Its lock already contains Tiptap 3.35.1,
which retains the image resizer cleanup, so do not apply the old
`filament-rich-editor-dependencies.patch`. Apply `tiptap-closest-attributes.patch`
to [Tiptap 3.35.1](https://github.com/ueberdosis/tiptap/tree/4ada1359eb258ef4c3da2da605210b7afe9ec06c)
and transplant its `NodePos.closest` change into the locked
`@tiptap/core/dist/index.js`. The same `prosemirror-tables-rowspan.patch`
applies to the ProseMirror Tables 1.8.5 source from step 3; update only its
`clipCells` calculation in the locked ESM file. Run `npm run build:js` and
prepend the updated bundled notices in `rich-editor-5.12.5.js`. The
5.12.3/5.12.4 asset remains available.

| Artifact | SHA-256 |
| --- | --- |
| Stock Filament component | `2154c493ad44edd88533c5495493e6e7fc4c160b3e4479d344bedf59997ff703` |
| Patched Filament build before notices | `bc4aea993c68dff738f5c82d017bb8f61b5198df83df4545ef58406908721482` |
| Packaged component with notices | `ef40a13f62be2612a6dd965f7347dafa10cc725547332769efccfd3097788f48` |

[Ancestor matching #381](https://github.com/adamgreenwell/kitsune/issues/381) ·
[Resizer listeners #382](https://github.com/adamgreenwell/kitsune/issues/382) ·
[Pasted row spans #383](https://github.com/adamgreenwell/kitsune/issues/383)
