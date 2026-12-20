<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Laravel;

use Exponential\MultiKernel\DependencyInjection\ExponentialMultiKernelExtension;
use Exponential\MultiKernel\Laravel\Add\LaravelAddSteps;
use Exponential\MultiKernel\Laravel\Kernel\LaravelKernelFactory;
use Exponential\MultiKernel\System\ComposerRunnerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/** Laravel for the Multi-Kernel Bridge. Installed only by `exponential:kernel:add laravel`. */
final class ExponentialLaravelBridgeBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        $container->register(LaravelKernelFactory::class)
            ->addTag(ExponentialMultiKernelExtension::FACTORY_TAG, ['priority' => 10]);
        $container->register(LaravelAddSteps::class)
            ->setArguments([new Reference(ComposerRunnerInterface::class)])
            ->addTag(ExponentialMultiKernelExtension::ADD_STEP_TAG);
        $container->register(\Exponential\MultiKernel\Laravel\Run\LaravelRunProvider::class)
            ->addTag(ExponentialMultiKernelExtension::RUN_TAG);
        $container->register(\Exponential\MultiKernel\Laravel\Remove\LaravelRemoveSteps::class)->addTag(ExponentialMultiKernelExtension::REMOVE_STEP_TAG);
    }

    public function getPath(): string
    {
        return __DIR__;
    }
}
