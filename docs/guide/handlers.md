# Multiple Inertia apps

One Symfony application can serve more than one Inertia app: a storefront and an
admin panel, say, each with its own root template, frontend build, asset version
and shared props. Each app is a **handler**.

The root `evo_mark_inertia_symfony` configuration is the `default` handler. Add more
under `handlers`; each entry takes the same settings as the root:

```yaml
# config/packages/evo_mark_inertia_symfony.yaml
evo_mark_inertia_symfony:
    root_view: app.html.twig        # the default handler

    handlers:
        admin:
            root_view: admin/app.html.twig
            manifest_path: '%kernel.project_dir%/public/admin/manifest.json'
            pages:
                paths: ['%kernel.project_dir%/assets/admin/pages']
```

A bundle that ships its own Inertia app registers its handler from
`prependExtension()`, so applications get it without any configuration:

```php
public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
{
    $builder->prependExtensionConfig('evo_mark_inertia_symfony', [
        'handlers' => ['admin' => ['root_view' => '@MyAdmin/app.html.twig']],
    ]);
}
```

## Picking a handler for a route

A route uses the handler its `_inertia` default names; routes without one use the
`default` handler. Set it once on an import:

```php
// config/routes/admin.php
use EvoMark\InertiaSymfonyBundle\Services\InertiaHandlers;

return static function (RoutingConfigurator $routes): void {
    $routes->import('../../src/Controller/Admin', 'attribute')
        ->prefix('/admin')
        ->defaults([InertiaHandlers::ROUTE_DEFAULT => 'admin']);
};
```

The bundle's listeners act on the request's handler: the asset version check, the
`errors` prop, redirects back, exception handling and history encryption all use it.
`inertiaHead()` and `inertiaApp()` use its SSR settings, and pages rendered by
`InertiaController` from route defaults are rendered by it.

## Rendering with a handler

Each handler has its own `InertiaInterface` service. Inject a named handler's with
`#[Target]`:

```php
use EvoMark\InertiaSymfonyBundle\Interfaces\InertiaInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

final class DashboardController
{
    public function __construct(#[Target('admin')] private InertiaInterface $inertia)
    {
    }
}
```

Props shared with one handler are never sent with another's pages, so the
storefront's `share()` calls don't leak into the admin panel.

Services that need the handler of whichever request is running can inject
`InertiaHandlers` and call `forRequest()`.

| Service id | |
| --- | --- |
| `evo_mark_inertia_symfony.handlers` | The registry (`InertiaHandlers`). |
| `evo_mark_inertia_symfony.inertia` | The default handler's Inertia service (`InertiaInterface`). |
| `evo_mark_inertia_symfony.handler.<name>.inertia` | A named handler's Inertia service. |
