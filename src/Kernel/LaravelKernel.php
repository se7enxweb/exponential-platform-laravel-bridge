<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Laravel\Kernel;

use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\Proxy\RoutePath;
use Exponential\MultiKernel\Runtime\StateGuard;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request as LaravelRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A Laravel application running inside the platform's PHP process (WP0 gate passed for Laravel 13
 * on 6.x).
 *
 * - Lazy: the application is created from its `bootstrap/app.php` on first use.
 * - Laravel's environment (APP_KEY, APP_ENV, DB_*, ...) is set only inside the guard: the platform
 *   uses some of the same names, and it never sees Laravel's values.
 * - Every call runs inside the bundle's StateGuard; Laravel's exception bootstrapper, which also
 *   registers a shutdown function for the whole process, forgets the application after each request.
 * - Laravel keeps its own cookies and session (`laravel_session`, `XSRF-TOKEN`); platform session
 *   and login cookies are never handed to it.
 *
 * Do not install Laravel into the platform project next to an in-process WordPress: Laravel's
 * helpers are Composer "files" autoloads, loaded on every request, and its `__()` makes WordPress
 * fatal on "Cannot redeclare __()" (WP0). The collision scanner moves the newer one to proxy.
 */
final class LaravelKernel implements ForeignKernelInterface
{
    /**
     * @readonly
     */
    private string $name;
    /**
     * @readonly
     */
    private string $basePath;
    /**
     * @var array<string, string>
     *
     * @readonly
     */
    private array $env = [];
    /**
     * @readonly
     */
    private ?string $mount = null;
    /**
     * @readonly
     */
    private bool $stripPrefix = false;
    /**
     * @var mixed[]
     */
    public const PLATFORM_COOKIES = ['PHPSESSID', 'eZSESSID*', 'IBX_SESSION_ID*', 'REMEMBERME', 'is_logged_in'];

    /** @var \Illuminate\Foundation\Application|null the application, once booted */
    private ?object $app = null;
    /**
     * @readonly
     */
    private StateGuard $guard;

    /**
     * @param string                $basePath the Laravel application (holds bootstrap/app.php)
     * @param array<string, string> $env      Laravel's environment, resolved env references only
     */
    public function __construct(
        string $name,
        string $basePath,
        array $env = [],
        ?string $mount = null,
        bool $stripPrefix = false
    ) {
        $this->name = $name;
        $this->basePath = $basePath;
        $this->env = $env;
        $this->mount = $mount;
        $this->stripPrefix = $stripPrefix;
        $this->guard = new StateGuard($basePath, function (): void {
            foreach ($this->env as $key => $value) {
                $_SERVER[$key] = $_ENV[$key] = $value;
            }
        });
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getKernelType(): string
    {
        return 'laravel';
    }

    public function getMode(): string
    {
        return KernelMode::InProcess;
    }

    /**
     * @return mixed
     */
    public function runInside(callable $callback)
    {
        return $this->guard->run(function () use ($callback) {
            $this->boot();

            return $callback();
        });
    }

    public function matches(Request $request): bool
    {
        if (null !== $this->mount) {
            return RoutePath::under($this->mount, $request->getPathInfo());
        }

        return $this->runInside(function () use ($request): bool {
            $router = $this->application()->make('router');
            try {
                $router->getRoutes()->match(LaravelRequest::createFromBase(self::forLaravel($request, null, false)));

                return true;
            } catch (\Throwable $exception) {
                return false;
            }
        });
    }

    public function reset(): void
    {
        if (null === $this->app) {
            return;
        }
        $app = $this->app;
        $this->guard->run(static function () use ($app): void {
            $app->flush();
        });
        $this->app = null;
    }

    public function handle(Request $request): Response
    {
        $laravelRequest = LaravelRequest::createFromBase(self::forLaravel($request, $this->mount, $this->stripPrefix));

        return $this->runInside(function () use ($laravelRequest): Response {
            $kernel = $this->application()->make(\Illuminate\Contracts\Http\Kernel::class);
            try {
                $response = $kernel->handle($laravelRequest);
                $kernel->terminate($laravelRequest, $response);
            } finally {
                // Laravel's exception bootstrapper keeps the application in a static and registers a
                // process-wide shutdown function; forget the application so a platform fatal is not
                // handed to Laravel. (flushState() is not used: it hands handlers to PHPUnit when
                // PHPUnit is installed, as on any development install.) The handlers themselves are
                // put back by the state guard.
                if (method_exists(HandleExceptions::class, 'forgetApp')) {
                    HandleExceptions::forgetApp();
                }
            }

            return $response;
        });
    }

    /** The booted application (runInside() boots it first). */
    private function application(): \Illuminate\Foundation\Application
    {
        $this->boot();
        if (null === $this->app) {
            throw new \LogicException(sprintf('The Laravel application in "%s" did not boot.', $this->basePath));
        }

        return $this->app;
    }

    private function boot(): void
    {
        if (null !== $this->app) {
            return;
        }
        if (!is_file($this->basePath . '/bootstrap/app.php')) {
            throw new \RuntimeException(sprintf('"%s" is not a Laravel application (no bootstrap/app.php).', $this->basePath));
        }
        foreach (['storage/framework/views', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/logs', 'bootstrap/cache'] as $dir) {
            if (!is_dir($this->basePath . '/' . $dir)) {
                @mkdir($this->basePath . '/' . $dir, 0775, true);
            }
        }
        $this->app = require $this->basePath . '/bootstrap/app.php';
    }

    /** A copy of the request without platform cookies, and without the mount prefix when asked. */
    public static function forLaravel(Request $request, ?string $mount, bool $strip): Request
    {
        $copy = $request->duplicate();
        foreach (array_keys($copy->cookies->all()) as $cookie) {
            foreach (self::PLATFORM_COOKIES as $pattern) {
                if (0 === substr_compare($pattern, '*', -strlen('*')) ? 0 === strncmp((string) $cookie, substr($pattern, 0, -1), strlen(substr($pattern, 0, -1))) : $cookie === $pattern) {
                    $copy->cookies->remove((string) $cookie);
                }
            }
        }
        $copy->headers->remove('cookie');
        if ($strip && null !== $mount) {
            $uri = (string) $copy->server->get('REQUEST_URI', '/');
            $prefix = rtrim($mount, '/');
            if (0 === strncmp($uri, $prefix, strlen($prefix))) {
                $copy->server->set('REQUEST_URI', substr($uri, \strlen($prefix)) ?: '/');
            }
            $copy = $copy->duplicate(null, null, null, null, null, $copy->server->all());
        }

        return $copy;
    }
}
