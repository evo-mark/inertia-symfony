<?php

declare(strict_types=1);

namespace EvoMark\InertiaSymfonyBundle\Tests\EventListener;

use EvoMark\InertiaSymfonyBundle\Tests\Fixtures\TestKernel;
use EvoMark\InertiaSymfonyBundle\Tests\TestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * The `csrf` option: the XSRF-TOKEN cookie, and the X-XSRF-TOKEN header (or
 * `_token` field) required on unsafe requests, as Inertia's HTTP client sends it.
 */
final class CsrfListenerTest extends TestCase
{
    private function client(): KernelBrowser
    {
        return new KernelBrowser(self::bootKernel());
    }

    /**
     * A client holding a session and its token cookie, as after loading a page.
     */
    private function clientWithToken(): KernelBrowser
    {
        $client = $this->client();
        $client->request('GET', '/example-url');

        $this->assertNotNull($client->getCookieJar()->get('XSRF-TOKEN'), 'A page load sends the token cookie.');

        return $client;
    }

    private function token(KernelBrowser $client): string
    {
        return (string) $client->getCookieJar()->get('XSRF-TOKEN')?->getValue();
    }

    private function assertStatus(int $expected, KernelBrowser $client): void
    {
        $this->assertSame($expected, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
    }

    public function testItIsOffByDefault(): void
    {
        $client = $this->client();
        $client->request('POST', '/example-url');

        $this->assertStatus(200, $client);
        $this->assertNull($client->getCookieJar()->get('XSRF-TOKEN'));
    }

    public function testResponsesCarryAScriptReadableTokenCookie(): void
    {
        $this->configure(['csrf' => true]);

        $client = $this->client();
        $client->request('GET', '/example-url');

        $cookies = $client->getResponse()->headers->getCookies();
        $cookie = array_values(array_filter($cookies, static fn ($cookie): bool => 'XSRF-TOKEN' === $cookie->getName()))[0] ?? null;

        $this->assertNotNull($cookie);
        $this->assertNotSame('', $cookie->getValue());
        $this->assertFalse($cookie->isHttpOnly(), 'The Inertia client must be able to read it.');
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
    }

    public function testTheHeaderTheInertiaClientSendsIsAccepted(): void
    {
        $this->configure(['csrf' => true]);

        // A body, so the Inertia request isn't redirected back as an empty response.
        TestKernel::$controller = static fn (): string => 'saved';

        $client = $this->clientWithToken();
        $client->request('POST', '/example-url', server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_XSRF_TOKEN' => $this->token($client)]);

        $this->assertStatus(200, $client);
    }

    public function testEveryIssuedTokenStaysValidForTheSession(): void
    {
        $this->configure(['csrf' => true]);

        $client = $this->clientWithToken();
        $first = $this->token($client);
        $client->request('GET', '/example-url');

        $this->assertNotSame($first, $this->token($client), 'Each response masks the token afresh.');

        $client->request('PUT', '/example-url', server: ['HTTP_X_XSRF_TOKEN' => $first]);

        $this->assertStatus(200, $client);
    }

    public function testUnsafeRequestsWithoutAValidTokenAreRejected(): void
    {
        $this->configure(['csrf' => true]);

        $client = $this->clientWithToken();

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $client->request($method, '/example-url');
            $this->assertStatus(419, $client);
        }

        $client->request('POST', '/example-url', server: ['HTTP_X_XSRF_TOKEN' => 'forged']);
        $this->assertStatus(419, $client);
    }

    public function testATokenFromAnotherSessionIsRejected(): void
    {
        $this->configure(['csrf' => true]);

        $token = $this->token($this->clientWithToken());

        $client = $this->clientWithToken();
        $client->request('POST', '/example-url', server: ['HTTP_X_XSRF_TOKEN' => $token]);

        $this->assertStatus(419, $client);
    }

    public function testSafeRequestsAreNotChecked(): void
    {
        $this->configure(['csrf' => true]);

        $client = $this->client();

        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $client->request($method, '/example-url');
            $this->assertStatus(200, $client);
        }
    }

    public function testFormsSubmittedWithoutTheClientCanSendTheTokenField(): void
    {
        $this->configure(['csrf' => true]);

        $client = $this->clientWithToken();
        $client->request('POST', '/example-url', ['_token' => $this->token($client)]);
        $this->assertStatus(200, $client);

        $client->request('POST', '/example-url', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['_token' => $this->token($client)]));
        $this->assertStatus(200, $client);

        $client->request('POST', '/example-url', ['_token' => ['not', 'a', 'string']]);
        $this->assertStatus(419, $client);
    }

    public function testTheTokenFieldCanBeTurnedOff(): void
    {
        $this->configure(['csrf' => ['enabled' => true, 'field_name' => null]]);

        $client = $this->clientWithToken();
        $client->request('POST', '/example-url', ['_token' => $this->token($client)]);

        $this->assertStatus(419, $client);
    }

    public function testCookieAndHeaderNamesAreConfigurable(): void
    {
        $this->configure(['csrf' => ['enabled' => true, 'cookie_name' => 'CSRF', 'header_name' => 'X-CSRF']]);

        $client = $this->client();
        $client->request('GET', '/example-url');
        $token = (string) $client->getCookieJar()->get('CSRF')?->getValue();

        $this->assertNotSame('', $token);
        $this->assertNull($client->getCookieJar()->get('XSRF-TOKEN'));

        $client->request('POST', '/example-url', server: ['HTTP_X_XSRF_TOKEN' => $token]);
        $this->assertStatus(419, $client);

        $client->request('POST', '/example-url', server: ['HTTP_X_CSRF' => $token]);
        $this->assertStatus(200, $client);
    }

    public function testRoutesAndPathsCanOptOut(): void
    {
        $this->configure(['csrf' => ['enabled' => true, 'except' => ['^/webhooks/']]]);

        $client = $this->client();

        $client->request('POST', '/example-url/csrf-exempt');
        $this->assertStatus(200, $client);

        $client->request('POST', '/webhooks/stripe');
        $this->assertStatus(200, $client);

        $this->assertNull($client->getCookieJar()->get('XSRF-TOKEN'), 'Opted-out routes are not sent the cookie.');
    }

    public function testEachHandlerOptsInSeparately(): void
    {
        $this->configure(['handlers' => ['admin' => [
            'root_view' => 'admin.html.twig',
            'testing' => ['ensure_pages_exist' => false],
            'csrf' => true,
        ]]]);

        $client = $this->client();

        $client->request('POST', '/example-url');
        $this->assertStatus(200, $client);

        $client->request('POST', '/admin-url');
        $this->assertStatus(419, $client);

        $client->request('GET', '/admin-url');
        $client->request('POST', '/admin-url', server: ['HTTP_X_XSRF_TOKEN' => $this->token($client)]);
        $this->assertStatus(200, $client);
    }

    public function testHandlersSharingACookieMustShareTheTokenId(): void
    {
        $this->configure([
            'csrf' => true,
            'handlers' => ['admin' => ['csrf' => ['enabled' => true, 'token_id' => 'admin']]],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('different token IDs');

        self::bootKernel();
    }

    public function testTheCookieIsSecureOverHttps(): void
    {
        $this->configure(['csrf' => true]);

        $client = $this->client();
        $client->request('GET', 'https://localhost/example-url');

        $cookie = $client->getCookieJar()->get('XSRF-TOKEN', '/', 'localhost');

        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertTrue($cookie->isSecure());
    }
}
