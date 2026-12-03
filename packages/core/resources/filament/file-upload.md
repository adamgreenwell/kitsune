# Filament File Upload

The normal Filament asset publisher writes this replacement at
`js/filament/forms/components/file-upload.js` with a digest suffix on the asset
URL. Filament 5.12.3 and 5.12.4 ship identical stock component bytes. The
replacement applies only to those stock bytes from the installed Forms
package. Node and npm are used to rebuild the checked-in asset.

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

[Upload listeners #359](https://github.com/adamgreenwell/kitsune/issues/359) ·
[Crop metadata #360](https://github.com/adamgreenwell/kitsune/issues/360) ·
[Average colour #361](https://github.com/adamgreenwell/kitsune/issues/361) ·
[Audio preview teardown #362](https://github.com/adamgreenwell/kitsune/issues/362)
