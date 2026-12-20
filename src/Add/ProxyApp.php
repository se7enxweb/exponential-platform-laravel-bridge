<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Laravel\Add;

/**
 * What a proxied Laravel application needs besides its Composer project (created without its
 * scripts, so without .env and APP_KEY): the companion middleware registered in bootstrap/app.php,
 * an .env with its APP_KEY and file-based session and cache (no database needed to serve), and
 * writable storage for the pool's user.
 */
final class ProxyApp
{
    public const MARKER = '// exponential-multi-kernel';

    /** Prepends the companion middleware in bootstrap/app.php; returns false when it was there already. */
    public static function registerMiddleware(string $bootstrapFile): bool
    {
        $code = (string) file_get_contents($bootstrapFile);
        if (false !== strpos($code, 'VerifyExponentialIdentity')) {
            return false;
        }
        if (!preg_match('/->withMiddleware\(function \(Middleware \$middleware\)(?:: void)? \{\n/', $code, $m, PREG_OFFSET_CAPTURE)) {
            throw new \RuntimeException(sprintf('%s has no ->withMiddleware(function (Middleware $middleware) { ... }) block to register the companion in.', $bootstrapFile));
        }
        $at = $m[0][1] + \strlen($m[0][0]);
        $line = '        $middleware->prepend(\\App\\Http\\Middleware\\VerifyExponentialIdentity::class); ' . self::MARKER . "\n";
        file_put_contents($bootstrapFile, substr($code, 0, $at) . $line . substr($code, $at));

        return true;
    }

    /** Writes .env from .env.example (or from scratch) with the APP_KEY and file session and cache. */
    public static function writeEnv(string $app, string $appKey, string $url): void
    {
        $env = $app . '/.env';
        if (is_file($env)) {
            return;
        }
        $base = is_file($app . '/.env.example') ? (string) file_get_contents($app . '/.env.example') : '';
        $set = [
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_KEY' => $appKey,
            'APP_URL' => $url,
            'SESSION_DRIVER' => 'file',
            'CACHE_STORE' => 'file',
            'LOG_CHANNEL' => 'single',
        ];
        foreach ($set as $key => $value) {
            $line = $key . '=' . $value;
            $base = preg_match('/^' . $key . '=.*$/m', $base) ? (string) preg_replace('/^' . $key . '=.*$/m', $line, $base) : rtrim($base) . "\n" . $line . "\n";
        }
        file_put_contents($env, ltrim($base));
        chmod($env, 0640);
    }

    /** Gives storage/ and bootstrap/cache to the pool's user (only possible, and only done, as root). */
    public static function giveStorageTo(string $app, string $user): void
    {
        if (!\function_exists('posix_geteuid') || 0 !== posix_geteuid()) {
            return;
        }
        foreach (['storage', 'bootstrap/cache', '.env'] as $path) {
            $full = $app . '/' . $path;
            if (!file_exists($full)) {
                continue;
            }
            $items = is_dir($full) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($full, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) : [];
            @chown($full, $user);
            foreach ($items as $item) {
                @chown($item->getPathname(), $user);
            }
        }
    }
}
