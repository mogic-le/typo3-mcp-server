<?php

declare(strict_types=1);

namespace Hn\McpServer\Tests\Functional\Service;

use Hn\McpServer\Service\OAuthService;
use Hn\McpServer\Tests\Functional\AbstractFunctionalTest;
use PHPUnit\Framework\Attributes\DataProvider;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Tests for the optional restriction of OAuth redirect URIs to configured prefixes.
 */
class OAuthRedirectUriRestrictionTest extends AbstractFunctionalTest
{
    private OAuthService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = GeneralUtility::makeInstance(OAuthService::class);
    }

    public function testEveryRedirectUriIsAcceptedWhileTheRestrictionIsOff(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['mcp_server']['allowedRedirectUriPrefixes'] = 'http://localhost:';

        $registered = $this->service->registerClient(['redirect_uris' => ['https://client.example/oauth/callback']]);
        $client = $this->service->getClient($registered['client_id']);

        $this->assertFalse($this->service->isRedirectUriRestricted());
        $this->assertTrue($this->service->isRedirectUriAllowed($client, 'https://client.example/oauth/callback'));
    }

    public function testRedirectUriWithAllowedPrefixIsAccepted(): void
    {
        $this->restrictRedirectUris('http://localhost:,https://client.example/oauth/');

        $uris = ['http://localhost:6274/oauth/callback', 'https://client.example/oauth/callback'];
        $registered = $this->service->registerClient(['redirect_uris' => $uris]);
        $client = $this->service->getClient($registered['client_id']);

        foreach ($uris as $uri) {
            $this->assertTrue($this->service->isRedirectUriAllowed($client, $uri), $uri);
        }
    }

    public static function refusedRedirectUriProvider(): array
    {
        return [
            'other host' => ['https://attacker.example/oauth/callback'],
            'other path' => ['https://client.example/other/callback'],
            'https instead of http' => ['https://localhost:6274/oauth/callback'],
        ];
    }

    #[DataProvider('refusedRedirectUriProvider')]
    public function testRedirectUriWithoutAllowedPrefixIsRefused(string $uri): void
    {
        $this->restrictRedirectUris('http://localhost:,https://client.example/oauth/');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid redirect_uri');
        $this->service->registerClient(['redirect_uris' => [$uri]]);
    }

    public function testEmptyPrefixListRefusesEveryClient(): void
    {
        $this->restrictRedirectUris('');

        $this->expectException(\InvalidArgumentException::class);
        $this->service->registerClient(['redirect_uris' => ['http://localhost:6274/oauth/callback']]);
    }

    public function testPrefixWithoutSeparatorAfterTheHostIsIgnored(): void
    {
        $this->restrictRedirectUris('https://client.example');

        $this->expectException(\InvalidArgumentException::class);
        $this->service->registerClient(['redirect_uris' => ['https://client.example.attacker.example/callback']]);
    }

    public function testClientRegisteredBeforeTheRestrictionIsRefusedAfterwards(): void
    {
        $registered = $this->service->registerClient(['redirect_uris' => ['https://client.example/oauth/callback']]);
        $this->restrictRedirectUris('http://localhost:');

        $client = $this->service->getClient($registered['client_id']);
        $this->assertFalse($this->service->isRedirectUriAllowed($client, 'https://client.example/oauth/callback'));
    }

    private function restrictRedirectUris(string $prefixes): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['mcp_server']['restrictRedirectUris'] = '1';
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['mcp_server']['allowedRedirectUriPrefixes'] = $prefixes;
    }
}
