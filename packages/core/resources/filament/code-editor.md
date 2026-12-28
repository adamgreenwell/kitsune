# Filament Code Editor

Kitsune replaces qualified stock Code Editor components from Filament 5.12.3
through 5.12.7 when the installed path and digest match. Versions 5.12.3 and
5.12.4 share one replacement. Versions 5.12.5 through 5.12.7 share the later build. The Filament publisher
writes the replacement to the same public path and adds its SHA-256 prefix to
the asset version. Code Editor settings and the available language extensions
use the same Filament API.

1. Check out [Filament v5.12.3](https://github.com/filamentphp/filament/tree/v5.12.3)
   and install its locked JavaScript dependencies.
2. Check out [CodeMirror View 6.43.0](https://code.haverbeke.berlin/codemirror/view)
   at `24f7c9c165318f59291e5534b72a82a42641d193`. Run its normal
   `npm run prepare` build once before and once after applying
   `codemirror-view-rectangular-selection.patch` and
   `codemirror-hover-bidi.patch` with `git apply --unidiff-zero`. The build used `@codemirror/buildhelper` 1.0.2, `@marijn/buildtool` 1.2.1,
   TypeScript 5.9.3 and Rollup 4.69.2.
3. Compare the complete generated `rectangleFor` function and `startHover`
   method with the installed `node_modules/@codemirror/view/dist/index.js`
   before patching. Replace those two sections with their patched output.
4. Check out [CodeMirror Commands 6.10.3](https://code.haverbeke.berlin/codemirror/commands)
   at `6f83cb93abc81cb13993ce4805aafce45bfe2853`. Build it with `npm run prepare`
   before and after applying `codemirror-command-ranges.patch` with
   `git apply --unidiff-zero`. Compare the original generated `moveLine` and
   `newlineAndIndent` functions to the installed
   `node_modules/@codemirror/commands/dist/index.js` and replace those sections
   with their patched output. Keep the remaining bytes from the locked
   packages for both CodeMirror modules.
5. Check out [Lezer PHP 1.0.5](https://code.haverbeke.berlin/lezer/php) at
   `af2a40d0f39ed8e4f1a835a4c1d74e39d70dbc26`. Apply
   `lezer-php-digits-source.patch` with `git apply --unidiff-zero` and run the
   package build. Copy its generated `dist/index.js` into the matching
   Filament dependency path. The generated file differs from the installed
   package in the two corrected digit bounds.
6. Replace Filament's installed `@codemirror/autocomplete` 6.20.2 package
   with the published 6.20.4 package. This release retains the result returned
   by a completion's map callback. Verify the package's npm integrity
   `sha512-yF8RhOf2SXlg00+qtupzLhrglcas61boqaONiNcbPIebHCpJocpqTBA6dyrtUrQO47hqyTdeob/3XnYilT7TaQ==`.
7. Build [Lezer HTML 1.3.13](https://github.com/lezer-parser/html/tree/36d7e20ef97982ed97e27ab63151326b8ed2ba53)
   after applying `lezer-html-own-optional-close.patch` with
   `git apply --unidiff-zero`. Replace the released
   `tagStart` tokenizer in `dist/index.js` with the corresponding rebuilt
   tokenizer. The clean source build's tokenizer matches the released
   tokenizer before applying the patch. The npm package integrity is
   `sha512-oI7n6NJml729m7pjm9lvLvmXbdoMoi2f+1pwSDJkl9d68zGr7a9Btz8NdHTGQZtW2DA25ybeuv/SyDb9D5tseg==`.
8. Use the published `@codemirror/lang-html` 6.4.12 package, npm integrity
   `sha512-pw2ReWKUqSkbvh76RAT4NYxiogRu+PWkR2ukAwO9uOgrm8uipkzjtKKtNpyeAQwHOqxEeSvAXZ6vr3AfyB9y/w==`.
   Apply `codemirror-html-own-attribute-options.patch` to its
   [maintained source](https://code.haverbeke.berlin/codemirror/lang-html.git)
   at `de1fbd825c6f5b2a3d4c7a6bceba328b8e4ad036` with
   `git apply --unidiff-zero`. Install its build
   dependencies and run `npm run prepare`. Replace the released
   `completeAttrValue` function in `dist/index.js` with the patched
   function. The unmodified source build's function matches the released
   function. Keep the remaining released bytes in both packages.
9. Run `npm run build:js` in Filament and take
   `packages/forms/dist/components/code-editor.js`. Prepend the license
   notices for Filament and each dependency that esbuild reports as
   contributing bytes to the bundle. The notices in the checked-in file
   group packages with identical license text.

| Artifact | SHA-256 |
| --- | --- |
| Stock Filament component | `158e20e29925487a50f0b46701dc445b23a8dc543c3c350c945d6d31077a000d` |
| Patched Filament build before notices | `b6cdbb444e05d438e57825c3beadf78d39f3092b0c71367a6029074563e02743` |
| Packaged component with notices | `b39551fca22e96675addf265baea987d8cb613f8009ea9b94ca32978664e983a` |

## Filament 5.12.5

Start from [Filament 5.12.5](https://github.com/filamentphp/filament/tree/4dca05875d56df4bb63d3f6fbce75ee813b8d611)
and run `npm ci --ignore-scripts`. Its locked autocomplete is already 6.20.4,
and its HTML parser and language packages remain 1.3.13 and 6.4.12, so steps
6–8 above still apply. Its JavaScript lock also includes
`@codemirror/streamparser` 6.0.0; the packaged notice covers it.

For the changed packages, apply the same source patches to CodeMirror View
6.44.2 at `139478818ccfd18b2625d3b6a7e5449087065225`, Commands 6.11.2 at
`2d2511920a7201ba65e3a9d86e5bd941aef8dc25`, and Lezer PHP 1.0.6 at
`5222344cf05e15c86d5bd480e2d523e611a30be5`. Build the unmodified and
patched sources. The unmodified Commands and PHP ESM files match the locked
npm files byte for byte, so their patched ESM files can replace those two
dependencies. The unmodified View build differs from the locked npm file in
unrelated generated syntax; transplant only the patched `rectangleFor` and
`startHover` sections after matching their original contents. Likewise,
transplant only the patched HTML tokenizer and attribute-completion sections
from steps 7–8. Keep all other bytes from Filament's locked dependencies.

Run `npm run build:js` and prepend the updated bundled notices in
`code-editor-5.12.5.js`. The 5.12.3/5.12.4 asset remains available.

| Artifact | SHA-256 |
| --- | --- |
| Stock Filament component | `502311c9f5cccfe9cbdd61b40782e800ef5279aa5e94ec01ba299bf00c5a0f32` |
| Patched Filament build before notices | `c062af97991e21acd5fed49c9cde2c058331a0558dcbca7d2bdadb77cdd62d0c` |
| Packaged component with notices | `cbe7aff84576f8f7705ffac9098115a087b9f4930adafee6324c86b71fc03c7f` |

[Rectangular selection #364](https://github.com/adamgreenwell/kitsune/issues/364) ·
[PHP hex escapes and heredoc labels #371](https://github.com/adamgreenwell/kitsune/issues/371) ·
[Mapped autocomplete #368](https://github.com/adamgreenwell/kitsune/issues/368) ·
[RTL hover #365](https://github.com/adamgreenwell/kitsune/issues/365) ·
[Line-local split #366](https://github.com/adamgreenwell/kitsune/issues/366) ·
[Move-line selection #367](https://github.com/adamgreenwell/kitsune/issues/367)

[HTML optional close rules #369](https://github.com/adamgreenwell/kitsune/issues/369) ·
[HTML attribute values #370](https://github.com/adamgreenwell/kitsune/issues/370)
