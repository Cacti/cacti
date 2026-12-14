# Front-end JavaScript build

The third-party JavaScript libraries under `include/js/` are pinned in the
repository-root `package.json` and sourced from npm so that Dependabot can track
them and raise security alerts.

Unlike the `develop` branch, the 1.2.x branch keeps the generated files under
`include/js/` committed to the tree, so a source checkout works without running
npm. When a pinned version changes (for example from a Dependabot pull request),
regenerate and commit the affected asset:

```
npm ci             # installs the pinned versions and runs the build (postinstall)
npm run build:js   # or run the sync explicitly
```

`build/sync-js.mjs` copies the upstream dist files into `include/js/`.

## What is managed here

jquery, jstree, billboard.js, d3, DOMPurify, pace-js, screenfull, select2 and the
tablesorter files (core, widgets, pager) are copied from npm by `sync-js.mjs`.

`pace-js` and `tablesorter` each carry a one-line local fix applied through
`patch-package` from `patches/pace-js+1.3.1.patch` and
`patches/tablesorter+2.32.0.patch`.

`screenfull` is pinned to 5.2.0, the last non-ESM (UMD) release, so it loads as a
classic `<script>` without transpilation.

`jquery-ui` is intentionally not npm managed because the committed
`include/js/jquery-ui.js` keeps a `$.uiBackCompat = true;` build that the
upstream dist omits.

The `javascript-contracts` job in `.github/workflows/syntax.yml` runs a clean
`npm ci` and fails when the regenerated files differ from the committed ones,
and `tests/js/bundled_asset_map.test.js` fails when a package declared in
`package.json` has no entry in the sync map.

Only Cacti's own themed CSS for jquery-ui and jstree remains hand-maintained;
those are Cacti theme assets, not upstream library files.
