<?php

declare(strict_types=1);

namespace Hn\McpServer\Tests\Functional\Workspace;

use Hn\McpServer\Exception\McpException;
use Hn\McpServer\Http\McpEndpoint;
use Hn\McpServer\MCP\Tool\Record\ListTablesTool;
use Hn\McpServer\Service\OAuthService;
use Hn\McpServer\Service\WorkspaceContextService;
use Hn\McpServer\Tests\Functional\Traits\RestrictedEditorTrait;
use Hn\McpServer\ViewHelpers\DefaultWorkspaceTitleViewHelper;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

class DefaultWorkspaceTest extends FunctionalTestCase
{
    use RestrictedEditorTrait;

    private const UNRELATED_WORKSPACE_UID = 1;
    private const SECOND_WORKSPACE_UID = 2;

    protected array $coreExtensionsToLoad = [
        'workspaces',
        'frontend',
    ];

    protected array $testExtensionsToLoad = [
        'mcp_server',
    ];

    private mixed $previousRequest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/be_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/sys_workspace.csv');
        $this->importRestrictedEditorFixture();
        $this->previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['TYPO3_REQUEST'] = $this->previousRequest;
        parent::tearDown();
    }

    public function testDefaultWorkspaceIsUsedInsteadOfTheFirstWritableOne(): void
    {
        $this->setDefaultWorkspace(1, self::SECOND_WORKSPACE_UID);
        $beUser = $this->actAsBackendUser(1);

        $workspaceId = GeneralUtility::makeInstance(WorkspaceContextService::class)->switchToOptimalWorkspace($beUser);

        $this->assertSame(self::SECOND_WORKSPACE_UID, $workspaceId);
        $this->assertSame(self::SECOND_WORKSPACE_UID, (int)$beUser->workspace);
    }

    public function testDefaultWorkspaceOfAMemberIsUsed(): void
    {
        $this->setDefaultWorkspace(self::RESTRICTED_EDITOR_UID, self::EDITORIAL_WORKSPACE_UID);
        $beUser = $this->actAsBackendUser(self::RESTRICTED_EDITOR_UID);

        $workspaceId = GeneralUtility::makeInstance(WorkspaceContextService::class)->switchToOptimalWorkspace($beUser);

        $this->assertSame(self::EDITORIAL_WORKSPACE_UID, $workspaceId);
    }

    public function testDefaultWorkspaceTheUserMayNotWriteToIsRefused(): void
    {
        $this->setDefaultWorkspace(self::RESTRICTED_EDITOR_UID, self::UNRELATED_WORKSPACE_UID);
        $beUser = $this->actAsBackendUser(self::RESTRICTED_EDITOR_UID);

        $this->expectException(McpException::class);
        $this->expectExceptionMessage('may not write to it');
        GeneralUtility::makeInstance(WorkspaceContextService::class)->switchToOptimalWorkspace($beUser);
    }

    public function testDeletedDefaultWorkspaceIsRefused(): void
    {
        $this->setDefaultWorkspace(1, self::SECOND_WORKSPACE_UID);
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('sys_workspace')
            ->update('sys_workspace', ['deleted' => 1], ['uid' => self::SECOND_WORKSPACE_UID]);
        $beUser = $this->actAsBackendUser(1);

        $this->expectException(McpException::class);
        $this->expectExceptionMessage('does not exist');
        GeneralUtility::makeInstance(WorkspaceContextService::class)->switchToOptimalWorkspace($beUser);
    }

    public function testMissingDefaultWorkspaceIsRefusedWhenRequired(): void
    {
        $this->requireDefaultWorkspace();
        $beUser = $this->actAsBackendUser(self::RESTRICTED_EDITOR_UID);

        $this->expectException(McpException::class);
        $this->expectExceptionMessage('No MCP workspace is set');
        GeneralUtility::makeInstance(WorkspaceContextService::class)->switchToOptimalWorkspace($beUser);
    }

    public function testMissingDefaultWorkspaceFallsBackToTheFirstWritableOneWhenNotRequired(): void
    {
        $beUser = $this->actAsBackendUser(self::RESTRICTED_EDITOR_UID);

        $workspaceId = GeneralUtility::makeInstance(WorkspaceContextService::class)->switchToOptimalWorkspace($beUser);

        $this->assertSame(self::EDITORIAL_WORKSPACE_UID, $workspaceId);
    }

    public function testToolAnswersWithTheMessageWhenTheDefaultWorkspaceIsMissing(): void
    {
        $this->requireDefaultWorkspace();
        $this->actAsBackendUser(self::RESTRICTED_EDITOR_UID);

        $result = (new ListTablesTool())->execute([]);

        $this->assertTrue($result->isError, json_encode($result->jsonSerialize()));
        $this->assertStringContainsString('No MCP workspace is set', $result->content[0]->text);
    }

    public function testEndpointKeepsTheConnectionAndReturnsTheMessageInTheToolResult(): void
    {
        $this->requireDefaultWorkspace();
        $token = GeneralUtility::makeInstance(OAuthService::class)
            ->createToken(self::RESTRICTED_EDITOR_UID, 'default-workspace-test')['access_token'];

        $body = new Stream('php://temp', 'rw');
        $body->write(json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'ListTables',
                'arguments' => new \stdClass(),
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/client' => ['name' => 'default-workspace-test', 'version' => '1.0'],
                    'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
                ],
            ],
        ]));
        $body->rewind();
        $request = new ServerRequest(new Uri('https://example.com/mcp'), 'POST', $body, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $token,
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/call',
            'Mcp-Name' => 'ListTables',
        ]);
        $GLOBALS['TYPO3_REQUEST'] = $request;

        $response = (new McpEndpoint())($request);

        $raw = (string)$response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $raw);
        $decoded = json_decode($raw, true);
        $this->assertTrue($decoded['result']['isError'] ?? false, $raw);
        $this->assertStringContainsString('No MCP workspace is set', $decoded['result']['content'][0]['text'] ?? '', $raw);
    }

    public function testOnlyAdminsMayEditTheField(): void
    {
        $this->assertTrue($GLOBALS['TCA']['be_users']['columns']['tx_mcpserver_default_workspace']['exclude'] ?? false);
    }

    public function testViewHelperShowsTheTitleOfTheDefaultWorkspace(): void
    {
        $this->setDefaultWorkspace(self::RESTRICTED_EDITOR_UID, self::EDITORIAL_WORKSPACE_UID);

        $this->assertSame('Editorial workspace', $this->renderTitle(self::RESTRICTED_EDITOR_UID));
        $this->assertSame('', $this->renderTitle(1));
    }

    public function testBackendUserListTemplateOverrideIsRegistered(): void
    {
        $tsconfig = (string)file_get_contents(__DIR__ . '/../../../Configuration/page.tsconfig');
        $this->assertStringContainsString(
            'templates.typo3/cms-beuser.1765800000 = hn/typo3-mcp-server:Resources/Private/TemplateOverrides/Beuser',
            $tsconfig
        );
        foreach (['PaginatedList.html', 'PaginatedList.fluid.html'] as $file) {
            $partial = (string)file_get_contents(
                __DIR__ . '/../../../Resources/Private/TemplateOverrides/Beuser/Partials/BackendUser/' . $file
            );
            $this->assertStringContainsString('<mcp:defaultWorkspaceTitle backendUserUid="{backendUser.uid}" />', $partial, $file);
        }
    }

    private function renderTitle(int $backendUserUid): string
    {
        $viewHelper = new DefaultWorkspaceTitleViewHelper();
        $viewHelper->setArguments(['backendUserUid' => $backendUserUid]);
        return $viewHelper->render();
    }

    private function setDefaultWorkspace(int $backendUserUid, int $workspaceUid): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('be_users')
            ->update('be_users', ['tx_mcpserver_default_workspace' => $workspaceUid], ['uid' => $backendUserUid]);
    }

    private function requireDefaultWorkspace(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['mcp_server']['requireDefaultWorkspace'] = '1';
    }
}
