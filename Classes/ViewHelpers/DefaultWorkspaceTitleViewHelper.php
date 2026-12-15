<?php

declare(strict_types=1);

namespace Hn\McpServer\ViewHelpers;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

final class DefaultWorkspaceTitleViewHelper extends AbstractViewHelper
{
    public function initializeArguments(): void
    {
        $this->registerArgument('backendUserUid', 'int', 'uid of the backend user', true);
    }

    public function render(): string
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('be_users');
        $queryBuilder->getRestrictions()->removeAll();
        $title = $queryBuilder
            ->select('w.title')
            ->from('be_users', 'u')
            ->join('u', 'sys_workspace', 'w', $queryBuilder->expr()->eq(
                'w.uid',
                $queryBuilder->quoteIdentifier('u.tx_mcpserver_default_workspace')
            ))
            ->where(
                $queryBuilder->expr()->eq(
                    'u.uid',
                    $queryBuilder->createNamedParameter((int)$this->arguments['backendUserUid'], Connection::PARAM_INT)
                ),
                $queryBuilder->expr()->eq('w.deleted', 0)
            )
            ->executeQuery()
            ->fetchOne();

        return (string)($title ?: '');
    }
}
