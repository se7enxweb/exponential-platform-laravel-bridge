<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Laravel\Remove;

use Exponential\MultiKernel\Add\AddStep;
use Exponential\MultiKernel\Laravel\Add\ProxyApp;
use Exponential\MultiKernel\Remove\MoveIntoBackup;
use Exponential\MultiKernel\Remove\OwnDatabase;
use Exponential\MultiKernel\Remove\RemoveContext;
use Exponential\MultiKernel\Remove\RemoveStepProviderInterface;

/**
 * Laravel's part of `exponential:kernel:remove --purge`:
 *
 * - its database, as the application's .env names it (DB_CONNECTION mysql or mariadb): every
 *   table (DB_PREFIX, when set, narrows it) is dumped into the backup, then dropped. A SQLite file
 *   inside the application moves with it; other drivers are left alone and named in the plan.
 * - when the application is outside the project: the companion middleware is unregistered from
 *   bootstrap/app.php (the file is backed up first) and its two classes move into the backup.
 *
 * PHP 7.4 syntax: every branch.
 */
final class LaravelRemoveSteps implements RemoveStepProviderInterface
{
    public const MIDDLEWARE = ['VerifyExponentialIdentity', 'AssertionCheck'];

    public function supports(string $kernel): bool
    {
        return 'laravel' === $kernel;
    }

    public function describe(RemoveContext $context): array
    {
        $context->tablesHandled = true;
        $env = self::env($context);
        $lines = OwnDatabase::describe($context, self::dsn($env), (string) ($env['DB_PREFIX'] ?? ''), 'Laravel database');
        if (self::companionOutside($context)) {
            $lines[] = 'Laravel companion middleware in ' . $context->root() . ' (outside the project)';
        }

        return $lines;
    }

    public function removeSteps(RemoveContext $context): array
    {
        $env = self::env($context);
        $connection = strtolower((string) ($env['DB_CONNECTION'] ?? ''));
        $steps = [];
        if (\in_array($connection, ['mysql', 'mariadb'], true)) {
            $steps = OwnDatabase::steps($context, self::dsn($env), (string) ($env['DB_PREFIX'] ?? ''), 'Laravel database');
        } elseif ('' !== $connection) {
            $context->notes[] = sprintf('Laravel database (%s): %s', $connection, 'sqlite' === $connection
                ? 'the database file moves with the application when it is inside the project; otherwise it stays.'
                : 'not MySQL/MariaDB; back it up and empty it by hand.');
        }
        if (self::companionOutside($context)) {
            $app = $context->root();
            $bootstrap = $app . '/bootstrap/app.php';
            $saved = $context->backupDir . '/companion/bootstrap-app.php';
            $steps[] = new AddStep(
                'companion',
                sprintf('unregister the companion middleware from %s (backed up first) and move its classes into the backup', $bootstrap),
                ['file' => $bootstrap, 'backup' => $saved],
                static function () use ($bootstrap, $saved): void {
                    if (!is_file($bootstrap)) {
                        return;
                    }
                    if (!is_dir(\dirname($saved)) && !mkdir(\dirname($saved), 0700, true) && !is_dir(\dirname($saved))) {
                        throw new \RuntimeException('Cannot create ' . \dirname($saved));
                    }
                    if (!copy($bootstrap, $saved)) {
                        throw new \RuntimeException('Cannot back up ' . $bootstrap);
                    }
                    $code = (string) file_get_contents($bootstrap);
                    file_put_contents($bootstrap, (string) preg_replace('/^.*' . preg_quote(ProxyApp::MARKER, '/') . '\n/m', '', $code));
                },
                static function () use ($bootstrap, $saved): void {
                    if (is_file($saved)) {
                        copy($saved, $bootstrap);
                    }
                },
            );
            $moves = [];
            foreach (self::MIDDLEWARE as $class) {
                $moves[$app . '/app/Http/Middleware/' . $class . '.php'] = 'companion/' . $class . '.php';
            }
            $step = MoveIntoBackup::step($context, 'middleware', 'move the companion middleware classes into the backup', $moves);
            if (null !== $step) {
                $steps[] = $step;
            }
        }

        return $steps;
    }

    /**
     * The application's .env, plain KEY=value lines (quotes removed, no interpolation).
     *
     * @return array<string, string>
     */
    public static function env(RemoveContext $context): array
    {
        $file = $context->root() . '/.env';
        $out = [];
        if ('' === $context->root() || !is_file($file)) {
            return $out;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$/', $line, $m)) {
                $value = $m[2];
                if (\strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
                    $value = substr($value, 1, -1);
                }
                $out[$m[1]] = $value;
            }
        }

        return $out;
    }

    /** @param array<string, string> $env */
    private static function dsn(array $env): ?string
    {
        if (!\in_array(strtolower((string) ($env['DB_CONNECTION'] ?? '')), ['mysql', 'mariadb'], true) || '' === (string) ($env['DB_DATABASE'] ?? '')) {
            return null;
        }
        $pass = (string) ($env['DB_PASSWORD'] ?? '');

        return sprintf(
            'mysql://%s%s@%s:%d/%s',
            rawurlencode((string) ($env['DB_USERNAME'] ?? '')),
            '' !== $pass ? ':' . rawurlencode($pass) : '',
            (string) ($env['DB_HOST'] ?? '127.0.0.1'),
            (int) ($env['DB_PORT'] ?? 3306),
            rawurlencode((string) $env['DB_DATABASE']),
        );
    }

    private static function companionOutside(RemoveContext $context): bool
    {
        $file = $context->root() . '/app/Http/Middleware/VerifyExponentialIdentity.php';

        return '' !== $context->root() && is_file($file) && !$context->insideProject($file);
    }
}
