<?php

declare(strict_types=1);

/*
 * This file is part of Contao.
 *
 * (c) Leo Feyer
 *
 * @license LGPL-3.0-or-later
 */

use Contao\DataContainer;

$GLOBALS['TL_DCA']['tl_page']['fields']['adminEmail']['eval']['doNotShow'] = true;

// The bulk picker must reflect both fields added and fields removed by a
// callback, even when only the root page in a mixed selection is affected
$GLOBALS['TL_DCA']['tl_page']['config']['onpalette_callback'][] = static fn (string $palette, DataContainer $dc): string => 'root' === $dc->getCurrentRecord()['type'] ? str_replace('maintenanceMode', 'alwaysForward', $palette) : $palette;
$GLOBALS['TL_DCA']['tl_page']['palettes']['__selector__'][] = 'alwaysLoadFromCache';
$GLOBALS['TL_DCA']['tl_page']['fields']['alwaysLoadFromCache']['eval']['submitOnChange'] = true;
$GLOBALS['TL_DCA']['tl_page']['subpalettes']['includeCache'] = 'alwaysLoadFromCache,clientCache';
$GLOBALS['TL_DCA']['tl_page']['subpalettes']['alwaysLoadFromCache'] = 'cache';
