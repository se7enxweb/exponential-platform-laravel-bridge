# Installing the Laravel bridge

> Unreleased: not on Packagist yet. Until the first release the packages install from their public
> GitHub repositories as Composer VCS repositories; the bundle's `docs/install.md` lists them.

```bash
composer require se7enxweb/exponential-platform-multi-kernel-bundle:^5.0
composer require se7enxweb/exponential-platform-laravel-bridge:^5.0   # also its profile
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
