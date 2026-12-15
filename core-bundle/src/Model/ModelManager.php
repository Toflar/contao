<?php

declare(strict_types=1);

/*
 * This file is part of Contao.
 *
 * (c) Leo Feyer
 *
 * @license LGPL-3.0-or-later
 */

namespace Contao\CoreBundle\Model;

use Contao\Controller;
use Contao\CoreBundle\DataContainer\VirtualFieldsHandler;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\DcaExtractor;
use Contao\Model;
use Contao\Model\Registry;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;

class ModelManager implements ResetInterface
{
    private Registry|null $registry = null;

    /**
     * @var array<string, DcaExtractor>
     */
    private array $extractors = [];

    /**
     * @var array<string, array<string, true>>
     */
    private array $fields = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
        private readonly VirtualFieldsHandler $virtualFieldsHandler,
        private readonly Security $security,
    ) {
    }

    public function reset(): void
    {
        $this->registry = null;
        $this->extractors = [];
        $this->fields = [];
    }

    public function save(Model $model): void
    {
        $modified = $model->getModifiedFieldsForSave();
        $table = $model::getTable();
        $update = $this->getRegistry()->isRegistered($model);

        // createInstance() calls DcaExtractor::getInstance() to reuse one extractor per table
        $dca = $this->extractors[$table] ??= $this->framework->createInstance(DcaExtractor::class, [$table]);
        $data = $this->getSaveData($model, $dca, $update ? $modified : null);

        if (!$data) {
            return;
        }

        [$data, $types] = $this->prepareValues($data, $dca);
        $table = $this->connection->quoteSingleIdentifier($table);
        $pk = $model::getPk();

        if ($update) {
            // Track primary key changes
            $id = $modified[$pk] ?? $model->$pk ?? throw new \RuntimeException('The primary key has not been set');

            // Keep the original record if it has no version history yet (see #7415 and #8301)
            $versions = $this->getVersions($model, $modified['id'] ?? $model->id);
            $versions?->initialize();

            $this->connection->update($table, $data, [$this->connection->quoteSingleIdentifier($pk) => $id], $types);
            $model->completeSave(Model::UPDATE);

            if (isset($modified['id']) && $modified['id'] !== $model->id) {
                $versions = $this->getVersions($model, $model->id);
            }
        } else {
            $this->connection->insert($table, $data, $types);

            if ('id' === $pk) {
                $model->id = (int) $this->connection->lastInsertId();
            }

            $model->completeSave(Model::INSERT);

            $this->getRegistry()->register($model);

            // Create the initial version after the database has assigned the ID (see #7816)
            $versions = $this->getVersions($model, $model->id);
        }

        $versions?->create(!$this->security->getUser());
    }

    private function getRegistry(): Registry
    {
        // createInstance() calls Registry::getInstance() to reuse the process-wide singleton
        return $this->registry ??= $this->framework->createInstance(Registry::class);
    }

    private function getSaveData(Model $model, DcaExtractor $dca, array|null $modified): array
    {
        $table = $model::getTable();
        $fields = $this->fields[$table] ??= $this->getFields($table);
        $row = $this->virtualFieldsHandler->combineFields($model->row(), $table);

        if (null !== $modified) {
            // Mark virtual field targets as modified if a virtual field is modified
            foreach ($dca->getVirtualFields() as $field => $target) {
                if (\array_key_exists($field, $modified)) {
                    $modified[$target] = true;
                }
            }

            // Only update modified fields
            $row = array_intersect_key($row, $modified);
        }

        // Remove fields that do not exist in the database
        return $model->prepareSave(array_intersect_key($row, $fields));
    }

    private function getFields(string $table): array
    {
        $fields = [];

        foreach ($this->connection->createSchemaManager()->introspectTableColumnsByUnquotedName($table) as $column) {
            $fields[$column->getObjectName()->getIdentifier()->getValue()] = true;
        }

        return $fields;
    }

    private function prepareValues(array $data, DcaExtractor $dca): array
    {
        $values = [];
        $types = [];
        $targets = $dca->getVirtualTargets();

        foreach ($data as $field => $value) {
            $column = $this->connection->quoteSingleIdentifier($field);

            // Ensure JSON data type for virtual field targets when saving to database
            if (\in_array($field, $targets, true)) {
                $types[$column] = Types::JSON;
            } elseif (\is_bool($value)) {
                $types[$column] = ParameterType::BOOLEAN;
            } elseif (null !== $value && !\is_scalar($value)) {
                $value = serialize($value);
            }

            $values[$column] = $value;
        }

        return [$values, $types];
    }

    private function getVersions(Model $model, int|string|null $id): Versions|null
    {
        $table = $model::getTable();
        $this->framework->getAdapter(Controller::class)->loadDataContainer($table);

        if (null === $id || !($GLOBALS['TL_DCA'][$table]['config']['enableVersioning'] ?? false)) {
            return null;
        }

        return $this->framework->createInstance(Versions::class, [$table, $id]);
    }
}
