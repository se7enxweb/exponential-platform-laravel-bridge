# Exponential Platform Laravel bridge

Laravel inside Exponential Platform: Laravel 11 to 13 in-process on DXP 5.x and 6.x, proxied with its own PHP-FPM pool on every line. Signed identity middleware, artisan and the scheduler through exponential:kernel:run, cache tags and invalidation shared with the platform, conformance tested.

`se7enxweb/exponential-platform-laravel-bridge` adds Laravel 11, 12 and 13 to the Exponential
Platform Multi-Kernel Bridge (MKB, `se7enxweb/exponential-platform-multi-kernel-bundle`).

> **Status:** released as `1.4.0.0` (2026-12-21; later fixes count the last position, `1.4.0.1`); the
> branch head is on Packagist as `6.x-dev`. Branch `6.x` targets
> Exponential Platform DXP 6.x (Synergy 8.2, PHP 8.4+), where Laravel 13 runs in-process
> (WP0 gate passed) and Laravel 11 and 12 are proxied.

Install guide: [`docs/install.md`](docs/install.md). Upgrade notes: [`UPGRADE.md`](UPGRADE.md).

This package never requires Laravel (it is a dev dependency for the tests only).

## Modes

**In-process** (`Kernel\LaravelKernel`): the application is created from its `bootstrap/app.php`
on first use and every request runs inside the bundle's `StateGuard`. Laravel's environment
(APP_KEY, APP_ENV ...) exists only inside the guard; platform session and login cookies never reach
Laravel; Laravel's exception bootstrapper is detached after each request.

Not next to an in-process WordPress: Laravel's helpers are Composer "files" autoloads, loaded on
every request, so WordPress fails with "Cannot redeclare __()" (found in WP0). The collision scanner
moves the newer instance to proxy; a proxied Laravel always has its own Composer project.

**Proxy**: Laravel in its own Composer project and PHP-FPM pool. The companion middleware
(`companion/VerifyExponentialIdentity.php`, standalone, copied into `app/Http/Middleware`) verifies
the platform's signed identity, refuses replays across the pool through Laravel's cache, and sets
the linked user for the request.

## kernel:add

`exponential:kernel:add laravel` plans and applies (`Add\LaravelAddSteps`):

- in-process: `composer require laravel/framework --no-scripts` (restored if it fails), an
  application skeleton under `laravel/<name>`, an APP_KEY file;
- proxy: `composer create-project laravel/laravel --no-scripts` into `laravel/<name>`, the
  companion, the PHP-FPM pool under `var/multi-kernel/system/<name>/`, the signing key file.

Secrets are files under `var/multi-kernel/secrets/` (0640), referenced through environment
variables the command names; never values in configuration.

## Tests

```bash
vendor/bin/phpunit
```

CI checks out the bundle and the profile from their public GitHub repositories.

## Code quality

PHPStan level 8 (`phpstan.neon.dist`) and the Symfony coding standard
(`.php-cs-fixer.dist.php`), both in CI next to the tests.

## License

GPL-2.0-or-later. See `LICENSE`.
