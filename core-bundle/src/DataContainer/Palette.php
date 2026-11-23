<?php

declare(strict_types=1);

/*
 * This file is part of Contao.
 *
 * (c) Leo Feyer
 *
 * @license LGPL-3.0-or-later
 */

namespace Contao\CoreBundle\DataContainer;

use Contao\CoreBundle\Util\ArrayTree;
use Contao\StringUtil;

class Palette implements \Stringable
{
    final public const POSITION_BEFORE = 'before';

    final public const POSITION_AFTER = 'after';

    final public const POSITION_PREPEND = 'prepend';

    final public const POSITION_APPEND = 'append';

    /**
     * The manipulation API addresses named legends by key and unnamed groups by number.
     *
     * @var array<string|int, array{fields: array<string>, hide: bool, legend?: string}>
     */
    private array $config;

    /**
     * Preserve the declared legend classes and positions until the palette is edited.
     *
     * @var list<array{key: string, class: string, fields: list<string>}>|null
     */
    private array|null $declaredBoxes = [];

    public function __construct(string $palette = '')
    {
        $groups = [];
        $legendCount = 0;

        foreach (StringUtil::trimsplit(';', trim($palette)) as $group) {
            $fields = StringUtil::trimsplit(',', $group);
            $this->declaredBoxes[] = $this->parseBox($fields);

            if ([] === $fields) {
                continue;
            }

            $hide = false;

            if (preg_match('#{(.+?)(:collapsed|:hide)?}#', (string) $fields[0], $matches)) {
                $legend = $matches[1];
                $hide = isset($matches[2]);

                array_shift($fields);
            } else {
                $legend = $legendCount++;
            }

            $groups[] = ['legend' => $legend, 'fields' => $fields, 'hide' => $hide];
        }

        // Make sure there is at least one legend
        $this->config = [] === $groups ? [['fields' => [], 'hide' => false]] : $this->indexGroups($groups);
    }

