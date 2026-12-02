# Filament Code Editor

Kitsune replaces the stock Code Editor component from Filament 5.12.3 and
5.12.4 when its installed path and digest match. The normal Filament publisher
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
7. Run `npm run build:js` in Filament and take
   `packages/forms/dist/components/code-editor.js`. Prepend the license
   notices for Filament and each dependency that esbuild reports as
   contributing bytes to the bundle. The notices in the checked-in file
   group packages with identical license text.

| Artifact | SHA-256 |
| --- | --- |
| Stock Filament component | `158e20e29925487a50f0b46701dc445b23a8dc543c3c350c945d6d31077a000d` |
| Patched Filament build before notices | `e0826925c26bd5bf5f9d9f05ea84897a33c42bd1db3b463829b627defa59107c` |
| Packaged component with notices | `41b42fb5aec673377a82bc97d6442a2175761a44a2f0bc1e9e644514a068a60a` |

[Rectangular selection #364](https://github.com/adamgreenwell/kitsune/issues/364) ·
[PHP hex escapes and heredoc labels #371](https://github.com/adamgreenwell/kitsune/issues/371) ·
[Mapped autocomplete #368](https://github.com/adamgreenwell/kitsune/issues/368) ·
[RTL hover #365](https://github.com/adamgreenwell/kitsune/issues/365) ·
[Line-local split #366](https://github.com/adamgreenwell/kitsune/issues/366) ·
[Move-line selection #367](https://github.com/adamgreenwell/kitsune/issues/367)
