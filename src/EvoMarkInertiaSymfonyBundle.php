<?php

namespace EvoMark\InertiaSymfonyBundle;

use EvoMark\InertiaSymfonyBundle\Config\InertiaConfig;
use EvoMark\InertiaSymfonyBundle\EventListener\CsrfListener;
use EvoMark\InertiaSymfonyBundle\Interfaces\InertiaInterface;
use EvoMark\InertiaSymfonyBundle\Interfaces\SsrGatewayInterface;
use EvoMark\InertiaSymfonyBundle\Services\Inertia;
use EvoMark\InertiaSymfonyBundle\Services\InertiaHandler;
use EvoMark\InertiaSymfonyBundle\Services\InertiaHandlers;
use EvoMark\InertiaSymfonyBundle\Services\PageFinder;
use EvoMark\InertiaSymfonyBundle\Ssr\BundleDetector;
use EvoMark\InertiaSymfonyBundle\Ssr\DevServerDetector;
use EvoMark\InertiaSymfonyBundle\Ssr\HttpGateway;
use EvoMark\InertiaSymfonyBundle\Ssr\SsrState;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_locator;

/**
 * The Inertia.js adapter for Symfony. Its configuration lives under the
 * `evo_mark_inertia_symfony` key, the alias Symfony derives from this class.
 *
 * The root configuration is the `default` Inertia handler. Entries under
 * `handlers` add more, each a separate Inertia app (an admin panel shipped by
 * a bundle, say) that routes select with the `_inertia` default.
 */
