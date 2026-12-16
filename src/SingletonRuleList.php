<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @copyright 2003-2014 by the INDEPNET Development Team.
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

class SingletonRuleList
{
    /** @var Rule[] */
    public array $list = [];
    /**
     * Items loaded?
     */
    public int $load = 0;

    /**
     * @var array<string, array<int, array<int, self>>>
     */
    private static array $instances = [];

    /**
     * Get a unique instance of a SingletonRuleList for a type of RuleCollection, entity and condition bitmask.
     *
     * @param string $type      Type of the Rule listed
     * @param int    $entity    Entity ID where the Rule is processed
     * @param int    $condition Rule condition bitmask
     *
     * @return SingletonRuleList
     **/
    public static function &getInstance($type, $entity, int $condition = 0)
    {
        $entity_key = (int) $entity;
        if (!isset(self::$instances[$type][$entity_key][$condition])) {
            self::$instances[$type][$entity_key][$condition] = new self();
        }
        return self::$instances[$type][$entity_key][$condition];
    }

    /**
     * Invalidate cached rule lists (all rule types when `$type === null`).
     */
    public static function reset(?string $type = null): void
    {
        if ($type === null) {
            self::$instances = [];
            return;
        }
        unset(self::$instances[$type]);
    }
}