    /**
     * @return list<array{key: string, class: string, fields: list<string>}>
     */
    public function getBoxes(): array
    {
        if (null !== $this->declaredBoxes) {
            return $this->declaredBoxes;
        }

        $boxes = [];

        foreach ($this->config as $groupKey => $group) {
            $legend = $group['legend'] ?? $groupKey;
            [$key, $class] = \is_int($legend) ? ['', ''] : explode(':', $legend, 2) + ['', ''];
            $boxes[] = ['key' => $key, 'class' => $group['hide'] ? 'hide' : $class, 'fields' => array_values($group['fields'])];
        }

        return $boxes;
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    /**
     * Subpalettes are branches keyed by selector, fields are leaves.
     */
    public function getFieldTree(): ArrayTree
    {
        $tree = new ArrayTree();

        foreach ($this->getBoxes() as $box) {
            foreach ($box['fields'] as $entry) {
                if ('[EOF]' === $entry) {
                    $tree->up();
                } elseif (str_starts_with($entry, '[') && str_ends_with($entry, ']')) {
                    $tree->enterChildNode(substr($entry, 1, -1));
                } else {
                    $tree->addContentNode($entry);
                }
            }
        }

        return $tree;
    }

    public function hasLegend(string $legend): bool
    {
        return isset($this->config[$legend]);
    }

    /**
     * @param list<string>|string|null $parents Optionally filter for a legend
     */
    public function hasField(string $field, array|string|null $parents = null): bool
    {
        $parents = $parents ? (array) $parents : null;

        foreach ($this->config as $key => $legendConfig) {
            if (null !== $parents && !\in_array($legendConfig['legend'] ?? $key, $parents, true)) {
                continue;
            }

            if (\in_array($field, $legendConfig['fields'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Having the same field in multiple legends is not supported by Contao, so we
     * don't handle that case.
     */
    public function getLegendForField(string $name): int|string|null
    {
        $key = $this->findGroupForField($this->config, $name);

        return null === $key ? null : ($this->config[$key]['legend'] ?? $key);
    }

    /**
     * If the legend already exists, nothing will be changed.
     *
     * @throws PalettePositionException
     */
    public function addLegend(string $name, array|string|null $parents = null, string $position = self::POSITION_AFTER, bool $hide = false): self
    {
        $this->validatePosition($position);

        // Legend already exists, do nothing
        if ($this->hasLegend($name)) {
            return $this;
        }

        $this->declaredBoxes = null;
        $template = [$name => ['fields' => [], 'hide' => $hide]];

        if (self::POSITION_PREPEND === $position) {
            $this->config = $template + $this->config;

            return $this;
        }

        if (self::POSITION_APPEND === $position) {
            $this->config += $template;

            return $this;
        }

        foreach ((array) $parents as $parent) {
            if (\array_key_exists($parent, $this->config)) {
                $offset = array_search($parent, array_keys($this->config), true);
                $offset += (int) (self::POSITION_AFTER === $position);

                // Necessary because array_splice() would remove the keys from the replacement array
                $before = \array_slice($this->config, 0, $offset, true);
                $after = \array_slice($this->config, $offset, null, true);
                $this->config = $before + $template + $after;

                return $this;
            }
        }

        // If everything fails, append the new legend at the end
        $this->config += $template;

        return $this;
    }

    /**
     * If $position is PREPEND or APPEND, pass a legend as parent; otherwise pass a
     * field name.
     *
     * @throws PalettePositionException
     */
    public function addField(array|string $name, array|string|null $parent = null, string $position = self::POSITION_AFTER, \Closure|array|string|null $fallback = null, string $fallbackPosition = self::POSITION_APPEND, bool $skipLegends = false): self
    {
        $this->validatePosition($position);

        if (self::POSITION_BEFORE === $fallbackPosition || self::POSITION_AFTER === $fallbackPosition) {
            throw new PalettePositionException('Fallback legend position can only be PREPEND or APPEND');
        }

        $declaredBoxes = $this->declaredBoxes;
        $originalConfig = null !== $declaredBoxes ? $this->config : null;
        $this->declaredBoxes = null;

        try {
            if (self::POSITION_PREPEND === $position || self::POSITION_APPEND === $position) {
                $this->addFieldsToLegend((array) $name, (array) $parent, $position, $fallback, $fallbackPosition, $skipLegends);
            } else {
                $this->addFieldsToField((array) $name, (array) $parent, $position, $fallback, $fallbackPosition, $skipLegends);
            }
        } finally {
            if ($originalConfig === $this->config) {
                $this->declaredBoxes = $declaredBoxes;
            }
        }

        return $this;
    }

    /**
     * If no legend is given, the field is removed everywhere.
     */
    public function removeField(array|string $name, string|null $legend = null): self
    {
        $names = (array) $name;

        foreach ($this->config as $key => $group) {
            if (null === $legend || ($group['legend'] ?? $key) === $legend) {
                $remaining = $this->filterFields($group['fields'], $names);

                if ($remaining !== $group['fields']) {
                    $this->config[$key]['fields'] = $remaining;
                    $this->declaredBoxes = null;
                }
            }
        }

        return $this;
    }

    public function toString(): string
    {
        $palette = '';

        foreach ($this->config as $key => $group) {
            if (\count($group['fields']) < 1) {
                continue;
            }

            if ('' !== $palette) {
                $palette .= ';';
            }

            $legend = $group['legend'] ?? $key;

            if (!\is_int($legend)) {
                $palette .= \sprintf('{%s%s},', $legend, $group['hide'] ? ':hide' : '');
            }

            $palette .= implode(',', $group['fields']);
        }

        return $palette;
    }

    private function filterFields(array $fields, array $names): array
    {
        $remaining = [];
        $depth = 0;

        foreach ($fields as $field) {
            if ('[EOF]' === $field && $depth > 0) {
                --$depth;

                continue;
            }

            if ('[EOF]' !== $field && str_starts_with($field, '[') && str_ends_with($field, ']')) {
                if ($depth > 0 || \in_array(substr($field, 1, -1), $names, true)) {
                    ++$depth;
                }
            }

            if (0 === $depth && !\in_array($field, $names, true)) {
                $remaining[] = $field;
            }
        }

        return $remaining;
    }

    private function addFieldsToLegend(array $fields, array $parents, string $position, \Closure|array|string|null $fallback, string $fallbackPosition, bool $skipLegends): void
    {
        // If $skipLegends is true, we usually only have one legend without name, so we
        // simply append to that
        if ($skipLegends) {
            if (self::POSITION_PREPEND === $position) {
                $parents = [array_key_first($this->config)];
            } else {
                $parents = [array_key_last($this->config)];
            }
        }

        if ($this->addFieldsToParent($fields, $parents, $position)) {
            return;
        }

        $this->addFallback($fields, $parents, $position, $fallback, $fallbackPosition, $skipLegends);
    }

    private function addFieldsToParent(array $fields, array $parents, string $position): bool
    {
        foreach ($parents as $parent) {
            if (\array_key_exists($parent, $this->config)) {
                $offset = self::POSITION_PREPEND === $position ? 0 : \count($this->config[$parent]['fields']);
                array_splice($this->config[$parent]['fields'], $offset, 0, $fields);

                return true;
            }
        }

        return false;
    }

    private function findGroupForField(array $config, string $field): int|string|null
    {
        return array_find_key($config, static fn ($group) => \in_array($field, $group['fields'], true));
    }

    private function addFieldsToField(array $fields, array $parents, string $position, \Closure|array|string|null $fallback, string $fallbackPosition, bool $skipLegends): void
    {
        $offset = (int) (self::POSITION_AFTER === $position);

        foreach ($parents as $parent) {
            $key = $this->findGroupForField($this->config, $parent);

            if (null !== $key) {
                $offset += array_search($parent, array_values($this->config[$key]['fields']), true);
                array_splice($this->config[$key]['fields'], $offset, 0, $fields);

                return;
            }
        }

        $this->addFallback($fields, $parents, $position, $fallback, $fallbackPosition, $skipLegends);
    }

    private function addFallback(array $fields, array $parents, string $position, \Closure|array|string|null $fallback, string $fallbackPosition, bool $skipLegends): void
    {
        if (\is_callable($fallback)) {
            $fallback($this->config, ['fields' => $fields, 'parents' => $parents, 'position' => $position, 'fallback' => $fallback, 'fallbackPosition' => $fallbackPosition], $skipLegends);

            return;
        }

        if (null !== $fallback) {
            $fallback = (array) $fallback;

            if ($this->addFieldsToParent($fields, $fallback, $fallbackPosition)) {
                return;
            }

            // If the fallback palette was not found, create a new one
            $legend = reset($fallback);

            $this->addLegend($legend, null, self::POSITION_APPEND);
        }

        // If everything fails, add to the last legend
        $legend = array_key_last($this->config);
        $offset = self::POSITION_PREPEND === $fallbackPosition ? 0 : \count($this->config[$legend]['fields']);
        array_splice($this->config[$legend]['fields'], $offset, 0, $fields);
    }

    /**
     * @return array{key: string, class: string, fields: list<string>}
     */
    private function parseBox(array $entries): array
    {
        $key = $class = '';
        $fields = [];

        foreach ($entries as $entry) {
            if (preg_match('/^{.*}$/', $entry)) {
                [$key, $class] = explode(':', substr($entry, 1, -1), 2) + ['', ''];
            } else {
                $fields[] = $entry;
            }
        }

        return ['key' => $key, 'class' => $class, 'fields' => $fields];
    }

    private function indexGroups(array $groups): array
    {
        $lastOccurrence = array_flip(array_column($groups, 'legend'));
        $config = [];
        $duplicateKey = -1;

        foreach ($groups as $index => $group) {
            $legend = $group['legend'];

            // Fallback callbacks address the last box by name. Give earlier boxes their own
            // keys while preserving the indices of unnamed groups
            if ($lastOccurrence[$legend] !== $index) {
                while (isset($lastOccurrence[$duplicateKey])) {
                    --$duplicateKey;
                }

                $config[$duplicateKey--] = $group;
            } else {
                unset($group['legend']);

                $config[$legend] = $group;
            }
        }

        return $config;
    }

    /**
     * @throws PalettePositionException
     */
    private function validatePosition(string $position): void
    {
        static $positions = [
            self::POSITION_BEFORE,
            self::POSITION_AFTER,
            self::POSITION_PREPEND,
            self::POSITION_APPEND,
        ];

        if (!\in_array($position, $positions, true)) {
            throw new PalettePositionException('Invalid legend position');
        }
    }
}
