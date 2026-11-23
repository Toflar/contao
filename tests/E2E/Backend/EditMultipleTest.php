<?php

declare(strict_types=1);

/*
 * This file is part of Contao.
 *
 * (c) Leo Feyer
 *
 * @license LGPL-3.0-or-later
 */

namespace Contao\E2eTests\Backend;

use Contao\E2eTesting\ManagedEdition\ManagedEditionConfig;
use Contao\E2eTests\AbstractContaoMonorepoE2ETestCase;

class EditMultipleTest extends AbstractContaoMonorepoE2ETestCase
{
    use BackendTestTrait {
        createApplicationConfig as private createBackendConfig;
    }

    public function testEditMultiplePagesUsesTheSelectedPalettes(): void
    {
        $fixtures = self::managedEdition()->database()->fixtures();

        $backend = $this->login();
        $backend->visit('/contao?do=page&act=select&ptg=all&state=1');
        $backend->page()->locator($fixtures->interpolate('#ids_{page_main_website}'))->check();
        $backend->page()->locator($fixtures->interpolate('#ids_{page_main_home}'))->check();
        $backend->submitForm('Edit');

        $this->assertSelectorExists('#all_title');
        $this->assertSelectorExists('#all_pid');
        $this->assertSelectorExists('#all_alwaysForward');
        $this->assertSelectorExists('#all_requireItem');
        $this->assertSame(0, $backend->page()->locator('#all_maintenanceMode, #all_redirectBack, #all_clientCache, #all_layout, #all_adminEmail')->count());

        $backend->page()->locator('#all_alwaysForward')->check();
        $backend->page()->locator('#all_requireItem')->check();
        $backend->page()->locator('#all_includeCache')->check();
        $backend->submitForm('Continue');

        $home = $fixtures->value('page_main_home');
        $this->assertSelectorExists($fixtures->interpolate('input[type="checkbox"][name="alwaysForward_{page_main_website}"]'));
        $this->assertSelectorExists('[name="requireItem_'.$home.'"]');
        $this->assertSame(0, $backend->page()->locator('[name="alwaysForward_'.$home.'"]')->count());
        $this->assertSame(0, $backend->page()->locator($fixtures->interpolate('[name="requireItem_{page_main_website}"]'))->count());
        $this->assertSame(0, $backend->page()->locator('[name^="clientCache_"]')->count());

        $backend->checkAndWaitForAjax('includeCache_'.$home);
        $subpalette = '#sub_includeCache_'.$home;
        $this->assertSelectorExists($subpalette.' [name="clientCache_'.$home.'"]');
        $this->assertSame(0, $backend->page()->locator($subpalette.' [name="includeCache_'.$home.'"]')->count());
        $this->assertSame(1, $backend->page()->locator('[name^="clientCache_"]')->count());

        $backend->checkAndWaitForAjax('alwaysLoadFromCache_'.$home);
        $nested = $subpalette.' #sub_alwaysLoadFromCache_'.$home;
        $this->assertSelectorExists($nested.' [name="cache_'.$home.'"]');
        $this->assertSame(0, $backend->page()->locator($nested.' [name="clientCache_'.$home.'"]')->count());

        $backend->select('clientCache_'.$home, '300');
        $backend->waitForNavigation(static fn () => $backend->page()->locator('button[name="save"]:visible')->first()->click());

        $this->assertSame('300', $backend->page()->locator('[name="clientCache_'.$home.'"]')->inputValue());
        $this->assertSame(300, (int) self::managedEdition()->database()->connection()->fetchOne('SELECT clientCache FROM tl_page WHERE id = ?', [$home]));
    }

    public function testPickerRespectsFieldPermissions(): void
    {
        $fixtures = self::managedEdition()->database()->fixtures();

        $backend = $this->login('user_page_mount_editor');
        $backend->visit('/contao?do=page&act=select&ptg=all&state=1');
        $backend->page()->locator($fixtures->interpolate('#ids_{page_string_mount_home}'))->check();
        $backend->submitForm('Edit');

        $this->assertSelectorExists('#all_title');
        $this->assertSame(0, $backend->page()->locator('#all_includeCache, #all_clientCache, #all_pid, #all_sorting')->count());

        $backend->visit('/contao?do=page&act=select&ptg=all&state=1');
        $backend->page()->locator($fixtures->interpolate('#ids_{page_string_mount}'))->check();
        $backend->submitForm('Edit');

        $this->assertSelectorExists('#tl_page_all');
        $this->assertSame(0, $backend->page()->locator('input[name="all_fields[]"]')->count());
    }

    protected static function createApplicationConfig(): ManagedEditionConfig
    {
        return self::createBackendConfig()->withDcaFile(self::customDcaDirectory().'/tl_page.php');
    }
}
