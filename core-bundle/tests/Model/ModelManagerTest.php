<?php

declare(strict_types=1);

/*
 * This file is part of Contao.
 *
 * (c) Leo Feyer
 *
 * @license LGPL-3.0-or-later
 */

namespace Contao\CoreBundle\Tests\Model;

use Contao\Controller;
use Contao\CoreBundle\DataContainer\VirtualFieldsHandler;
use Contao\CoreBundle\Model\ModelManager;
use Contao\CoreBundle\Tests\TestCase;
use Contao\Database;
use Contao\DcaExtractor;
use Contao\Model;
use Contao\Model\Registry;
use Contao\System;
use Contao\Versions;
use Doctrine\DBAL\DriverManager;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;

class ModelManagerTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['TL_DCA']['tl_example']);
        $this->resetStaticProperties([Database::class, Model::class, Registry::class, System::class]);

        parent::tearDown();
    }

    public function testSavesVirtualFieldsAndVersionsOnlyChangedRecords(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE tl_example (id INTEGER PRIMARY KEY, title TEXT, storage TEXT, "order" INTEGER, tags BLOB, tstamp INTEGER DEFAULT 1)');

        $connection->executeStatement('CREATE TABLE tl_version (id INTEGER PRIMARY KEY, pid INTEGER, tstamp INTEGER, version INTEGER, fromTable TEXT, username TEXT, userid INTEGER, description VARCHAR(255), active INTEGER, data BLOB)');

        $dca = $this->createStub(DcaExtractor::class);
        $dca
            ->method('getVirtualFields')
            ->willReturn(['color' => 'storage'])
        ;
        $dca
            ->method('getVirtualTargets')
            ->willReturn(['storage'])
        ;

        $controller = $this->createAdapterStub(['loadDataContainer']);
        $controller
            ->method('loadDataContainer')
            ->willReturnCallback(
                static function (string $table): void {
                    $GLOBALS['TL_DCA'][$table]['config']['enableVersioning'] ??= true;
                },
            )
        ;

        $framework = $this->createContaoFrameworkStub(
            [Controller::class => $controller],
            [
                DcaExtractor::class => $dca,
                Registry::class => Registry::getInstance(),
                Versions::class => static fn (array $args) => new class(...$args) extends Versions {
                    public function __construct(string $table, int $id)
                    {
                        $this->strTable = $table;
                        $this->intPid = $id;
                    }

                    protected function getParentEntries($strTable, $intId): string
                    {
                        return '';
                    }
                },
            ],
        );

        $handler = new VirtualFieldsHandler($framework);
        $manager = new ModelManager($connection, $framework, $handler, $this->createStub(Security::class));

        $container = $this->getContainerWithContaoConfiguration();
        $container->set('database_connection', $connection);
        $container->set('contao.data_container.virtual_fields_handler', $handler);
        $container->set('contao.model.manager', $manager);
        $container->set('monolog.logger.contao.general', new NullLogger());

        System::setContainer($container);

        $model = new class extends Model {
            protected static $strTable = 'tl_example';

            public function __construct()
            {
            }

            public static function getUniqueFields(): array
            {
                return [];
            }
        };

        $GLOBALS['TL_DCA']['tl_example']['fields']['tags']['eval']['versionize'] = false;

        $model->order = false;
        $model->tags = ['one', 'two'];
        $model->title = 'First';
        $model->color = 'blue';

        $manager->save($model);
        $this->assertSame(1, $model->id);
        $this->assertSame('blue', $model->color);
        $this->assertFalse($model->isModified());

        $this->assertSame(0, $connection->fetchOne('SELECT "order" FROM tl_example'));
        $this->assertSame(serialize(['one', 'two']), $connection->fetchOne('SELECT tags FROM tl_example'));

        $model->markModified('title');
        $manager->save($model);

        $model->tags = ['three'];

        $manager->save($model);
        $this->assertSame(1, $connection->fetchOne('SELECT COUNT(*) FROM tl_version'));

        $connection->executeStatement('ALTER TABLE tl_example ADD COLUMN extra TEXT');
        $model->extra = 'ignored';
        $manager->save($model);
        $this->assertNull($connection->fetchOne('SELECT extra FROM tl_example'));

        $manager->reset();

        $connection->update('tl_example', ['title' => 'Second'], ['id' => 1]);

        $model->extra = 'new';
        $model->color = 'red';

        $this->assertSame($model, $model->save());

        $manager->save($model);
        $this->assertSame(['title' => 'Second', 'storage' => '{"color":"red"}'], $connection->fetchAssociative('SELECT title, storage FROM tl_example'));

        $this->assertSame('new', $connection->fetchOne('SELECT extra FROM tl_example'));

        $GLOBALS['TL_DCA']['tl_example']['config']['enableVersioning'] = false;
        $model->title = 'Third';
        $manager->save($model);
        $this->assertSame('Third', $connection->fetchOne('SELECT title FROM tl_example'));

        $this->assertSame(['First', 'Second'], $connection->fetchFirstColumn('SELECT description FROM tl_version WHERE fromTable=? AND pid=? ORDER BY version', ['tl_example', 1]));

        // Capture the original record if versioning was enabled after the insert
        $connection->delete('tl_version', ['pid' => 1]);
        $GLOBALS['TL_DCA']['tl_example']['config']['enableVersioning'] = true;
        $model->title = 'Fourth';

        $manager->save($model);
        $this->assertSame(['Third', 'Fourth'], $connection->fetchFirstColumn('SELECT description FROM tl_version ORDER BY version'));

        $this->expectException(\RuntimeException::class);

        $manager->save($model->cloneDetached());
    }
}