class EvoMarkInertiaSymfonyBundle extends AbstractBundle
{
    /**
     * The bundle's configuration tree, under `evo_mark_inertia_symfony`.
     */
    public function configure(DefinitionConfigurator $definition): void
    {
        $root = $definition->rootNode()->children();

        self::addHandlerNodes($root);

        $handlers = $root->arrayNode('handlers')
            ->info('Additional Inertia handlers by name, each with the same settings as the root. Routes pick one with the "_inertia" default.')
            ->useAttributeAsKey('name')
            ->validate()
                ->ifTrue(static fn (array $handlers): bool => \array_key_exists(InertiaHandlers::DEFAULT, $handlers))
                ->thenInvalid(\sprintf('The handler name "%s" is reserved for the root configuration.', InertiaHandlers::DEFAULT))
            ->end()
            ->arrayPrototype()
                ->children();

        self::addHandlerNodes($handlers);

        $root
            ->arrayNode('devtools')
                ->addDefaultsIfNotSet()
                ->children()
                    // null means "only enabled in the dev environment"
                    ->booleanNode('enabled')->defaultNull()->end()
                    ->arrayNode('except')
                        ->scalarPrototype()->end()
                        ->defaultValue(['_profiler*', '_wdt*', '_inertia/devtools*'])
                    ->end()
                    ->arrayNode('storage')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->scalarNode('path')->defaultValue('%kernel.project_dir%/var/inertia-devtools')->end()
                            ->integerNode('ttl')->defaultValue(24)->end()
                            ->integerNode('prune_interval')->defaultValue(300)->end()
                            ->integerNode('limit')->defaultValue(100)->end()
                        ->end()
                    ->end()
                    // Security attribute / voter checked before serving devtools data
                    ->scalarNode('gate')->defaultNull()->end()
                    ->arrayNode('redact')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->arrayNode('keys')
                                ->scalarPrototype()->end()
                                ->defaultValue([
                                    'password',
                                    'password_confirmation',
                                    'current_password',
                                    'token',
                                    '_token',
                                    'access_token',
                                    'refresh_token',
                                    'secret',
                                    'client_secret',
                                    'api_key',
                                ])
                            ->end()
                            ->arrayNode('headers')
                                ->scalarPrototype()->end()
                                ->defaultValue([
                                    'cookie',
                                    'set-cookie',
                                    'authorization',
                                    'proxy-authorization',
                                    'x-xsrf-token',
                                    'x-csrf-token',
                                ])
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * The settings of one Inertia handler: the root configuration, and each entry under `handlers`.
     */
    private static function addHandlerNodes(NodeBuilder $children): void
    {
        $children
            ->scalarNode('root_view')->defaultValue('app.html.twig')->end()
            // Fixed asset version sent to clients. When null, the version is derived
            // from asset_url, then the build manifest
            ->scalarNode('version')->defaultNull()->end()
            // Base URL assets are served from (e.g. a CDN): when set, its hash is the version
            ->scalarNode('asset_url')->defaultNull()->end()
            // Build manifest hashed to derive the version (Vite/Reprise and Encore both write it here)
            ->scalarNode('manifest_path')->defaultValue('%kernel.project_dir%/public/build/manifest.json')->end()
            ->arrayNode('ssr')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')->defaultFalse()->end()
                    ->stringNode('runtime')->defaultValue('node')->end()
                    ->booleanNode('ensure_runtime_exists')->defaultFalse()->end()
                    ->stringNode('url')->defaultValue('http://127.0.0.1:13714')->end()
                    ->stringNode('hot_url')->defaultNull()->end()
                    ->integerNode('timeout')->defaultNull()->end()
                    ->booleanNode('ensure_bundle_exists')->defaultTrue()->end()
                    ->scalarNode('bundle')->defaultValue('%kernel.project_dir%/var/ssr/ssr.js')->end()
                    ->booleanNode('throw_on_error')->defaultFalse()->end()
                ->end()
            ->end()
            ->arrayNode('pages')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('ensure_pages_exist')->defaultFalse()->end()
                    ->arrayNode('paths')
                        ->scalarPrototype()->end()
                        ->defaultValue(['%kernel.project_dir%/assets/pages'])
                    ->end()
                    ->arrayNode('extensions')
                        ->scalarPrototype()->end()
                        ->defaultValue(['js', 'jsx', 'svelte', 'ts', 'tsx', 'vue'])
                    ->end()
                ->end()
            ->end()
            ->arrayNode('testing')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('ensure_pages_exist')->defaultTrue()->end()
                ->end()
            ->end()
            ->booleanNode('expose_shared_prop_keys')->defaultTrue()->end()
            // Send every validation message per field, not just the first
            ->booleanNode('with_all_errors')->defaultFalse()->end()
            ->booleanNode('store_previous_url')->defaultFalse()->end()
            ->arrayNode('history')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('encrypt')->defaultFalse()->end()
                ->end()
            ->end()
            ->booleanNode('preserve_big_integers')->defaultFalse()->end()
            ->arrayNode('csrf')
                ->info('CSRF protection the Inertia client takes part in on its own: a token cookie it sends back as a request header, checked on every unsafe request. Requires symfony/security-csrf.')
                ->canBeEnabled()
                ->children()
                    ->scalarNode('token_id')
                        ->info('The CSRF token ID. Keep it out of framework.csrf_protection.stateless_token_ids, whose tokens are no secret.')
                        ->defaultValue('inertia')
                        ->cannotBeEmpty()
                    ->end()
                    ->scalarNode('cookie_name')->defaultValue('XSRF-TOKEN')->cannotBeEmpty()->end()
                    ->scalarNode('header_name')->defaultValue('X-XSRF-TOKEN')->cannotBeEmpty()->end()
                    ->scalarNode('field_name')
                        ->info('Request body field checked when the header is missing, for forms submitted without the Inertia client. Null to accept the header only.')
                        ->defaultValue('_token')
                    ->end()
                    ->arrayNode('except')
                        ->info('Path regexes (e.g. "^/webhooks/") that are neither checked nor sent the cookie.')
                        ->scalarPrototype()->end()
                        ->defaultValue([])
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Register each handler's services, the handler registry, then the bundle's services.
     *
     * The default handler keeps the historical ids (`evo_mark_inertia_symfony.inertia`
     * and so on); a named handler's live under `evo_mark_inertia_symfony.handler.<name>.`.
     * Its Inertia service is autowirable as `#[Target('<name>')] InertiaInterface $inertia`.
     *
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();

        $handlers = $config['handlers'];
        unset($config['handlers']);

        $locator = [
            InertiaHandlers::DEFAULT => service(self::registerHandler($services, InertiaHandlers::DEFAULT, 'evo_mark_inertia_symfony', $config)),
        ];

        $services->alias(InertiaConfig::class, 'evo_mark_inertia_symfony.config');
        $services->alias(InertiaInterface::class, 'evo_mark_inertia_symfony.inertia');
        $services->alias(Inertia::class, 'evo_mark_inertia_symfony.inertia');
        $services->alias(PageFinder::class, 'evo_mark_inertia_symfony.page_finder');
        $services->alias(BundleDetector::class, 'evo_mark_inertia_symfony.ssr.bundle_detector');
        $services->alias(DevServerDetector::class, 'evo_mark_inertia_symfony.ssr.dev_server_detector');
        $services->alias(SsrGatewayInterface::class, 'evo_mark_inertia_symfony.ssr.gateway');
        $services->alias(HttpGateway::class, 'evo_mark_inertia_symfony.ssr.gateway');
        $services->alias(SsrState::class, 'evo_mark_inertia_symfony.ssr.state');

        foreach ($handlers as $name => $handlerConfig) {
            $prefix = 'evo_mark_inertia_symfony.handler.'.$name;
            $locator[$name] = service(self::registerHandler($services, $name, $prefix, $handlerConfig));
            $builder->registerAliasForArgument($prefix.'.inertia', InertiaInterface::class, $name);
        }

        $services->set('evo_mark_inertia_symfony.handlers', InertiaHandlers::class)
            ->args([service_locator($locator), service('request_stack')]);
        $services->alias(InertiaHandlers::class, 'evo_mark_inertia_symfony.handlers');

        $container->import('../config/services.php');

        self::registerCsrf($services, [InertiaHandlers::DEFAULT => $config] + $handlers);
    }

    /**
     * Register the CSRF listener when any handler enables `csrf`, so apps that
     * don't pay nothing for it.
     *
     * @param array<string, array<string, mixed>> $handlers every handler's configuration, by name
     */
    private static function registerCsrf(ServicesConfigurator $services, array $handlers): void
    {
        $enabled = array_filter($handlers, static fn (array $handler): bool => $handler['csrf']['enabled']);

        if ([] === $enabled) {
            return;
        }

        if (!interface_exists(CsrfTokenManagerInterface::class)) {
            throw new \LogicException(\sprintf('The "csrf" option of the Inertia handler "%s" requires symfony/security-csrf. Try running "composer require symfony/security-csrf".', array_key_first($enabled)));
        }

        // Handlers share one cookie path, so handlers sharing a cookie must share the token it carries.
        $tokenIds = [];

        foreach ($enabled as $name => $handler) {
            $cookie = $handler['csrf']['cookie_name'];
            $tokenId = $handler['csrf']['token_id'];

            if (isset($tokenIds[$cookie]) && $tokenIds[$cookie][1] !== $tokenId) {
                throw new InvalidConfigurationException(\sprintf('The Inertia handlers "%s" and "%s" use the CSRF cookie "%s" with different token IDs. Give them the same "csrf.token_id", or different "csrf.cookie_name"s.', $tokenIds[$cookie][0], $name, $cookie));
            }

            $tokenIds[$cookie] = [$name, $tokenId];
        }

        // Checks run after routing (32), which names the request's handler, and
        // before the security firewall (8), so a login form is checked before
        // anyone is authenticated.
        $services->set('evo_mark_inertia_symfony.listener.csrf', CsrfListener::class)
            ->args([service('evo_mark_inertia_symfony.handlers'), service('security.csrf.token_manager')->nullOnInvalid()])
            ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onRequest', 'priority' => 16])
            ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'onResponse', 'priority' => 0]);
    }

    /**
     * Register one handler's configuration, Inertia service and SSR services
     * under the given id prefix, and return the id of its {@see InertiaHandler}.
     *
     * @param array<string, mixed> $config the handler's processed configuration
     */
    private static function registerHandler(ServicesConfigurator $services, string $name, string $prefix, array $config): string
    {
        $services->set($prefix.'.config', InertiaConfig::class)->args([$config]);

        // Finds frontend page files for `pages.ensure_pages_exist`.
        $services->set($prefix.'.page_finder', PageFinder::class)
            ->args([service($prefix.'.config')]);

        // SSR: the detectors the gateway uses, the gateway, and the rendered page for the
        // current request (shared by inertiaHead() and inertiaApp()).
        $services->set($prefix.'.ssr.bundle_detector', BundleDetector::class)
            ->args([service($prefix.'.config'), param('kernel.project_dir')]);

        $services->set($prefix.'.ssr.dev_server_detector', DevServerDetector::class)
            ->args([service($prefix.'.config')]);

        $services->set($prefix.'.ssr.gateway', HttpGateway::class)
            ->args([
                service('http_client'),
                service($prefix.'.config'),
                service('request_stack'),
                service('event_dispatcher'),
                service($prefix.'.ssr.bundle_detector'),
                service($prefix.'.ssr.dev_server_detector'),
            ])
            ->tag('kernel.reset', ['method' => 'reset']);

        $services->set($prefix.'.ssr.state', SsrState::class)
            ->args([service($prefix.'.ssr.gateway')])
            ->tag('kernel.reset', ['method' => 'reset']);

        // The Inertia service: renders pages and holds shared props for the request.
        $services->set($prefix.'.inertia', Inertia::class)
            ->args([
                service($prefix.'.config'),
                service('twig'),
                service('request_stack'),
                service('serializer')->nullOnInvalid(),
                service('logger')->nullOnInvalid(),
                service($prefix.'.page_finder'),
                service($prefix.'.ssr.gateway'),
            ])
            ->tag('kernel.reset', ['method' => 'reset']);

        $services->set($prefix.'.handler', InertiaHandler::class)
            ->args([
                $name,
                service($prefix.'.inertia'),
                service($prefix.'.config'),
                service($prefix.'.ssr.state'),
            ]);

        return $prefix.'.handler';
    }
}
