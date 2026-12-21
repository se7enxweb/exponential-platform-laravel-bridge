# Upgrade notes

This branch is released as `1.0.0.0` (2026-12-21); later fixes count the last position.

## Development builds (before the first release)

- The bridge now requires its profile package (`se7enxweb/exponential-platform-multi-kernel-profile-laravel`);
  Composer installs it from Packagist with the bridge.
- `laravel/framework` 14.0 and later conflict with this branch (decision 11).
- `exponential:kernel:remove --purge` takes the bridge's data too (see `docs/install.md`).

## Moving to the next platform line

Require the next major of the bundle and of this bridge in the same Composer run, clear the cache
and run `exponential:kernel:doctor`; it reports an instance whose mode the new line would choose
differently, and how to change it.
