# Filament dropdown teardown

The shared Filament Support script uses Alpine Floating UI for dropdown
positioning, outside clicks, and Escape. The source patch releases the
position observer and window listeners when a dropdown closes or Alpine
destroys the element. It removes the Escape listener with the same capture
option used to register it.

Filament 5.12.3 and 5.12.4 have identical stock Support script bytes and share
one replacement. Versions 5.12.5 through 5.12.7 share the later build. Kitsune matches the installed
script's digest before substituting the packaged asset. The
normal Filament publisher writes it at `js/filament/support/support.js` with
a digest suffix on the script URL.

1. Check out [Alpine Floating UI 3.6.5](https://github.com/awcodes/alpine-floating-ui/tree/153e344c224e5bd46965e767c07bab0e4e16c288).
   Apply `alpine-float-teardown.patch` with `git apply --unidiff-zero`.
   Run `npm ci --ignore-scripts` and `npm run build`.
2. Check out [Filament 5.12.3](https://github.com/filamentphp/filament/tree/632b4ce7c165bfc0eeb61781f06b0c1e8dff3fc6)
   and run `npm ci --ignore-scripts`. Copy Alpine Floating UI's
   `dist/module.esm.js` over
   `node_modules/@awcodes/alpine-floating-ui/dist/module.esm.js`.
3. Run `npm run build:js` in Filament and take
   `packages/support/dist/index.js`. Prepend the checked-in license header,
   which includes notices for Filament and the bundled dependencies. Verify
   the hashes below. Support's generated stylesheet matches stock.

| Artifact | SHA-256 |
| --- | --- |
| Stock Filament Support script | `da5a76e4463c3cc1033df235193f7b7a0dab1a3e0c0562be11fb31cc28503057` |
| Patched Filament build before notices | `79ca311d441ea0cc216599af11d0162a9d3381ec2e84504efd216247cbb27077` |
| Packaged script with notices | `042438f79160ec90be8c225508f64239683bdf03bc8428888b7017f6a6ff0951` |

## Filament 5.12.5

Use the same patched Alpine Floating UI 3.6.5 source from step 1 with
[Filament 5.12.5](https://github.com/filamentphp/filament/tree/4dca05875d56df4bb63d3f6fbce75ee813b8d611).
Copy its rebuilt `dist/module.esm.js` over the locked dependency, run
`npm run build:js`, and prepend the updated notices in `support-5.12.5.js`.
The 5.12.3/5.12.4 asset remains available.

| Artifact | SHA-256 |
| --- | --- |
| Stock Filament Support script | `691f0733450205b4d38bf4e38ab1e5f05662f96caf5eada0480a0f85a64bae08` |
| Patched Filament build before notices | `b25840986325410d147b397ebe4184a333f56e4179d41f8a1dce703db3954964` |
| Packaged script with notices | `f482c3e7c1b273dbeb390540e1da3cce91b514b5b270f418d1611037d5e1aacd` |

[Dropdown window listener cleanup #357](https://github.com/adamgreenwell/kitsune/issues/357)
