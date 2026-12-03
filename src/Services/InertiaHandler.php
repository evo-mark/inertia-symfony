<?php

declare(strict_types=1);

namespace EvoMark\InertiaSymfonyBundle\Services;

use EvoMark\InertiaSymfonyBundle\Config\InertiaConfig;
use EvoMark\InertiaSymfonyBundle\Interfaces\InertiaInterface;
use EvoMark\InertiaSymfonyBundle\Ssr\SsrState;

/**
 * One Inertia app: its Inertia service, its configuration and its SSR state.
 *
 * The root `evo_mark_inertia_symfony` configuration is the `default` handler;
 * each entry under `handlers` (e.g. an admin panel shipped by a bundle) is
 * another, with its own root view, asset version, shared props and SSR settings.
 */
final readonly class InertiaHandler
{
    public function __construct(
        public string $name,
        public InertiaInterface $inertia,
        public InertiaConfig $config,
        public SsrState $ssrState,
    ) {
    }
}
