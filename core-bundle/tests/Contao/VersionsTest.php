<?php

declare(strict_types=1);

/*
 * This file is part of Contao.
 *
 * (c) Leo Feyer
 *
 * @license LGPL-3.0-or-later
 */

namespace Contao\CoreBundle\Tests\Contao;

use Contao\BackendTemplate;
use Contao\CoreBundle\DataContainer\DataContainerOperationsBuilder;
use Contao\CoreBundle\DataContainer\DcaUrlAnalyzer;
use Contao\CoreBundle\Pagination\PaginationFactory;
use Contao\CoreBundle\Tests\TestCase;
use Contao\System;
use Contao\Versions;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

class VersionsTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->resetStaticProperties([System::class]);

        parent::tearDown();
    }

    #[DataProvider('getEditUrls')]
    public function testResolvesOperationsWhenRenderingTheVersionList(string|null $url): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE tl_page (id INTEGER PRIMARY KEY)');
        $connection->insert('tl_page', ['id' => 42]);
        $connection->executeStatement('CREATE TABLE tl_version (pid INTEGER, tstamp INTEGER, version INTEGER, fromTable TEXT, username TEXT, userid INTEGER, description TEXT, active INTEGER)');
        $connection->insert('tl_version', ['pid' => 42, 'fromTable' => 'tl_page', 'description' => 'Page', 'version' => 2, 'tstamp' => 1]);

        $security = $this->createStub(Security::class);
        $security
            ->method('isGranted')
            ->willReturn(true)
        ;

        $analyzer = $this->createMock(DcaUrlAnalyzer::class);
        $analyzer
            ->expects($this->once())
            ->method('getEditUrl')
            ->with('tl_page', 42)
            ->willReturn($url)
        ;

        $links = [];

        $operations = $this->createStub(DataContainerOperationsBuilder::class);
        $operations
            ->method('initialize')
            ->willReturnSelf()
        ;
        $operations
            ->method('append')
            ->willReturnCallback(
                static function (array $operation) use (&$links, $operations) {
                    $links[] = $operation['href'];

                    return $operations;
                },
            )
        ;

        $container = $this->getContainerWithContaoConfiguration();
        $container->set('database_connection', $connection);
        $container->set('security.helper', $security);
        $container->set('contao.pagination.factory', new PaginationFactory(new RequestStack()));
        $container->set('contao.data_container.dca_url_analyzer', $analyzer);
        $container->set('contao.data_container.operations_builder', $operations);
        $container->set('translator', $this->createStub(TranslatorInterface::class));
        $container->set('twig', $this->createStub(Environment::class));

        System::setContainer($container);

        $template = new \ReflectionClass(BackendTemplate::class)->newInstanceWithoutConstructor();
        Versions::addToTemplate($template);

        $this->assertSame([$url, $url ? $url.'&from=1&to=2&versions=1' : null], $links);
    }

    public static function getEditUrls(): iterable
    {
        yield ['/contao?do=page&act=edit&id=42'];
        yield [null];
    }
}
