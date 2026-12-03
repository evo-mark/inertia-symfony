<?php

declare(strict_types=1);

namespace EvoMark\InertiaSymfonyBundle\Tests\Services;

use EvoMark\InertiaSymfonyBundle\Interfaces\InertiaInterface;
use EvoMark\InertiaSymfonyBundle\Services\InertiaHandlers;
use EvoMark\InertiaSymfonyBundle\Tests\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Named handlers: separate Inertia apps in one kernel, picked per route with `_inertia`.
 */
final class InertiaHandlersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->configure([
            'version' => 'app-version',
            'handlers' => [
                'admin' => [
                    'root_view' => 'admin.html.twig',
                    'version' => 'admin-version',
                    'testing' => ['ensure_pages_exist' => false],
                ],
            ],
        ]);
    }

    private function handlers(): InertiaHandlers
    {
        return static::getContainer()->get(InertiaHandlers::class);
    }

    private function adminInertia(): InertiaInterface
    {
        return $this->handlers()->get('admin')->inertia;
    }

    public function testEachHandlerHasItsOwnInertiaServiceAndConfig(): void
    {
        $default = $this->handlers()->get();
        $admin = $this->handlers()->get('admin');

        $this->assertSame($this->inertia(), $default->inertia);
        $this->assertNotSame($default->inertia, $admin->inertia);
        $this->assertSame('admin.html.twig', $admin->config->getRootView());
        $this->assertSame('app.html.twig', $default->config->getRootView());
        $this->assertSame('admin', $admin->name);
    }

    public function testTheHandlerInertiaServiceIsAutowirableByName(): void
    {
        $container = static::getContainer();

        $this->assertTrue($container->has(InertiaInterface::class.' $admin'));
        $this->assertSame($this->adminInertia(), $container->get(InertiaInterface::class.' $admin'));
    }

    public function testRequestsUseTheHandlerTheirRouteNames(): void
    {
        $this->assertSame('default', $this->handlers()->forRequest(Request::create('/'))->name);

        $request = Request::create('/admin-page');
        $request->attributes->set(InertiaHandlers::ROUTE_DEFAULT, 'admin');

        $this->assertSame('admin', $this->handlers()->forRequest($request)->name);
    }

    public function testAnUnknownHandlerThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No Inertia handler named "missing"');

        $this->handlers()->get('missing');
    }

    public function testTheDefaultHandlerNameIsReserved(): void
    {
        $this->configure(['handlers' => ['default' => []]]);

        $this->expectException(InvalidConfigurationException::class);

        self::bootKernel();
    }

    public function testAHandlerRouteRendersWithItsOwnRootViewVersionAndSharedProps(): void
    {
        self::bootKernel();
        $this->inertia()->share('site', 'frontend');
        $this->adminInertia()->share('panel', 'admin');

        $response = self::$kernel->handle(Request::create('/admin-page'));

        $this->assertIsInertiaView($response);
        $this->assertStringContainsString('data-handler="admin"', (string) $response->getContent());
        $this->assertStringContainsString('<div id="admin"></div>', (string) $response->getContent());

        $page = $this->getPage($response);
        $this->assertSame('Dashboard', $page['component']);
        $this->assertSame('admin-version', $page['version']);
        $this->assertSame('admin', $page['props']['panel']);
        $this->assertArrayNotHasKey('site', $page['props']);
    }

    public function testTheDefaultHandlerDoesNotSeeAnotherHandlersSharedProps(): void
    {
        self::bootKernel();
        $this->adminInertia()->share('panel', 'admin');

        $response = self::$kernel->handle(Request::create('/inertia-page'));

        $page = $this->getPage($response);
        $this->assertSame('app-version', $page['version']);
        $this->assertArrayNotHasKey('panel', $page['props']);
    }

    public function testTheAssetVersionIsCheckedAgainstTheRoutesHandler(): void
    {
        self::bootKernel();

        $current = self::$kernel->handle($this->makeRequest('/admin-page', headers: ['X-Inertia' => 'true', 'X-Inertia-Version' => 'admin-version']));
        $this->assertSame(200, $current->getStatusCode());

        // The frontend's version is stale for the admin app.
        $stale = self::$kernel->handle($this->makeRequest('/admin-page', headers: ['X-Inertia' => 'true', 'X-Inertia-Version' => 'app-version']));
        $this->assertSame(409, $stale->getStatusCode());
        $this->assertSame('admin-version', $stale->headers->get('X-Inertia-Version'));
    }

    public function testValidationErrorsAreSharedWithTheRoutesHandler(): void
    {
        $response = $this->makeMockRequest(
            fn () => $this->adminInertia()->render('Dashboard'),
            ['X-Inertia' => 'true', 'X-Inertia-Version' => 'admin-version'],
            uri: '/admin-url',
        );

        $this->assertArrayHasKey('errors', $this->getPage($response)['props']);
    }
}
