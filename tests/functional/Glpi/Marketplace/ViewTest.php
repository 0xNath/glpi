<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */

namespace tests\units\Glpi\Marketplace;

use Glpi\Marketplace\View;
use Glpi\Tests\DbTestCase;
use Plugin;

class ViewTest extends DbTestCase
{
    public function testGetButtonsMatchesPreHydratedPluginWithoutExtraQueries(): void
    {
        $this->login();
        $offline_prop = new \ReflectionProperty(View::class, 'offline_mode');
        $prev_offline = $offline_prop->getValue();
        $offline_prop->setValue(null, true);

        $prev_mode = $_SESSION['glpi_use_mode'] ?? null;
        $_SESSION['glpi_use_mode'] = \Session::DEBUG_MODE;
        $count_plugin_queries = static function (int $offset): int {
            $queries = array_slice(
                \Glpi\Debug\Profile::getCurrent()->getDebugInfo()['sql']['queries'] ?? [],
                $offset
            );
            $matched = array_filter(
                $queries,
                static fn(array $q): bool => str_contains($q['raw_query'] ?? $q['query'] ?? '', 'glpi_plugins')
            );
            return count($matched);
        };

        try {
            $plugin = new Plugin();
            $this->assertTrue($plugin->getFromDBbyDir('tester'));

            $normalize = static fn(string $html): string => preg_replace('/plugin-tooltip-\d+/', 'plugin-tooltip-ID', $html);

            ob_start();
            $expected = View::getButtons('tester');
            ob_end_clean();

            $before = count(\Glpi\Debug\Profile::getCurrent()->getDebugInfo()['sql']['queries'] ?? []);
            ob_start();
            $actual = View::getButtons('tester', $plugin);
            ob_end_clean();
            $this->assertSame($normalize($expected), $normalize($actual));
            $this->assertSame(0, $count_plugin_queries($before));

            // Non-existent plugin pre-hydrated as empty Plugin instance.
            $empty = new Plugin();
            ob_start();
            $expected_missing = View::getButtons('nonexistent_mp_plugin');
            ob_end_clean();

            $before = count(\Glpi\Debug\Profile::getCurrent()->getDebugInfo()['sql']['queries'] ?? []);
            ob_start();
            $actual_missing = View::getButtons('nonexistent_mp_plugin', $empty);
            ob_end_clean();
            $this->assertSame($normalize($expected_missing), $normalize($actual_missing));
            $this->assertSame(0, $count_plugin_queries($before));
        } finally {
            if ($prev_mode === null) {
                unset($_SESSION['glpi_use_mode']);
            } else {
                $_SESSION['glpi_use_mode'] = $prev_mode;
            }
            $offline_prop->setValue(null, $prev_offline);
        }
    }
}
