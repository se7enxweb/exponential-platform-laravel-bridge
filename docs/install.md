# Installing the Laravel bridge

> **Migrating an existing site or installing a new one?** Start with [Which path are you on?](../README.md#which-path-are-you-on) in the README: Path A (an existing site: behind the MKB, then its content imported into Exponential with SQLi Import, then optionally pure Exponential) and Path B (a new site installation).

> On Packagist: each line branch has its own release series (`1.2.0.0` here, released 2026-12-21;
> later fixes count the last position). The branch head stays available as `4.x-dev`.

```bash
composer require se7enxweb/exponential-platform-multi-kernel-bundle:~1.2.0.0
composer require se7enxweb/exponential-platform-laravel-bridge:~1.2.0.0   # also its profile
bin/console exponential:kernel:doctor
```

The bridge's major follows the bundle's (one per platform line). It requires its profile package,
`se7enxweb/exponential-platform-multi-kernel-profile-laravel`, whose version lifecycle
`kernel:add` follows, and never Laravel itself: `kernel:add` installs Laravel for the site that asks.

```bash
bin/console exponential:kernel:add laravel --kernel-version=13 --name=shop --path=/shop --dry-run
bin/console exponential:kernel:add laravel --kernel-version=13 --name=shop --path=/shop --pool-user=shop --apply-system --yes
```

The plan names the environment variables to set (database credentials, signing key file); no
secret is written into the configuration. `bin/console exponential:kernel:add --help` lists the
options; bridge settings go through `--set key=value`.

## Removing an instance

```bash
bin/console exponential:kernel:remove <name> --yes                                  # registration only
bin/console exponential:kernel:remove <name> --purge --yes --confirm-name=<name>     # data too, backed up first
```

The tables of the database the application's `.env` names (MySQL/MariaDB; `DB_PREFIX` narrows it) are dumped into the backup, then dropped; other drivers are named in the plan and left alone. An application outside the project gets its middleware unregistered from `bootstrap/app.php` (backed up first).
