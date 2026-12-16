<?php

declare(strict_types=1);

namespace Hn\McpServer\Tests\Functional\Controller;

use Hn\McpServer\Controller\McpServerModuleController;
use Hn\McpServer\Service\OAuthService;
use Hn\McpServer\Tests\Functional\Traits\RestrictedEditorTrait;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

class McpServerModuleControllerAdminTokensTest extends FunctionalTestCase
{
    use RestrictedEditorTrait;

    private const ADMIN_UID = 1;

    protected array $coreExtensionsToLoad = [
        'workspaces',
        'frontend',
    ];

    protected array $testExtensionsToLoad = [
        'mcp_server',
    ];

    private OAuthService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/be_users.csv');
        $this->importRestrictedEditorFixture();
        $this->service = GeneralUtility::makeInstance(OAuthService::class);
    }

    public function testAdminSeesTheTokensOfAllUsers(): void
    {
        $this->service->createDirectAccessToken(self::ADMIN_UID, 'admin-token');
        $this->service->createDirectAccessToken(self::RESTRICTED_EDITOR_UID, 'editor-token');
        $this->actAsBackendUser(self::ADMIN_UID);

        $data = $this->decode($this->controller()->getAllTokensAction($this->request([])), 200);

        $owners = array_column($data['tokens'], 'username', 'client_name');
        $this->assertSame('admin', $owners['admin-token']);
        $this->assertSame('restricted_editor', $owners['editor-token']);
    }

    public function testTokensOfAllUsersAreMarkedAsManualOrOAuth(): void
    {
        $redirectUri = 'https://client.example/oauth/callback';
        $client = $this->service->registerClient(['client_name' => 'Claude', 'redirect_uris' => [$redirectUri]]);
        $code = $this->service->createAuthorizationCode(self::RESTRICTED_EDITOR_UID, 'Claude', $redirectUri, '', 'S256', $client['client_id']);
        $this->assertNotNull($this->service->exchangeCodeForToken($code, null, null, $redirectUri, $client['client_id']));
        $this->service->createDirectAccessToken(self::RESTRICTED_EDITOR_UID, 'manual-token');
        $this->actAsBackendUser(self::ADMIN_UID);

        $data = $this->decode($this->controller()->getAllTokensAction($this->request([])), 200);

        $manual = array_column($data['tokens'], 'manual', 'client_name');
        $this->assertTrue($manual['manual-token']);
        $this->assertFalse($manual['Claude']);
    }

    public function testNonAdminCannotSeeTheTokensOfAllUsers(): void
    {
        $this->actAsBackendUser(self::RESTRICTED_EDITOR_UID);

        $this->decode($this->controller()->getAllTokensAction($this->request([])), 403);
    }

    public function testAdminRevokesATokenOfAnotherUser(): void
    {
        $plainToken = $this->service->createDirectAccessToken(self::RESTRICTED_EDITOR_UID, 'editor-token');
        $this->actAsBackendUser(self::ADMIN_UID);

        $this->decode($this->controller()->revokeTokenAction($this->request([
            'tokenId' => $this->tokenUid($plainToken),
            'beUserId' => self::RESTRICTED_EDITOR_UID,
        ])), 200);

        $this->assertNull($this->service->validateToken($plainToken));
    }

    public function testNonAdminCannotRevokeATokenOfAnotherUser(): void
    {
        $plainToken = $this->service->createDirectAccessToken(self::EDITOR_WITHOUT_WORKSPACE_UID, 'other-token');
        $this->actAsBackendUser(self::RESTRICTED_EDITOR_UID);

        $this->decode($this->controller()->revokeTokenAction($this->request([
            'tokenId' => $this->tokenUid($plainToken),
            'beUserId' => self::EDITOR_WITHOUT_WORKSPACE_UID,
        ])), 403);
        $this->decode($this->controller()->revokeTokenAction($this->request([
            'tokenId' => $this->tokenUid($plainToken),
        ])), 404);

        $this->assertNotNull($this->service->validateToken($plainToken));
    }

    public function testAdminRevokesAllTokensOfAnotherUserOnly(): void
    {
        $editorTokens = [
            $this->service->createDirectAccessToken(self::RESTRICTED_EDITOR_UID, 'editor-token-1'),
            $this->service->createDirectAccessToken(self::RESTRICTED_EDITOR_UID, 'editor-token-2'),
        ];
        $adminToken = $this->service->createDirectAccessToken(self::ADMIN_UID, 'admin-token');
        $this->actAsBackendUser(self::ADMIN_UID);

        $this->decode($this->controller()->revokeAllTokensAction($this->request([
            'beUserId' => self::RESTRICTED_EDITOR_UID,
        ])), 200);

        foreach ($editorTokens as $editorToken) {
            $this->assertNull($this->service->validateToken($editorToken));
        }
        $this->assertNotNull($this->service->validateToken($adminToken));
    }

    public function testNonAdminCannotRevokeAllTokensOfAnotherUser(): void
    {
        $plainToken = $this->service->createDirectAccessToken(self::EDITOR_WITHOUT_WORKSPACE_UID, 'other-token');
        $this->actAsBackendUser(self::RESTRICTED_EDITOR_UID);

        $this->decode($this->controller()->revokeAllTokensAction($this->request([
            'beUserId' => self::EDITOR_WITHOUT_WORKSPACE_UID,
        ])), 403);

        $this->assertNotNull($this->service->validateToken($plainToken));
    }

    public function testAdminCreatesATokenForAnotherUserWithTheManualTokenLifetime(): void
    {
        $this->actAsBackendUser(self::ADMIN_UID);
        $before = time();

        $data = $this->decode($this->controller()->createTokenAction($this->request([
            'clientName' => 'for-editor',
            'beUserId' => self::RESTRICTED_EDITOR_UID,
        ])), 200);

        $tokenInfo = $this->service->validateToken($data['token']);
        $this->assertSame(self::RESTRICTED_EDITOR_UID, $tokenInfo['be_user_uid']);
        $expires = (int)$this->tokenRow($data['token'])['expires'];
        $this->assertGreaterThanOrEqual($before + $this->service->getManualTokenLifetime(), $expires);
        $this->assertLessThanOrEqual(time() + $this->service->getManualTokenLifetime(), $expires);
    }

    public function testNonAdminCannotCreateATokenForAnotherUser(): void
    {
        $this->actAsBackendUser(self::RESTRICTED_EDITOR_UID);

        $this->decode($this->controller()->createTokenAction($this->request([
            'clientName' => 'for-other',
            'beUserId' => self::EDITOR_WITHOUT_WORKSPACE_UID,
        ])), 403);

        $this->assertSame([], $this->service->getUserTokens(self::EDITOR_WITHOUT_WORKSPACE_UID));
    }

    public function testAdminCannotCreateATokenForADisabledUser(): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('be_users')
            ->update('be_users', ['disable' => 1], ['uid' => self::EDITOR_WITHOUT_WORKSPACE_UID]);
        $this->actAsBackendUser(self::ADMIN_UID);

        $this->decode($this->controller()->createTokenAction($this->request([
            'clientName' => 'for-disabled',
            'beUserId' => self::EDITOR_WITHOUT_WORKSPACE_UID,
        ])), 404);

        $this->assertSame([], $this->service->getUserTokens(self::EDITOR_WITHOUT_WORKSPACE_UID));
    }

    public function testNonAdminStillCreatesAndRevokesOwnTokens(): void
    {
        $this->actAsBackendUser(self::RESTRICTED_EDITOR_UID);

        $data = $this->decode($this->controller()->createTokenAction($this->request(['clientName' => 'own-token'])), 200);
        $this->assertSame(self::RESTRICTED_EDITOR_UID, $this->service->validateToken($data['token'])['be_user_uid']);

        $this->decode($this->controller()->revokeTokenAction($this->request([
            'tokenId' => $this->tokenUid($data['token']),
        ])), 200);
        $this->assertNull($this->service->validateToken($data['token']));
    }

    public function testActiveBackendUsersLeaveOutDisabledUsersAndTheCliUser(): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('be_users')
            ->insert('be_users', ['uid' => 7, 'pid' => 0, 'username' => '_cli_', 'admin' => 1]);
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('be_users')
            ->update('be_users', ['disable' => 1], ['uid' => self::EDITOR_WITHOUT_WORKSPACE_UID]);

        $users = $this->service->getActiveBackendUsers();

        $this->assertSame([self::ADMIN_UID => 'admin', self::RESTRICTED_EDITOR_UID => 'restricted_editor'], $users);
    }

    private function controller(): McpServerModuleController
    {
        return $this->get(McpServerModuleController::class);
    }

    private function request(array $body): ServerRequest
    {
        return (new ServerRequest('https://example.com/typo3/ajax/mcp-server', 'POST'))->withParsedBody($body);
    }

    private function decode(ResponseInterface $response, int $expectedStatus): array
    {
        $body = (string)$response->getBody();
        $this->assertSame($expectedStatus, $response->getStatusCode(), $body);
        return json_decode($body, true);
    }

    private function tokenRow(string $plainToken): array
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tx_mcpserver_access_tokens');
        return $queryBuilder->select('*')
            ->from('tx_mcpserver_access_tokens')
            ->where($queryBuilder->expr()->eq('token', $queryBuilder->createNamedParameter(hash('sha256', $plainToken))))
            ->executeQuery()
            ->fetchAssociative();
    }

    private function tokenUid(string $plainToken): int
    {
        return (int)$this->tokenRow($plainToken)['uid'];
    }
}
