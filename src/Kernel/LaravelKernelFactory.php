<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Laravel\Kernel;

use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Kernel\KernelFactoryInterface;
use Exponential\MultiKernel\Kernel\KernelMode;

/**
 * In-process Laravel instances. Options (instances.<name>.options):
 *   env:          { APP_KEY: '%env(EXP_MKB_SHOP_APP_KEY)%', APP_ENV: production, DB_CONNECTION: ... }
 *   strip_prefix: true to hand Laravel the path without the mount
 */
final class LaravelKernelFactory implements KernelFactoryInterface
{
    /**
     * @param mixed $mode
     */
    public function supports(string $kernelType, $mode, array $config): bool
    {
        return 'laravel' === $kernelType && KernelMode::InProcess === $mode;
    }

    public function create(string $name, array $config): ForeignKernelInterface
    {
        $root = (string) ($config['root'] ?? '');
        if ('' === $root) {
            throw new \LogicException(sprintf('Laravel instance "%s" needs "root": the Laravel application directory.', $name));
        }
        $mount = null;
        if (!empty($config['public_base_url'])) {
            $path = rtrim((string) parse_url((string) $config['public_base_url'], PHP_URL_PATH), '/');
            $mount = '' === $path ? null : $path;
        }
        $options = (array) ($config['options'] ?? []);

        return new LaravelKernel($name, rtrim($root, '/'), array_map('strval', (array) ($options['env'] ?? [])), $mount, (bool) ($options['strip_prefix'] ?? false));
    }
}
