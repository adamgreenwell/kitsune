# Filament File Upload

The normal Filament asset publisher writes this replacement at
`js/filament/forms/components/file-upload.js` with a digest suffix on the asset
URL. Filament 5.12.3 and 5.12.4 share one replacement; 5.12.5 has a separate
build. The replacement applies only when the installed Forms package's stock
digest matches a qualified version. Node and npm rebuild the checked-in assets.

1. Check out [FilePond 4.32.12](https://github.com/pqina/filepond/tree/315f6f67f6efd72ce67ee8ab2bc937deea71a265).
   Apply `filepond-build-lock.patch`, then apply `filepond-listeners.patch`
   with `git apply --unidiff-zero`. The lock patch fills in the upstream
   checkout's missing test dependency. Run `npm ci --ignore-scripts`,
   `npm run scripts`, and `npx jest --runInBand`.
2. Check out [Image Crop 2.0.6](https://github.com/pqina/filepond-plugin-image-crop/tree/8af1574e000d38a8a43eab385f9dfc14ba7dd1a8)
   and [Image Preview 4.6.12](https://github.com/pqina/filepond-plugin-image-preview/tree/6170fd77d57b0792e5cacd94722f723e042cb212).
   Apply the respective `filepond-image-crop.patch` and
   `filepond-image-preview.patch` with `git apply --unidiff-zero` in those
   checkouts. Run `npm ci --ignore-scripts` in both. Run `npm run build` in
   Image Crop and `npm run scripts` in Image Preview.
3. Check out [Filament 5.12.3](https://github.com/filamentphp/filament/tree/632b4ce7c165bfc0eeb61781f06b0c1e8dff3fc6).
   Apply `filament-media-preview.patch` with `git apply --unidiff-zero`.
   Run `npm ci --ignore-scripts`. Copy the three rebuilt `dist/*.esm.js`
   files over the corresponding FilePond, Image Crop, and Image Preview
   dependency files under `node_modules`.
4. Run `npm run build:js` and take
   `packages/forms/dist/components/file-upload.js`. Prepend the checked-in
   license header, which includes the Filament source and bundled dependency
   notices. Use the component hashes below to verify the result.

Filament's adapter imports the FilePond 4 locale modules and stylesheet,
and the preview plugins declare compatibility with FilePond 4. FilePond
5.0.3 changes those entry points. This build retains the adapter's locked
dependencies and fixes the existing upload lifecycle. Cancelling an upload
now rejects the pending FilePond `processFile()` promise. Filament's adapter
uses FilePond's event and server callbacks for uploads.

| Artifact | SHA-256 |
| --- | --- |
| Stock Filament component | `4282a7d6e33809d18634859240b7502c9cbef51dd588567dd6d5adbcccf3f9db` |
| Patched Filament build before notices | `7bfc73a2d8e7e0f02324f62e05a1115cf8a24fe2d284b3b677032a0b8cf4762e` |
| Packaged component with notices | `78eabf30aa420ee142dd5ed310f2eb09ed7ed320e96f6f7c766d16ba4626d161` |

## Filament 5.12.5

Use [Filament 5.12.5](https://github.com/filamentphp/filament/tree/4dca05875d56df4bb63d3f6fbce75ee813b8d611)
and its locked JavaScript packages. FilePond is 4.32.15. Its published npm
package identifies source commit `d3c228837bc09c258ee9407ece2bd449a6f311b3`;
the source and `package.json` say 4.32.15, although its lockfile still says
4.32.12. A clean `npm ci --ignore-scripts` and `npm run scripts` at that
commit reproduced the published 4.32.15 ESM and UMD bytes exactly. The old
`filepond-build-lock.patch` is unnecessary because the missing test dependency
is present. Apply `filepond-listeners.patch`, run `npx jest --runInBand` and
`npm run scripts`. The 61 tests passed in this build.

Use the same Image Crop 2.0.6 and Image Preview 4.6.12 sources and patches
from steps 2–3, and apply `filament-media-preview.patch` to the 5.12.5 source.
Replace only the three patched ESM dependency files in Filament's
`node_modules`, run `npm run build:js`, and prepend the updated notices in
`file-upload-5.12.5.js`. The 5.12.3/5.12.4 asset remains available.

| Artifact | SHA-256 |
| --- | --- |
| Stock Filament component | `afef87793128047cc1b6a253f83e01abc6284d4b664c6c127bfba5ca33faf2ad` |
| Patched Filament build before notices | `9e773e05632ad2672c343ee4b755fa02178d7d3eebd825d08adb21cb90ec4a39` |
| Packaged component with notices | `21495fce267552ce38c83a8e6236c4cbf04399dc86374d8bdb69a17f136ac569` |

[Upload listeners #359](https://github.com/adamgreenwell/kitsune/issues/359) ·
[Crop metadata #360](https://github.com/adamgreenwell/kitsune/issues/360) ·
[Average colour #361](https://github.com/adamgreenwell/kitsune/issues/361) ·
[Audio preview teardown #362](https://github.com/adamgreenwell/kitsune/issues/362)
