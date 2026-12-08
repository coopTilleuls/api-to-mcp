<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    // Before the bundles boot: ApiToMcpBundle checks the variables that replaced the former ones, and must not report those first.
    protected function initializeContainer(): void
    {
        parent::initializeContainer();

        $this->container->get('app.renamed_variables.boot_check');
    }
}
