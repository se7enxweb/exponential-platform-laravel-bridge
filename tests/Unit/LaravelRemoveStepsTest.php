<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Laravel\Tests\Unit;

use Exponential\MultiKernel\Laravel\Remove\LaravelRemoveSteps;
use Exponential\MultiKernel\Remove\RemoveContext;
use Exponential\MultiKernel\System\TableStoreInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** kernel:remove --purge, Laravel's part: back up first, move rather than delete, undo. */
final class LaravelRemoveStepsTest extends TestCase
{
    /** @var string */
    private $project;

    /** @var string */
    private $outside;

    /** @var array<string, array<string, string>> database URL => table => rows */
    private $db = [];

    private function store(): TableStoreInterface
    {
        $db = &$this->db;

        return new class ($db) implements TableStoreInterface {
            /** @var array<string, array<string, string>> */
            private $db;

            public function __construct(array &$db)
            {
                $this->db = &$db;
            }

            public function tablesWithPrefix(string $dsn, string $prefix): ?array
            {
                if (!isset($this->db[$dsn])) {
                    return null;
                }

                return array_values(array_filter(array_map('strval', array_keys($this->db[$dsn])), static function (string $t) use ($prefix): bool {
                    return '' === $prefix || 0 === strpos($t, $prefix);
                }));
            }

            public function dump(string $dsn, array $tables, string $file): void
            {
                file_put_contents($file, (string) json_encode(array_intersect_key($this->db[$dsn], array_flip($tables))));
            }

            public function drop(string $dsn, array $tables): void
            {
                $this->db[$dsn] = array_diff_key($this->db[$dsn], array_flip($tables));
            }

            public function restore(string $dsn, string $file): void
            {
                $this->db[$dsn] += (array) json_decode((string) file_get_contents($file), true);
            }
        };
    }

    /** @param list<\Exponential\MultiKernel\Add\AddStep> $steps */
    private static function runWithLaterFailure(array $steps): \Exponential\MultiKernel\Add\StepResult
    {
        $steps[] = new \Exponential\MultiKernel\Add\AddStep('later', 'fails', [], static function (): void {
            throw new \RuntimeException('later failure');
        });

        return (new \Exponential\MultiKernel\Add\StepRunner())->run($steps);
    }

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/mkb-rm-p-' . bin2hex(random_bytes(4));
        $this->outside = sys_get_temp_dir() . '/mkb-rm-o-' . bin2hex(random_bytes(4));
        (new Filesystem())->mkdir([$this->project, $this->outside]);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove([$this->project, $this->outside]);
        foreach (['EXP_MKB_SITE_DB_URL', 'MKB_WP_SEP_NAME', 'MKB_WP_SEP_HOST', 'MKB_WP_SEP_USER', 'MKB_WP_SEP_PASS'] as $k) {
            unset($_SERVER[$k]);
        }
    }

    /** @param array<string, mixed> $instance */
    private function context(string $name, array $instance, ?string $platform = 'mysql://u:p@127.0.0.1:3306/platform'): RemoveContext
    {
        return new RemoveContext($name, 'laravel', $instance, $this->project, $this->project . '/var/multi-kernel/backup/t-' . $name, $platform, $this->store());
    }

    public function testOwnDatabaseAndOutsideCompanion(): void
    {
        $fs = new Filesystem();
        $fs->dumpFile($this->outside . '/.env', "APP_KEY=x\nDB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_PORT=3307\nDB_DATABASE=\"shop\"\nDB_USERNAME=l\nDB_PASSWORD='p w'\n");
        $fs->dumpFile($this->outside . '/bootstrap/app.php', "<?php\n->withMiddleware(function (Middleware \$middleware) {\n        \$middleware->prepend(\\App\\Http\\Middleware\\VerifyExponentialIdentity::class); // exponential-multi-kernel\n})\n");
        foreach (LaravelRemoveSteps::MIDDLEWARE as $class) {
            $fs->dumpFile($this->outside . '/app/Http/Middleware/' . $class . '.php', '<?php');
        }
        $dsn = 'mysql://l:p%20w@127.0.0.1:3307/shop';
        $this->db[$dsn] = ['users' => 'a', 'orders' => 'b'];
        $before = (string) file_get_contents($this->outside . '/bootstrap/app.php');
        $bridge = new LaravelRemoveSteps();
        $c = $this->context('shop', ['root' => $this->outside]);
        self::assertCount(2, $bridge->describe($c));
        $result = self::runWithLaterFailure($bridge->removeSteps($c));
        self::assertTrue($result->rollbackComplete);
        self::assertSame($before, file_get_contents($this->outside . '/bootstrap/app.php'));
        self::assertCount(2, $this->db[$dsn]);
        $result = (new \Exponential\MultiKernel\Add\StepRunner())->run($bridge->removeSteps($this->context('shop', ['root' => $this->outside])));
        self::assertTrue($result->ok);
        self::assertSame([], $this->db[$dsn]);
        self::assertStringNotContainsString('VerifyExponentialIdentity', (string) file_get_contents($this->outside . '/bootstrap/app.php'));
        self::assertFileDoesNotExist($this->outside . '/app/Http/Middleware/AssertionCheck.php');
    }

    public function testOtherDriversAreNamedNotTouched(): void
    {
        (new Filesystem())->dumpFile($this->outside . '/.env', "DB_CONNECTION=pgsql\nDB_DATABASE=shop\n");
        $c = $this->context('shop', ['root' => $this->outside]);
        self::assertSame([], (new LaravelRemoveSteps())->removeSteps($c));
        self::assertStringContainsString('not MySQL/MariaDB', implode("\n", $c->notes));
    }
}
