# Vendored: plugin-update-checker 5.7

This directory is an unmodified copy of
[YahnisElsts/plugin-update-checker](https://github.com/YahnisElsts/plugin-update-checker)
at tag `v5.7` (MIT licence, see `license.txt`), plus this file.

Source archive: `https://github.com/YahnisElsts/plugin-update-checker/archive/refs/tags/v5.7.zip`
SHA-256: `3d4b06e5ea5122b444f45638a6fbb12c9ecaa73450c5598251640c6f11eee73c`

## Why it is committed

It used to be downloaded when the release zip was built and was ignored by git.
That made every copy of the plugin that did not come from the built zip unable
to update itself: a development checkout, and — worse — GitHub's automatic
source archive, which is what a site running v1.1.1 or older downloads when it
updates. Such a site updated once and then never saw another release.

With the library in the repository, every archive of every tag can update
itself, and a release no longer depends on a download succeeding.

## Updating it

Replace the directory with the new upstream tag's contents, update the version
and checksum above, and keep this file. Do not edit the library's own files:
`blt-optimized.php` reads everything it needs through the library's public API.
