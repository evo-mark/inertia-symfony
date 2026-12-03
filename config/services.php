<?php

use EvoMark\InertiaSymfonyBundle\Command\CheckSsrCommand;
use EvoMark\InertiaSymfonyBundle\Command\MakeSubscriberCommand;
use EvoMark\InertiaSymfonyBundle\Command\PublishViewCommand;
use EvoMark\InertiaSymfonyBundle\Command\StartSsrCommand;
use EvoMark\InertiaSymfonyBundle\Command\StopSsrCommand;
use EvoMark\InertiaSymfonyBundle\Controller\InertiaController;
use EvoMark\InertiaSymfonyBundle\EventListener\AssetVersionListener;
use EvoMark\InertiaSymfonyBundle\EventListener\EmptyResponseListener;
use EvoMark\InertiaSymfonyBundle\EventListener\EncryptHistoryListener;
use EvoMark\InertiaSymfonyBundle\EventListener\ExceptionListener;
use EvoMark\InertiaSymfonyBundle\EventListener\FragmentRedirectListener;
use EvoMark\InertiaSymfonyBundle\EventListener\InertiaResponseListener;
use EvoMark\InertiaSymfonyBundle\EventListener\RedirectStatusListener;
use EvoMark\InertiaSymfonyBundle\EventListener\SessionDataListener;
use EvoMark\InertiaSymfonyBundle\EventListener\ValidationErrorsListener;
use EvoMark\InertiaSymfonyBundle\EventListener\ValidationFailedListener;
use EvoMark\InertiaSymfonyBundle\EventListener\VaryHeaderListener;
use EvoMark\InertiaSymfonyBundle\Twig\InertiaExtension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidationFailedException;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Every service is defined explicitly, without autowiring or autoconfiguration,
 * and named after the bundle's alias, as Symfony's bundle best practices ask.
 * Class and interface aliases let applications type-hint them as usual.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // Each handler's Inertia, SSR and config services, and the `evo_mark_inertia_symfony.handlers`
    // registry, are registered by EvoMarkInertiaSymfonyBundle::loadExtension().
    $handlers = service('evo_mark_inertia_symfony.handlers');

    // The inertiaHead() and inertiaApp() Twig functions, for the request's handler.
    $services->set('evo_mark_inertia_symfony.twig_extension', InertiaExtension::class)
        ->args([$handlers])
        ->tag('twig.extension');

    // Event listeners, one per concern, each acting on the request's handler. Listeners
    // on the same event and priority run in the order they are defined here.
    $listeners = [
        ['inertia_response', InertiaResponseListener::class, [], KernelEvents::VIEW, 0],
        ['redirect_status', RedirectStatusListener::class, [], KernelEvents::RESPONSE, 0],
        ['vary_header', VaryHeaderListener::class, [], KernelEvents::RESPONSE, 0],
        ['asset_version', AssetVersionListener::class, [$handlers], KernelEvents::REQUEST, 0],
        ['session_data', SessionDataListener::class, [$handlers], KernelEvents::RESPONSE, 0],
        ['empty_response', EmptyResponseListener::class, [$handlers], KernelEvents::RESPONSE, 8],
        ['fragment_redirect', FragmentRedirectListener::class, [], KernelEvents::RESPONSE, -8],
        ['validation_errors', ValidationErrorsListener::class, [$handlers], KernelEvents::REQUEST, 0],
    ];

    // Validation failures from #[MapRequestPayload] / #[MapQueryString] become an
    // Inertia redirect back with errors, when symfony/validator is installed. Runs
    // before the exception is logged (priority 0).
    if (class_exists(ValidationFailedException::class)) {
        $listeners[] = ['validation_failed', ValidationFailedListener::class, [$handlers], KernelEvents::EXCEPTION, 16];
    }

    // Runs after the exception is logged and before Symfony's error page (-128).
    $listeners[] = ['exception', ExceptionListener::class, [$handlers], KernelEvents::EXCEPTION, -64];
    $listeners[] = ['encrypt_history', EncryptHistoryListener::class, [$handlers], KernelEvents::CONTROLLER, 0];

    foreach ($listeners as [$name, $class, $arguments, $event, $priority]) {
        $services->set('evo_mark_inertia_symfony.listener.'.$name, $class)
            ->args($arguments)
            ->tag('kernel.event_listener', ['event' => $event, 'method' => '__invoke', 'priority' => $priority]);
    }

    // Renders a page straight from a route's defaults, like Symfony's TemplateController.
    // Routes name it by class, so the controller and its class alias are public.
    $services->set('evo_mark_inertia_symfony.controller', InertiaController::class)
        ->public()
        ->args([$handlers])
        ->tag('controller.service_arguments');
    $services->alias(InertiaController::class, 'evo_mark_inertia_symfony.controller')->public();

    // Console commands.
    $services->set('evo_mark_inertia_symfony.command.check_ssr', CheckSsrCommand::class)
        ->args([service('evo_mark_inertia_symfony.ssr.gateway')])
        ->tag('console.command', ['command' => 'inertia:check-ssr', 'description' => 'Check the Inertia SSR server health status']);

    $services->set('evo_mark_inertia_symfony.command.subscriber', MakeSubscriberCommand::class)
        ->args([param('kernel.project_dir'), service('filesystem')])
        ->tag('console.command', ['command' => 'inertia:subscriber', 'description' => 'Create an event listener that shares Inertia props on every request']);

    $services->set('evo_mark_inertia_symfony.command.view', PublishViewCommand::class)
        ->args([param('kernel.project_dir'), service('filesystem'), service('evo_mark_inertia_symfony.config')])
        ->tag('console.command', ['command' => 'inertia:view', 'description' => 'Create the root Twig template for Inertia pages']);

    $services->set('evo_mark_inertia_symfony.command.start_ssr', StartSsrCommand::class)
        ->args([
            service('evo_mark_inertia_symfony.config'),
            service('evo_mark_inertia_symfony.ssr.bundle_detector'),
            service('logger')->nullOnInvalid(),
        ])
        ->tag('console.command', ['command' => 'inertia:start-ssr', 'description' => 'Start the Inertia SSR server']);

    $services->set('evo_mark_inertia_symfony.command.stop_ssr', StopSsrCommand::class)
        ->args([service('evo_mark_inertia_symfony.ssr.gateway')])
        ->tag('console.command', ['command' => 'inertia:stop-ssr', 'description' => 'Stop the Inertia SSR server']);
};
