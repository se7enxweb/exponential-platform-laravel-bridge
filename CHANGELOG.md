# Changelog

## Unreleased (5.x)

Nothing is released yet. The first release of this branch will be `5.0.0.0`; same code as `6.x`, on Synergy 7.4 and PHP 8.3+.

- Added: In-process Laravel kernel with lazy boot, environment kept inside the state guard,
  platform cookies filtered out, mount prefix stripping and exception bootstrapper detached.
- Added: Kernel factory and step provider registered with the Multi-Kernel Bridge.
- Added: kernel:add steps for in-process (Composer require, skeleton, APP_KEY file) and proxy mode
  (own Composer project, companion middleware, PHP-FPM pool, signing key file).
- Added: Companion middleware and standalone assertion check for proxy mode.
- Updated: Requires the laravel profile package
  (`se7enxweb/exponential-platform-multi-kernel-profile-laravel`), whose version lifecycle
  kernel:add follows; it conflicts with laravel/framework 14.0 and later, so an update cannot move
  the core past the versions decision 11 covers.
- Added: kernel:remove steps for the instance's own database and a companion outside the project;
  PHPStan level 8 and the coding standard in CI; install guide (docs/install.md) and upgrade notes
  (UPGRADE.md).
