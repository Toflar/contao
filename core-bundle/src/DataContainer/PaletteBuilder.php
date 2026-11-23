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

use Contao\CoreBundle\Exception\AccessDeniedException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Util\ArrayTree;
use Contao\DataContainer;
use Contao\System;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;

/**
 * @internal
 */
class PaletteBuilder
{
    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly RequestStack $requestStack,
        private readonly Security $security,
        private readonly Connection $connection,
    ) {
    }

    /**
     * Return the name of the current palette.
     */
    public function getPalette(string $table, int $id, DataContainer $dc): string
    {
        $palette = $GLOBALS['TL_DCA'][$table]['palettes']['default'] ?? '';

        // Check whether there are selector fields
        if (!empty($GLOBALS['TL_DCA'][$table]['palettes']['__selector__'])) {
            $sValues = [];
            $subpalettes = [];

            try {
                $currentRow = $dc->getCurrentRecord($id, $table);
            } catch (AccessDeniedException) {
                $currentRow = null;
            }

            // Get selector values from DB
            if (null !== $currentRow) {
                $request = $this->requestStack->getCurrentRequest();

                foreach ($GLOBALS['TL_DCA'][$table]['palettes']['__selector__'] as $name) {
                    $trigger = $currentRow[$name] ?? null;

                    // Overwrite the trigger
                    if ($request?->request->get('FORM_SUBMIT') === $table) {
                        $key = 'editAll' === $request->query->get('act') ? $name.'_'.$id : $name;

                        if (null !== $request->request->get($key)) {
                            $trigger = $request->request->get($key);
                        }
                    }

                    if ('checkbox' === ($GLOBALS['TL_DCA'][$table]['fields'][$name]['inputType'] ?? null) && !($GLOBALS['TL_DCA'][$table]['fields'][$name]['eval']['multiple'] ?? null)) {
                        if ($trigger) {
                            $sValues[] = $name;

                            // Look for a subpalette
                            if (isset($GLOBALS['TL_DCA'][$table]['subpalettes'][$name])) {
                                $subpalettes[$name] = $GLOBALS['TL_DCA'][$table]['subpalettes'][$name];
                            }
                        }
                    } else {
                        // Use string comparison to allow "0"
                        if ('' !== (string) $trigger) {
                            $sValues[] = (string) $trigger;
                        }

                        $key = $name.'_'.$trigger;

                        // Look for a subpalette
                        if (isset($GLOBALS['TL_DCA'][$table]['subpalettes'][$key])) {
                            $subpalettes[$name] = $GLOBALS['TL_DCA'][$table]['subpalettes'][$key];
                        }
                    }
                }
            }

            // Build possible palette names from the selector values
            if ([] === $sValues) {
                $names = ['default'];
            } elseif (\count($sValues) > 1) {
                foreach ($sValues as $k => $v) {
                    // Unset selectors that just trigger sub-palettes (see #3738)
                    if (isset($GLOBALS['TL_DCA'][$table]['subpalettes'][$v])) {
                        unset($sValues[$k]);
                    }
                }

                $names = $this->combiner($sValues);
            } else {
                $names = [$sValues[0]];
            }

            // Get an existing palette
            foreach ($names as $paletteName) {
                if (isset($GLOBALS['TL_DCA'][$table]['palettes'][$paletteName])) {
                    $palette = $GLOBALS['TL_DCA'][$table]['palettes'][$paletteName];
                    break;
                }
            }

            // Include sub-palettes
            foreach ($subpalettes as $k => $v) {
                $palette = preg_replace('/\b'.preg_quote($k, '/').'\b/i', $k.',['.$k.'],'.$v.',[EOF]', $palette);
            }
        }

        // Call onpalette_callback
        if (\is_array($GLOBALS['TL_DCA'][$table]['config']['onpalette_callback'] ?? null)) {
            $systemAdapter = $this->framework->getAdapter(System::class);

            foreach ($GLOBALS['TL_DCA'][$table]['config']['onpalette_callback'] as $callback) {
                if (\is_array($callback)) {
                    $palette = $systemAdapter->importStatic($callback[0])->{$callback[1]}($palette, $dc);
                } elseif (\is_callable($callback)) {
                    $palette = $callback($palette, $dc);
                }
            }
        }

        return $palette;
    }

    /**
     * @return array<int, array{
     *     key: string,
     *     class: string,
     *     fields: array<int, string>
     * }>
     */
    public function getBoxes(string $palette, string $table, bool $addMetaFields = false): array
    {
        $boxes = new Palette($palette)->getBoxes();
        $fieldsetStates = $this->getFieldsetStates($table);

        foreach ($boxes as $index => $box) {
            // Convert the ":hide" suffix from the DCA
            if ('hide' === $box['class']) {
                $boxes[$index]['class'] = 'collapsed';
            }

            // Override the class if the session has a state
            if ('' !== $box['key'] && isset($fieldsetStates[$box['key']])) {
                $boxes[$index]['class'] = $fieldsetStates[$box['key']] ? '' : 'collapsed';
            }

            $fields = [];
            $hasFields = false;

            foreach ($box['fields'] as $field) {
                if (preg_match('/^\[.*]$/', $field)) {
                    // Do not count subpalette start/stop markers when checking if box is empty
                    $fields[] = $field;
                } elseif ($this->canAccessField($table, $field)) {
                    $fields[] = $field;
                    $hasFields = true;
                }
            }

            // Unset a box if it does not contain any fields
            if ($hasFields) {
                $boxes[$index]['fields'] = $fields;
            } else {
                unset($boxes[$index]);
            }
        }

        // Add meta fields if the current user is an administrator
        if ($addMetaFields && [] !== ($adminFields = $this->getAdminFields($table))) {
            $boxes = [-1 => ['key' => '', 'class' => '', 'fields' => $adminFields]] + $boxes;
        }

        return $boxes;
    }

    /**
     * @param iterable<string> $palettes Resolved palettes of records the user can update
     *
     * @return list<string> Editable top-level fields from any palette, including administrator metadata, in DCA order
     */
    public function getTopLevelFieldNames(iterable $palettes, string $table): array
    {
        $available = null;

        foreach ($palettes as $definition) {
            $available ??= array_fill_keys($this->getAdminFields($table), true);

            foreach (new Palette($definition)->getFieldTree() as $node) {
                if (\is_string($node)) {
                    $available[$node] = true;
                }
            }
        }

        $fields = array_keys(array_intersect_key($GLOBALS['TL_DCA'][$table]['fields'] ?? [], $available ?? []));

        return array_values(array_filter($fields, fn (string $field) => $this->isEditableField($table, $field)));
    }

    /**
     * Return matching fields and their active subpalettes.
     *
     * @param list<string> $fieldNames
     */
    public function getFieldTreeForFields(string $palette, string $table, array $fieldNames): ArrayTree
    {
        $includedFields = [];

        $tree = new Palette($palette)->getFieldTree()->filter(
            function (string $fieldName, array $selectorPath) use ($table, $fieldNames, &$includedFields): bool {
                // Include subpalette fields when their parent selector is included
                $parentIsIncluded = [] !== $selectorPath && isset($includedFields[end($selectorPath)]);
                $included = ($parentIsIncluded || \in_array($fieldName, $fieldNames, true)) && $this->isEditableField($table, $fieldName);

                if ($included) {
                    $includedFields[$fieldName] = true;
                }

                return $included;
            },
        );

        foreach (array_reverse($this->getAdminFields($table)) as $field) {
            if (\in_array($field, $fieldNames, true) && $this->isEditableField($table, $field)) {
                $tree->prependContentNode($field);
            }
        }

        return $tree;
    }

    /**
     * Generates possible palette names from an array by taking the first value and
     * either adding or not adding the following values.
     */
    public function combiner(array $names): array
    {
        $return = [''];
        $names = array_values($names);

        foreach ($names as $name) {
            $buffer = [];

            foreach ($return as $k => $v) {
                $buffer[] = 0 === $k % 2 ? $v : $v.$name;
                $buffer[] = 0 === $k % 2 ? $v.$name : $v;
            }

            $return = $buffer;
        }

        return array_filter($return);
    }

    private function canAccessField(string $table, string $field): bool
    {
        // Skip the field if it does not exist or is excluded for the current user
        return \is_array($GLOBALS['TL_DCA'][$table]['fields'][$field] ?? null)
            && (!DataContainer::isFieldExcluded($table, $field) || $this->security->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, $table.'::'.$field));
    }

    private function isEditableField(string $table, string $field): bool
    {
        $config = $GLOBALS['TL_DCA'][$table]['fields'][$field] ?? [];

        return $this->canAccessField($table, $field)
            && !($config['eval']['doNotShow'] ?? false)
            && (isset($config['inputType']) || \is_array($config['input_field_callback'] ?? null) || \is_callable($config['input_field_callback'] ?? null));
    }

    private function getFieldsetStates(string $table): array
    {
        /** @var AttributeBag $objSessionBag */
        $objSessionBag = $this->requestStack->getSession()->getBag('contao_backend');
        $fieldsetStates = $objSessionBag->get('fieldset_states');

        return $fieldsetStates[$table] ?? [];
    }

    private function getAdminFields(string $table): array
    {
        if (!$this->security->isGranted('ROLE_ADMIN')) {
            return [];
        }

        $adminFields = [];
        $table = $this->connection->createSchemaManager()->introspectTableByUnquotedName($table);

        if ($table->hasColumn('pid')) {
            $adminFields[] = 'pid';
        }

        if ($table->hasColumn('sorting')) {
            $adminFields[] = 'sorting';
        }

        return $adminFields;
    }
}
