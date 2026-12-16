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
     * @var array<string, array<int, array<string, self>>>
     */
    private static array $instances = [];

    /**
     * Get a unique instance of a SingletonRuleList for a type of RuleCollection, entity, condition bitmask,
     * and optional collection filter context.
     *
     * @param string $type           Type of the Rule listed
     * @param int    $entity         Entity ID where the Rule is processed
     * @param int    $condition      Rule condition bitmask
     * @param string $filter_context Optional collectionFilter context (e.g. active session tab)
     *
     * @return SingletonRuleList
     **/
    public static function &getInstance($type, $entity, int $condition = 0, string $filter_context = '')
    {
        $entity_key = (int) $entity;

        // Legacy callers reset a type/entity cache via 2-arg `getInstance($type, $entity)->load = 0`.
        // Clear any non-default condition/filter buckets so they never remain stale after a legacy reset.
        if (func_num_args() < 3 && isset(self::$instances[$type][$entity_key])) {
            foreach (array_keys(self::$instances[$type][$entity_key]) as $existing_key) {
                if ($existing_key !== '0') {
                    unset(self::$instances[$type][$entity_key][$existing_key]);
                }
            }
        }

        $bucket_key = $filter_context === '' ? (string) $condition : ($condition . ':' . $filter_context);
        if (!isset(self::$instances[$type][$entity_key][$bucket_key])) {
            self::$instances[$type][$entity_key][$bucket_key] = new self();
        }
        return self::$instances[$type][$entity_key][$bucket_key];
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
