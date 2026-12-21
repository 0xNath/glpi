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

namespace tests\units;

use DBmysql;
use Error;
use Glpi\DBAL\Parts\Select;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryParam;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Debug\Profile;
use Glpi\Exception\Database\StatementException;
use Glpi\Tests\GLPITestCase;
use mysqli_stmt;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use Stringable;

/* Test for inc/dbmysql.class.php */

class DBTest extends GLPITestCase
{
    public function testTableExist()
    {
        $instance = new \DB();
        $this->assertTrue($instance->tableExists('glpi_configs'));
        $this->assertFalse($instance->tableExists('fakeTable'));
    }

    public function testSslConnectionIsNeverPlaintext()
    {
        // SSL enabled without any key, certificate, CA, CA path nor cipher.
        $instance = new class extends \DB {
            public $dbssl = true;
            public $dbsslkey = null;
            public $dbsslcert = null;
            public $dbsslca = null;
            public $dbsslcapath = null;
            public $dbsslcacipher = null;

            public function getConnectError(): ?string
            {
                return $this->dbh->connect_error;
            }
        };

        if (!$instance->connected) {
            // SSL is not available (server without SSL support, Unix socket, ...):
            // the connection must fail rather than fall back to plaintext.
            $this->assertNotEmpty($instance->getConnectError());
            return;
        }

        $cipher = $instance->doQuery("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch_row()[1];
        $this->assertNotEmpty($cipher, 'The connection is not encrypted.');
    }

    public function testFieldExists()
    {
        $instance = new \DB();
        $this->assertTrue($instance->fieldExists('glpi_configs', 'id'));
        $this->assertFalse($instance->fieldExists('glpi_configs', 'ID'));
        $this->assertFalse($instance->fieldExists('glpi_configs', 'fakeField'));
    }

    public function testFieldExistsNoTable()
    {
        $instance = new \DB();
        $this->assertFalse($instance->fieldExists('fakeTable', 'id'));
        $this->hasPhpLogRecordThatContains(
            'Table fakeTable does not exist',
            LogLevel::WARNING
        );
    }

    public function testFieldExistsNoTableNoField()
    {
        $instance = new \DB();
        $this->assertFalse($instance->fieldExists('fakeTable', 'fakeField'));
        $this->hasPhpLogRecordThatContains(
            'Table fakeTable does not exist',
            LogLevel::WARNING
        );
    }

    public function testWarningsRaisedWhileReadingStatementResult(): void
    {
        global $DB;

        // Comparing a numeric column to an empty string produces a warning while the rows are read
        iterator_to_array($DB->request([
            'FROM'  => 'glpi_crontasks',
            'WHERE' => ['frequency' => ''],
        ]));
        $this->hasPhpLogRecordThatContains(
            'Truncated incorrect', // value type differs between MySQL and MariaDB
            LogLevel::WARNING
        );
    }

    public function testWarningsRaisedWhileReadingStatementResultInDebugProfile(): void
    {
        global $DB;

        $use_mode = $_SESSION['glpi_use_mode'];
        $_SESSION['glpi_use_mode'] = \Session::DEBUG_MODE;
        try {
            iterator_to_array($DB->request([
                'FROM'  => 'glpi_crontasks',
                'WHERE' => ['frequency' => ''],
            ]));
        } finally {
            $_SESSION['glpi_use_mode'] = $use_mode;
        }
        $this->hasPhpLogRecordThatContains('Truncated incorrect', LogLevel::WARNING);

        $queries = Profile::getCurrent()->getDebugInfo()['sql']['queries'];
        $query = end($queries);
        $this->assertStringContainsString('`glpi_crontasks`', $query['raw_query']);
        $this->assertStringContainsString('Truncated incorrect', $query['warnings']);
    }

    public static function nameProvider()
    {
        return [
            ['field', '`field`'],
            ['`field`', '`field`'],
            ['*', '*'],
            ['table.field', '`table`.`field`'],
            ['table.*', '`table`.*'],
            ['field AS f', '`field` AS `f`'],
            ['field as f', '`field` AS `f`'],
            ['table.field as f', '`table`.`field` AS `f`'],

            // various spacing around AS
            ['`table`.`field`AS`alias`', '`table`.`field` AS `alias`'],
            ['`table`.`field` AS`alias`', '`table`.`field` AS `alias`'],
            ['`table`.`field`AS `alias`', '`table`.`field` AS `alias`'],
            ['`table`.`field`  AS `alias`', '`table`.`field` AS `alias`'],

            // db.table.name cases
            ['db.table.field', '`db`.`table`.`field`'],
            ['db.table.field as f', '`db`.`table`.`field` AS `f`'],
            ['`db`.`table`.`field` AS alias', '`db`.`table`.`field` AS `alias`'],

            // names containing a backtick
            ['ta`ble', '`ta``ble`'],
            ['ta`ble.f`i`e`l`d', '`ta``ble`.`f``i``e``l``d`'],
        ];
    }

    #[DataProvider('nameProvider')]
    public function testQuoteName($raw, $quoted)
    {
        $this->assertSame($quoted, \DBmysql::quoteName($raw));
    }

    public static function dataValue()
    {
        return [
            ['foo', "'foo'"],
            ['bar', "'bar'"],
            ['42', "'42'"],
            ['+33', "'+33'"],
            [null, 'NULL'],
            ['null', 'NULL'],
            ['NULL', 'NULL'],
            [new QueryExpression('`field`'), '`field`'],
            ['`field', "'`field'"],
            [false, "'0'"],
            [true, "'1'"],
            ['Glpi\Socket', "'Glpi\\\Socket'"],
        ];
    }

    #[DataProvider('dataValue')]
    public function testQuoteValue($raw, $expected)
    {
        $this->assertSame($expected, \DBmysql::quoteValue($raw));
    }

    public static function dataInterpolateParams(): iterable
    {
        yield ['SELECT * FROM `glpi_computers`', null, 'SELECT * FROM `glpi_computers`'];
        yield ['SELECT * FROM `glpi_computers`', [], 'SELECT * FROM `glpi_computers`'];

        // nominal case, several placeholders
        yield [
            'SELECT * FROM `glpi_computers` WHERE `name` = ? AND `id` = ?',
            ['foo', 42],
            'SELECT * FROM `glpi_computers` WHERE `name` = \'foo\' AND `id` = \'42\'',
        ];

        // special values
        yield ['SELECT * FROM `t` WHERE `a` = ?', [null], 'SELECT * FROM `t` WHERE `a` = NULL'];
        yield ['SELECT * FROM `t` WHERE `a` = ?', [true], 'SELECT * FROM `t` WHERE `a` = 1'];
        yield ['SELECT * FROM `t` WHERE `a` = ?', [false], 'SELECT * FROM `t` WHERE `a` = 0'];

        // a value used to be handled as a regex replacement string: `$1` was expanded as a
        // (non existing) capturing group, and silently dropped from the displayed query
        yield [
            'SELECT * FROM `t` WHERE `a` = ?',
            ['$1 and ${2}'],
            'SELECT * FROM `t` WHERE `a` = \'$1 and ${2}\'',
        ];

        // a `?` contained in a value used to be picked as the next placeholder, shifting
        // every remaining parameter
        yield [
            'SELECT * FROM `t` WHERE `a` = ? AND `b` = ?',
            ['what?', 'z'],
            'SELECT * FROM `t` WHERE `a` = \'what?\' AND `b` = \'z\'',
        ];

        // quoting is left untouched
        yield [
            'SELECT * FROM `t` WHERE `a` = ?',
            ["O'Brien"],
            'SELECT * FROM `t` WHERE `a` = \'O\\\'Brien\'',
        ];
        yield [
            'SELECT * FROM `t` WHERE `a` = ?',
            ['back\\slash'],
            'SELECT * FROM `t` WHERE `a` = \'back\\\\slash\'',
        ];

        // keys are ignored, just like when binding
        yield [
            'SELECT * FROM `t` WHERE `a` = ? AND `b` = ?',
            ['a' => 'foo', 'b' => 'bar'],
            'SELECT * FROM `t` WHERE `a` = \'foo\' AND `b` = \'bar\'',
        ];

        // more parameters than placeholders
        yield ['SELECT * FROM `t` WHERE `a` = ?', ['foo', 'bar'], 'SELECT * FROM `t` WHERE `a` = \'foo\''];
        // more placeholders than parameters
        yield [
            'SELECT * FROM `t` WHERE `a` = ? AND `b` = ?',
            ['foo'],
            'SELECT * FROM `t` WHERE `a` = \'foo\' AND `b` = ?',
        ];
    }

    #[DataProvider('dataInterpolateParams')]
    public function testInterpolateParams(string $query, ?array $params, string $expected)
    {
        $instance = new \DB();
        $this->assertSame($expected, $instance->interpolateParams($query, $params));
    }


    public static function dataInsert()
    {
        return [
            [
                'table', [
                    'field'  => 'value',
                    'other'  => 'doe',
                ],
                'INSERT INTO `table` (`field`, `other`) VALUES (?, ?)',
                ['value', 'doe'],
            ], [
                '`table`', [
                    '`field`'  => 'value',
                    '`other`'  => 'doe',
                ],
                'INSERT INTO `table` (`field`, `other`) VALUES (?, ?)',
                ['value', 'doe'],
            ], [
                'table', [
                    'field'  => new QueryParam(),
                    'other'  => new QueryParam(),
                ],
                'INSERT INTO `table` (`field`, `other`) VALUES (?, ?)',
                [],
            ], [
                'table', new QuerySubQuery([
                    'SELECT' => ['id', 'name'],
                    'FROM' => 'other',
                    'WHERE' => ['NOT' => ['name' => null]],
                ]),
                'INSERT INTO `table` (SELECT `id`, `name` FROM `other` WHERE NOT (`name` IS NULL))',
                [],
            ],
        ];
    }

    #[DataProvider('dataInsert')]
    public function testBuildInsert(string $table, array|QuerySubQuery $values, string $expected_sql, array $expected_values)
    {
        $instance = new \DB();
        $insert = $instance->buildInsert($table, $values);
        $this->assertSame($expected_sql, $this->cleanSQL($insert->getQuery()));
        $this->assertSame($expected_values, $insert->getParams());
    }

    public static function dataUpdate()
    {
        return [
            [
                'table', [
                    'field'  => 'value',
                    'other'  => 'doe',
                ], [
                    'id'  => 1,
                ],
                [],
                'UPDATE `table` SET `field` = ?, `other` = ? WHERE `id` = ?',
                ['value', 'doe', 1],
            ], [
                'table', [
                    'field'  => 'value',
                ], [
                    'id'  => [1, 2],
                ],
                [],
                'UPDATE `table` SET `field` = ? WHERE `id` IN (?, ?)',
                ['value', 1, 2],
            ], [
                'table', [
                    'field'  => 'value',
                ], [
                    'NOT'  => ['id' => [1, 2]],
                ],
                [],
                'UPDATE `table` SET `field` = ? WHERE  NOT (`id` IN (?, ?))',
                ['value', 1, 2],
            ], [
                'table', [
                    'field'  => new QueryParam(),
                ], [
                    'NOT' => ['id' => [new QueryParam(), new QueryParam()]],
                ],
                [],
                'UPDATE `table` SET `field` = ? WHERE  NOT (`id` IN (?, ?))',
                [],
            ], [
                'table', [
                    'field'  => new QueryExpression(\DBmysql::quoteName('field') . ' + 1'),
                ], [
                    'id'  => [1, 2],
                ],
                [],
                'UPDATE `table` SET `field` = `field` + 1 WHERE `id` IN (?, ?)',
                [1, 2],
            ], [
                'table', [
                    'field'  => new QueryExpression(\DBmysql::quoteName('field') . ' + 1'),
                ], [
                    'id'  => [1, 2],
                ],
                [],
                'UPDATE `table` SET `field` = `field` + 1 WHERE `id` IN (?, ?)',
                [1, 2],
            ], [
                'table', [
                    'field'  => 'value',
                ], [
                    'id'  => [1, 2],
                ],
                [
                    'LEFT JOIN' => [
                        'another_table' => [
                            'ON' => [
                                'table'         => 'foreign_id',
                                'another_table' => 'id',
                            ],
                        ],
                        'table_3' => [
                            'ON' => [
                                'another_table' => 'some_id',
                                'table_3'       => 'id',
                            ],
                        ],
                    ],
                ],
                'UPDATE `table`'
                . ' LEFT JOIN `another_table` ON (`table`.`foreign_id` = `another_table`.`id`)'
                . ' LEFT JOIN `table_3` ON (`another_table`.`some_id` = `table_3`.`id`)'
                . ' SET `field` = ? WHERE `id` IN (?, ?)',
                ['value', 1, 2],
            ], [
                // JOIN with a placeholder in its ON clause: values must be ordered
                // as they appear in the query (JOIN, then SET, then WHERE).
                'glpi_rulecriterias', [
                    'criteria' => 'name',
                ], [
                    'criteria' => 'servicepack_name',
                ],
                [
                    'INNER JOIN' => [
                        'glpi_rules' => [
                            'FKEY' => [
                                'glpi_rulecriterias' => 'rules_id',
                                'glpi_rules'         => 'id',
                                [
                                    'AND' => ['glpi_rules.sub_type' => 'RuleDictionnaryOperatingSystemServicePack'],
                                ],
                            ],
                        ],
                    ],
                ],
                'UPDATE `glpi_rulecriterias`'
                . ' INNER JOIN `glpi_rules` ON (`glpi_rulecriterias`.`rules_id` = `glpi_rules`.`id`'
                . ' AND `glpi_rules`.`sub_type` = ?)'
                . ' SET `criteria` = ? WHERE `criteria` = ?',
                ['RuleDictionnaryOperatingSystemServicePack', 'name', 'servicepack_name'],
            ],
        ];
    }

    #[DataProvider('dataUpdate')]
    public function testBuildUpdate(string $table, array $values, array $where, array $joins, string $expected_sql, array $expected_values)
    {
        $instance = new \DB();
        $update = $instance->buildUpdate($table, $values, $where, $joins);
        $this->assertSame($expected_sql, $update->getQuery());
        $this->assertSame($expected_values, $update->getParams());
    }

    public function testBuildUpdateWException()
    {
        $instance = new \DB();
        $this->expectExceptionMessage('Cannot run an UPDATE query without WHERE clause!');
        $instance->buildUpdate('table', ['a' => 'b'], []);
    }

    public static function dataDelete()
    {
        return [
            [
                'table', [
                    'id'  => 1,
                ],
                [],
                'DELETE `table` FROM `table` WHERE `id` = ?',
                [1],
            ], [
                'table', [
                    'id'  => [1, 2],
                ],
                [],
                'DELETE `table` FROM `table` WHERE `id` IN (?, ?)',
                [1, 2],
            ], [
                'table', [
                    'NOT'  => ['id' => [1, 2]],
                ],
                [],
                'DELETE `table` FROM `table` WHERE  NOT (`id` IN (?, ?))',
                [1, 2],
            ], [
                'table', [
                    'NOT'  => ['id' => [new QueryParam(), new QueryParam()]],
                ],
                [],
                'DELETE `table` FROM `table` WHERE  NOT (`id` IN (?, ?))',
                [],
            ], [
                'table', [
                    'id'  => 1,
                ],
                [
                    'LEFT JOIN' => [
                        'another_table' => [
                            'ON' => [
                                'table'         => 'foreign_id',
                                'another_table' => 'id',
                            ],
                        ],
                        'table_3' => [
                            'ON' => [
                                'another_table' => 'some_id',
                                'table_3'       => 'id',
                            ],
                        ],
                    ],
                ],
                'DELETE `table` FROM `table`'
                . ' LEFT JOIN `another_table` ON (`table`.`foreign_id` = `another_table`.`id`)'
                . ' LEFT JOIN `table_3` ON (`another_table`.`some_id` = `table_3`.`id`)'
                . ' WHERE `id` = ?',
                [1],
            ],
        ];
    }

    #[DataProvider('dataDelete')]
    public function testBuildDelete(string $table, array $where, array $joins, string $expected_sql, array $expected_values)
    {
        $instance = new \DB();
        $delete = $instance->buildDelete($table, $where, $joins);
        $this->assertSame($expected_sql, $delete->getQuery());
        $this->assertSame($expected_values, $delete->getParams());
    }

    public function testBuildDeleteWException()
    {
        $instance = new \DB();
        $this->expectExceptionMessage('Cannot run an DELETE query without WHERE clause!');
        $instance->buildDelete('table', []);
    }

    /**
     * doQuery() must accept a BasePart instance (as returned by buildInsert(),
     * buildUpdate() and buildDelete()) and run it as a prepared statement, with
     * its parameters bound, instead of sending the raw query - which still holds
     * `?` placeholders - to the server.
     */
    public function testDoQueryWithBasePart()
    {
        $db = new \DB();
        $db->log_deprecation_warnings = false; // Prevent deprecation warning from MySQL server

        $table = sprintf('glpitests_%s', uniqid());
        $db->doQuery(
            sprintf(
                'CREATE TABLE `%s` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `name` VARCHAR(255) NULL) ENGINE=InnoDB',
                $table
            )
        );

        try {
            // INSERT - a value that requires escaping makes sure parameters are
            // actually bound and not concatenated into the query.
            $insert = $db->buildInsert($table, ['name' => "O'Brien"]);
            $this->assertTrue($db->doQuery($insert));
            $this->assertSame(1, $db->getAffectedRows());
            $id = $db->insertId();

            $rows = iterator_to_array($db->request(['FROM' => $table]));
            $this->assertCount(1, $rows);
            $this->assertSame("O'Brien", reset($rows)['name']);

            // UPDATE
            $update = $db->buildUpdate($table, ['name' => 'updated'], ['id' => $id]);
            $this->assertTrue($db->doQuery($update));
            $this->assertSame(1, $db->getAffectedRows());

            $row = $db->request(['FROM' => $table, 'WHERE' => ['id' => $id]])->current();
            $this->assertSame('updated', $row['name']);

            // DELETE
            $delete = $db->buildDelete($table, ['id' => $id]);
            $this->assertTrue($db->doQuery($delete));
            $this->assertSame(1, $db->getAffectedRows());
            $this->assertCount(0, iterator_to_array($db->request(['FROM' => $table])));
        } finally {
            $db->doQuery(sprintf('DROP TABLE `%s`', $table));
        }
    }

    /**
     * A BasePart that produces a result set (a SELECT) must make doQuery()
     * return the corresponding mysqli_result, with its parameters bound.
     */
    public function testDoQueryWithBasePartReturningResult()
    {
        $db = new \DB();

        $select = (new Select())
            ->setQuery('SELECT ? AS `value`')
            ->setParams([42]);

        $result = $db->doQuery($select);
        $this->assertInstanceOf(\mysqli_result::class, $result);
        $this->assertSame('42', $result->fetch_assoc()['value']);
    }

    public function testInternalPreparedStatementPoolReusesStatementsAndValidatesParams(): void
    {
        $db = new \DB();
        try {
            $read_prepares = static function (DBmysql $conn): int {
                $res = $conn->doQuery("SHOW SESSION STATUS LIKE 'Com_stmt_prepare'");
                $row = $res->fetch_assoc();
                return (int) ($row['Value'] ?? 0);
            };

            // Warm 1st execution, then verify 9 subsequent identical requests do 0 additional COM_STMT_PREPARE.
            $before = $read_prepares($db);
            for ($i = 0; $i < 10; $i++) {
                $row = $db->request([
                    'SELECT' => ['name', 'value'],
                    'FROM'   => 'glpi_configs',
                    'WHERE'  => ['context' => 'core', 'name' => 'version'],
                    'LIMIT'  => 1,
                ])->current();
                $this->assertIsArray($row);
                $this->assertSame('version', $row['name']);
            }
            $after = $read_prepares($db);
            $this->assertSame(1, $after - $before, 'Repeated identical DB->request() calls must reuse pooled mysqli_stmt');

            // External prepare() must remain isolated so callers closing $stmt never close a pooled statement.
            $external_stmt = $db->prepare('SELECT `name`, `value` FROM `glpi_configs` WHERE `context` = ? AND `name` = ? LIMIT 1');
            $db->executeStatement($external_stmt, ['core', 'version']);
            $ext_res = $db->getStatementResult($external_stmt);
            $this->assertSame('version', $ext_res->fetch_assoc()['name']);
            $external_stmt->close();

            // Pooled internal execution of the exact same SQL must still work after external $stmt->close().
            $row_after_close = $db->request([
                'SELECT' => ['name', 'value'],
                'FROM'   => 'glpi_configs',
                'WHERE'  => ['context' => 'core', 'name' => 'version'],
                'LIMIT'  => 1,
            ])->current();
            $this->assertSame('version', $row_after_close['name']);

            // clearSchemaCache() must flush the statement pool cleanly.
            $db->clearSchemaCache();
            $before_after_flush = $read_prepares($db);
            $db->request([
                'SELECT' => ['name', 'value'],
                'FROM'   => 'glpi_configs',
                'WHERE'  => ['context' => 'core', 'name' => 'version'],
                'LIMIT'  => 1,
            ])->current();
            $this->assertSame(1, $read_prepares($db) - $before_after_flush);

            // Exceeding the 64-entry LRU capacity must evict and close the oldest statement cleanly.
            for ($k = 0; $k < 70; $k++) {
                $res_k = $db->doQuery((new Select())->setQuery("SELECT ? AS `c_{$k}`")->setParams([$k]));
                $this->assertSame((string) $k, $res_k->fetch_assoc()["c_{$k}"]);
            }

            // Stringable and boolean parameters must bind cleanly.
            $stringable = new class implements Stringable {
                public function __toString(): string
                {
                    return 'str_obj';
                }
            };
            $bool_stmt = $db->prepare('SELECT ? AS `t`, ? AS `f`, ? AS `s`');
            $db->executeStatement($bool_stmt, [true, false, $stringable]);
            $bound_row = $db->getStatementResult($bool_stmt)->fetch_assoc();
            $this->assertSame(['t' => '1', 'f' => '0', 's' => 'str_obj'], $bound_row);
            $bool_stmt->close();

            // Non-scalar / non-Stringable values (e.g. array, stdClass) must throw StatementException instead of inserting "Array".
            $bad_stmt = $db->prepare('SELECT ? AS `bad`');
            try {
                foreach ([['unexpected_array'], new \stdClass()] as $bad_param) {
                    try {
                        $db->executeStatement($bad_stmt, [$bad_param]);
                        $this->fail('Expected StatementException for non-scalar bound parameter');
                    } catch (StatementException $e) {
                        $this->assertStringContainsString('Invalid parameter of type', $e->getMessage());
                    }
                }
            } finally {
                @$bad_stmt->close();
            }

            // Pooled statement execution failures must preserve $db->errno() and $e->getCode() even after @$stmt->close().
            $drop_tbl = 'glpi_stmt_pool_drop_' . bin2hex(random_bytes(4));
            $db2 = new \DB();
            try {
                $db2->doQuery(sprintf('CREATE TABLE `%s` (`id` INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB', $drop_tbl));
                $this->assertSame(0, $db->request(['FROM' => $drop_tbl])->count()); // pools SELECT * FROM $drop_tbl on $db
                $db2->doQuery(sprintf('DROP TABLE `%s`', $drop_tbl)); // drop on $db2 without clearing $db's pool
                try {
                    $db->request(['FROM' => $drop_tbl]);
                    $this->fail('Expected StatementException (1146) when pooled table was dropped');
                } catch (StatementException $e) {
                    $this->assertSame(1146, $e->getCode());
                    $this->assertSame(1146, $db->errno(), 'Closing failed pooled statement must not wipe $db->errno() to 0');
                }
            } finally {
                $db2->doQuery(sprintf('DROP TABLE IF EXISTS `%s`', $drop_tbl));
                $db2->close();
            }

            // Caught query error inside a transaction followed by $db->rollBack() must reset $db->errno() to 0.
            $db->beginTransaction();
            try {
                $db->request(['FROM' => 'glpi_nonexistent_rollback_errno_probe']);
                $this->fail('Expected StatementException for missing table');
            } catch (StatementException $e) {
                $this->assertSame(1146, $e->getCode());
                $this->assertSame(1146, $db->errno());
            }
            $db->rollBack();
            $this->assertSame(0, $db->errno(), 'rollBack() must clear sticky last_errno');
            $this->assertSame('', $db->error(), 'rollBack() must clear sticky last_error');

            // Nested DBmysqlIterator loops executing the exact same SQL must reuse the pooled statement
            // without corrupting the outer buffered result set.
            $nested_criteria = [
                'SELECT' => ['name'],
                'FROM'   => 'glpi_configs',
                'WHERE'  => [
                    'context' => 'core',
                    'name'    => ['version', 'dbversion'],
                ],
                'ORDER'  => 'name ASC',
            ];
            $db->request($nested_criteria)->current(); // warm pool
            $before_nested = $read_prepares($db);
            $outer_seen = [];
            $inner_seen = [];
            foreach ($db->request($nested_criteria) as $outer_row) {
                $outer_seen[] = $outer_row['name'];
                foreach ($db->request($nested_criteria) as $inner_row) {
                    $inner_seen[] = $outer_row['name'] . ':' . $inner_row['name'];
                }
            }
            $this->assertSame(0, $read_prepares($db) - $before_nested, 'Nested same-SQL iterators must reuse pooled statement');
            $this->assertSame(['dbversion', 'version'], $outer_seen);
            $this->assertSame(
                ['dbversion:dbversion', 'dbversion:version', 'version:dbversion', 'version:version'],
                $inner_seen
            );

            // clone $db + $clone->clearSchemaCache() / $clone->close() must leave original $db and its pooled statements healthy.
            $before_clone = $read_prepares($db);
            $cloned_db = clone $db;
            $cloned_db->clearSchemaCache();
            $cloned_db->close();
            $this->assertTrue($db->connected, 'Closing a clone must not close the original shared mysqli handle');
            $after_clone_rows = iterator_to_array($db->request($nested_criteria), false);
            $this->assertCount(2, $after_clone_rows);
            $this->assertSame(0, $read_prepares($db) - $before_clone, 'clone clearSchemaCache()/close() must not close original pooled statements');

            // Garbage-collected unclosed clone must not leak the underlying mysqli connection when original closes.
            $gc_db = new \DB();
            $gc_dbh = (new \ReflectionProperty(DBmysql::class, 'dbh'))->getValue($gc_db);
            (static function (DBmysql $source): void {
                $transient_clone = clone $source;
                $transient_clone->clearSchemaCache();
            })($gc_db);
            $this->assertTrue($gc_db->close());
            try {
                $gc_dbh->query('SELECT 1');
                $this->fail('Underlying mysqli handle must be closed after GC of unclosed clone');
            } catch (Error) {
                // Expected: mysqli object is already closed.
            }

            // Reused pooled statement failing with MySQL errno 1615 (ER_NEED_REPREPARE) must close and retry once with a fresh prepare().
            $reprepare_db = new class extends \DB {
                public bool $fail_next_with_1615 = false;
                public int $prepare_calls = 0;

                public function prepare($query)
                {
                    $this->prepare_calls++;
                    return parent::prepare($query);
                }

                public function executeStatement(mysqli_stmt $stmt, ?array $params = null, ?array $types = null): void
                {
                    if ($this->fail_next_with_1615) {
                        $this->fail_next_with_1615 = false;
                        throw new StatementException('Prepared statement needs to be re-prepared (1615)', 1615);
                    }
                    parent::executeStatement($stmt, $params, $types);
                }
            };
            try {
                $reprepare_criteria = [
                    'SELECT' => ['name', 'value'],
                    'FROM'   => 'glpi_configs',
                    'WHERE'  => ['context' => 'core', 'name' => 'version'],
                    'LIMIT'  => 1,
                ];
                $this->assertSame('version', $reprepare_db->request($reprepare_criteria)->current()['name']);
                $this->assertSame(1, $reprepare_db->prepare_calls);

                $reprepare_db->fail_next_with_1615 = true;
                $this->assertSame('version', $reprepare_db->request($reprepare_criteria)->current()['name']);
                $this->assertSame(2, $reprepare_db->prepare_calls, 'ER_NEED_REPREPARE (1615) on reused statement must retry once with a fresh prepare()');
                $this->assertSame(0, $reprepare_db->errno());

                // Subsequent call must reuse the freshly re-pooled statement without preparing again.
                $this->assertSame('version', $reprepare_db->request($reprepare_criteria)->current()['name']);
                $this->assertSame(2, $reprepare_db->prepare_calls);
            } finally {
                $reprepare_db->close();
            }
        } finally {
            $db->close();
        }
    }

    public function testListTables()
    {
        $instance = new \DB();
        $tables = $instance->listTables();
        $this->assertInstanceOf(\DBmysqlIterator::class, $tables);
        $this->assertGreaterThan(100, count($tables));
        $tables = $instance->listTables('glpi_configs');
        $this->assertInstanceOf(\DBmysqlIterator::class, $tables);
        $this->assertCount(1, $tables);
    }

    public function testSchemaChecksOnNonCompliantTables(): void
    {
        $db = new \DB();
        $db->log_deprecation_warnings = false; // Prevent deprecation warning from MySQL server
        // Prevent GLPI warnings about the non-compliant definitions below.
        $db->use_utf8mb4 = true;
        $db->allow_datetime = true;
        $db->allow_signed_keys = true;

        $core_table   = sprintf('glpi_testschemachecks_%s', uniqid());
        $plugin_table = sprintf('glpi_plugin_testschemachecks_%s', uniqid());
        foreach ([$core_table, $plugin_table] as $table) {
            $db->doQuery(
                sprintf(
                    'CREATE TABLE `%s` (
                        `id` int NOT NULL AUTO_INCREMENT,
                        `users_id` int NOT NULL DEFAULT 0,
                        `items_id` int unsigned NOT NULL DEFAULT 0,
                        `date` datetime NULL,
                        `name` varchar(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NULL,
                        PRIMARY KEY (`id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                    $table
                )
            );
        }

        try {
            foreach ([false, true] as $exclude_plugins) {
                $expected_tables = $exclude_plugins ? [$core_table] : [$core_table, $plugin_table];
                $found_tables = static fn(iterable $rows): array => array_values(array_intersect(
                    [$core_table, $plugin_table],
                    array_column(iterator_to_array($rows, false), 'TABLE_NAME')
                ));

                $this->assertSame($expected_tables, $found_tables($db->getTzIncompatibleTables($exclude_plugins)));
                $this->assertSame($expected_tables, $found_tables($db->getNonUtf8mb4Tables($exclude_plugins)));

                $signed_keys = [];
                foreach ($db->getSignedKeysColumns($exclude_plugins) as $row) {
                    if (in_array($row['TABLE_NAME'], [$core_table, $plugin_table], true)) {
                        $signed_keys[] = $row['TABLE_NAME'] . '.' . $row['COLUMN_NAME'];
                    }
                }
                sort($signed_keys);
                $expected_signed_keys = [];
                foreach ($expected_tables as $table) {
                    $expected_signed_keys[] = $table . '.id';
                    $expected_signed_keys[] = $table . '.users_id';
                }
                sort($expected_signed_keys);
                $this->assertSame($expected_signed_keys, $signed_keys);
            }
        } finally {
            foreach ([$core_table, $plugin_table] as $table) {
                $db->doQuery(sprintf('DROP TABLE `%s`', $table));
            }
        }
    }

    public function testTablesHasItemtype()
    {
        $dbu = new \DbUtils();
        $instance = new \DB();
        $list = $instance->listTables();
        $this->assertInstanceOf(\DBmysqlIterator::class, $list);
        $this->assertGreaterThan(200, count($list));

        // Tables that don't have an itemtype on purpose
        $excluded_tables = [
            'glpi_assets_assets', 'glpi_assets_assetmodels', 'glpi_assets_assettypes',
            'glpi_appliancerelations', 'glpi_dropdowns_dropdowns', 'glpi_oauth_access_tokens', 'glpi_oauth_auth_codes',
            'glpi_oauth_refresh_tokens', 'glpi_stencils', 'glpi_itemtranslations_itemtranslations', 'glpi_itils_validationsteps',
            'glpi_usertokens', 'glpi_users_sessions', 'glpi_users_sessionhistories',
        ];

        //check if each table has a corresponding itemtype
        foreach ($list as $line) {
            $this->assertCount(1, $line);
            $table = $line['TABLE_NAME'];
            if (in_array($table, $excluded_tables, true)) {
                //FIXME temporary hack for unit tests
                continue;
            }
            $type = $dbu->getItemTypeForTable($table);
            $this->assertNotNull($type, 'Cannot find type for table ' . $table);
            $item = $dbu->getItemForItemtype($type);
            $this->assertInstanceOf(\CommonDBTM::class, $item, get_class($item));
            $this->assertEquals($type, get_class($item));
            $this->assertEquals($table, $dbu->getTableForItemType($type));
        }
    }

    public function testEscape()
    {
        $instance = new \DB();
        $this->assertSame('nothing to do', $instance->escape('nothing to do'));
        $this->assertSame("shoul\\'be escaped", $instance->escape("shoul'be escaped"));
        $this->assertSame("First\\nSecond", $instance->escape("First\nSecond"));
        $this->assertSame("First\\rSecond", $instance->escape("First\rSecond"));
        $this->assertSame('Hi, \\"you\\"', $instance->escape('Hi, "you"'));

        $stringable_object = new class ("L'Appel de Cthulhu") {
            public function __construct(private string $val) {}

            public function __toString()
            {
                return $this->val;
            }
        };
        $this->assertSame("L\'Appel de Cthulhu", $instance->escape($stringable_object));
    }

    public static function commentsProvider()
    {
        return [
            [
                'sql' => "SQL EXPRESSION;
/* Here begins a
   multiline comment */
OTHER EXPRESSION;
",
                'expected'  => "SQL EXPRESSION;
OTHER EXPRESSION;",
            ],
        ];
    }

    #[DataProvider('commentsProvider')]
    public function testRemoveSqlComments($sql, $expected)
    {
        $instance = new \DB();
        $this->assertSame($expected, $instance->removeSqlComments($sql));
    }

    /**
     * Sql expressions provider
     */
    public static function sqlProvider()
    {
        return array_merge([
            [
                'sql'       => "SQL;\n-- comment;\n\nSQL2;",
                'expected'  => "SQL;\n\nSQL2;",
            ],
        ], self::commentsProvider());
    }

    #[DataProvider('sqlProvider')]
    public function testRemoveSqlRemarks($sql, $expected)
    {
        $instance = new \DB();
        $this->assertSame($expected, $instance->removeSqlRemarks($sql));
    }

    public static function tableOptionProvider(): iterable
    {
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    UNIQUE KEY (`nameid`)
                )
SQL,
            'db_properties' => [],
            'warning' => null,
        ];

        // Warnings related to MyISAM usage
        $myisam_declarations = [
            'engine=MyISAM', // without ending `;`
            'engine=MyISAM;', // with ending `;`
            ' Engine =  myisam ', // mixed case
            '   ENGINE  =    MYISAM  ', // uppercase with lots of spaces
            " ENGINE = 'MyISAM'", // surrounded by quotes
            "ROW_FORMAT=DYNAMIC ENGINE=MyISAM", // preceded by another option
            "ENGINE=MyISAM ROW_FORMAT=DYNAMIC", // followed by another option
        ];

        foreach ($myisam_declarations as $table_options) {
            yield [
                'sql' => <<<SQL
                    CREATE TABLE `%s` (
                        `nameid` varchar(100) NOT NULL,
                        UNIQUE KEY (`nameid`)
                    ){$table_options}
SQL,
                'db_properties' => [],
                'warning' => 'Usage of "MyISAM" engine is discouraged, please use "InnoDB" engine.',
            ];
        }

        // Warnings related to datetime fields
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    `date` datetime NOT NULL,
                    UNIQUE KEY (`nameid`)
                )
SQL,
            'db_properties' => [
                'allow_datetime' => true,
            ],
            'warning' => null,
        ];
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    `date` datetime NOT NULL,
                    UNIQUE KEY (`nameid`)
                )
SQL,
            'db_properties' => [
                'allow_datetime' => false,
            ],
            'warning' => 'Usage of "DATETIME" fields is discouraged, please use "TIMESTAMP" fields instead.',
        ];

        // Warnings related to 'utf8mb4' usage when DB not yet migrated to 'utf8mb4'
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    UNIQUE KEY (`nameid`)
                ) ENGINE = InnoDB ROW_FORMAT = DYNAMIC DEFAULT CHARSET = utf8 COLLATE = utf8_unicode_ci
SQL,
            'db_properties' => [
                'use_utf8mb4' => false,
            ],
            'warning' => null,
        ];
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    UNIQUE KEY (`nameid`)
                ) ENGINE = InnoDB ROW_FORMAT = DYNAMIC DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci
SQL,
            'db_properties' => [
                'use_utf8mb4' => false,
            ],
            'warning' => 'Usage of "utf8mb4" charset/collation detected, should be "utf8"',
        ];

        // Warnings related to 'utf8' usage when DB has been migrated to 'utf8mb4'
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    UNIQUE KEY (`nameid`)
                ) ENGINE = InnoDB ROW_FORMAT = DYNAMIC DEFAULT CHARSET = utf8 COLLATE = utf8_unicode_ci
SQL,
            'db_properties' => [
                'use_utf8mb4' => true,
            ],
            'warning' => 'Usage of "utf8" charset/collation detected, should be "utf8mb4"',
        ];
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    UNIQUE KEY (`nameid`)
                ) ENGINE = InnoDB ROW_FORMAT = DYNAMIC DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci
SQL,
            'db_properties' => [
                'use_utf8mb4' => true,
            ],
            'warning' => null,
        ];

        // Warnings related to usage of signed integers in primary/foreign key fields.
        $int_declarations = [
            '`id` int NOT NULL AUTO_INCREMENT, PRIMARY KEY (`id`),' => 'id',
            '`id` int unsigned NOT NULL AUTO_INCREMENT, PRIMARY KEY (`id`),' => null,
            '`users_id` int DEFAULT NULL,' => 'users_id',
            '`users_id` int unsigned DEFAULT NULL,' => null,
            '`users_id_tech` int NOT NULL,' => 'users_id_tech',
            '`users_id_tech` int unsigned NOT NULL,' => null,
            'id int DEFAULT NULL,' => 'id', // field name without backticks
            '`users_id`int         unsigned DEFAULT NULL,' => null, // uncommon whitespaces
            '`unconventionnalid` int DEFAULT NULL,' => null, // not matching naming conventions
            '`id_computer` int DEFAULT NULL,' => null, // not matching naming conventions
        ];
        foreach ($int_declarations as $int_declaration => $warning_field) {
            yield [
                'sql' => <<<SQL
                    CREATE TABLE `%s` (
                        `nameid` varchar(100) NOT NULL,
                        {$int_declaration}
                        UNIQUE KEY (`nameid`)
                    )
SQL,
                'db_properties' => [
                    'allow_signed_keys' => true,
                ],
                'warning' => null, // No warning as we allow signed keys
            ];
            yield [
                'sql' => <<<SQL
                    CREATE TABLE `%s` (
                        `nameid` varchar(100) NOT NULL,
                        {$int_declaration}
                        UNIQUE KEY (`nameid`)
                    )
SQL,
                'db_properties' => [
                    'allow_signed_keys' => false,
                ],
                'warning' => $warning_field !== null
                    ? sprintf('Usage of signed integers in primary or foreign keys is discouraged, please use unsigned integers instead in `{$table}`.`%s`.', $warning_field)
                    : null,
            ];
        }

        // Check table name extracted in warnings
        $table_declarations = [
            'CREATE TEMPORARY TABLE `%s`', // temporary table
            'CREATE TABLE IF NOT EXISTS `%s`', // if not exists
            'CREATE TABLE`%s`', // no space before table name
            'CREATE TABLE %s', // no quotes
            'CREATE   TEMPORARY  TABLE      IF   NOT    EXISTS`%s`', // random spacing
        ];
        foreach ($table_declarations as $table_declaration) {
            yield [
                'sql' => <<<SQL
                    {$table_declaration} (
                        `id` int NOT NULL AUTO_INCREMENT,
                        PRIMARY KEY (`id`)
                    )
SQL,
                'db_properties' => [
                    'allow_signed_keys' => false,
                ],
                'warning' => sprintf('Usage of signed integers in primary or foreign keys is discouraged, please use unsigned integers instead in `{$table}`.`id`.'),
            ];
        }
    }

    #[DataProvider('tableOptionProvider')]
    public function testAlterOrCreateTableWarnings(
        string $sql,
        array $db_properties,
        ?string $warning = null
    ) {
        $db = new \DB();

        $create_query_template = $sql;
        $drop_query_template = 'DROP TABLE `%s`';

        $db->log_deprecation_warnings = false; // Prevent deprecation warning from MySQL server
        foreach ($db_properties as $db_property => $value) {
            $db->$db_property = $value;
        }

        $asserter = $warning === null ? 'notExists' : 'exists';

        $table = sprintf('glpitests_%s', uniqid());
        $db->doQuery(sprintf($create_query_template, $table));
        $db->doQuery(sprintf($drop_query_template, $table));

        if ($warning !== null) {
            $this->hasPhpLogRecordThatContains(
                str_replace(['{$table}'], [$table], $warning),
                LogLevel::WARNING
            );
        }
    }

    public function testRollbackSavepoints()
    {
        global $DB;

        $DB->beginTransaction();

        $computer = new \Computer();
        $DB->beginTransaction();
        $computers_id_0 = $computer->add([
            'name'        => 'computer0',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_0);
        $DB->beginTransaction();
        $computers_id_1 = $computer->add([
            'name'        => 'computer1',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_1);
        $this->assertTrue($computer->getFromDB($computers_id_1));

        // Inner transaction is rollbacked, the 'computer1' created inside it is
        // deleted.
        $DB->rollBack();
        $this->assertFalse($computer->getFromDB($computers_id_1));
        $this->assertTrue($computer->getFromDB($computers_id_0));

        // Outer transaction is rollbacked, the 'computer0' created inside it is
        // deleted.
        $DB->rollBack();
        $this->assertFalse($computer->getFromDB($computers_id_1));
        $this->assertFalse($computer->getFromDB($computers_id_0));

        // Final manual rollback as this class do not extends DBTestCase
        $DB->rollBack();
    }

    public function testCommitSavepoints()
    {
        global $DB;

        $DB->beginTransaction();

        $computer = new \Computer();
        $DB->beginTransaction();
        $computers_id_0 = $computer->add([
            'name'        => 'computer0',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_0);
        $DB->beginTransaction();
        $computers_id_1 = $computer->add([
            'name'        => 'computer1',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_1);
        $this->assertTrue($computer->getFromDB($computers_id_1));

        // Inner transaction is commited, no data change from previous state.
        $DB->commit();
        $this->assertTrue($computer->getFromDB($computers_id_1));
        $this->assertTrue($computer->getFromDB($computers_id_0));

        // Outer transaction is commited, no data change from previous state.
        $DB->commit();
        $this->assertTrue($computer->getFromDB($computers_id_1));
        $this->assertTrue($computer->getFromDB($computers_id_0));

        // Final manual rollback as this class do not extends DBTestCase
        $DB->rollBack();
    }

    public function testRollbackThenCommitSavepoints()
    {
        global $DB;

        $DB->beginTransaction();

        $computer = new \Computer();
        $DB->beginTransaction();
        $computers_id_0 = $computer->add([
            'name'        => 'computer0',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_0);
        $DB->beginTransaction();
        $computers_id_1 = $computer->add([
            'name'        => 'computer1',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_1);
        $this->assertTrue($computer->getFromDB($computers_id_1));

        // Inner transaction is commited, the 'computer1' created inside it is
        // deleted.
        $DB->rollBack();
        $this->assertFalse($computer->getFromDB($computers_id_1));
        $this->assertTrue($computer->getFromDB($computers_id_0));

        // Outer transaction is commited, no data change from previous state.
        $DB->commit();
        $this->assertFalse($computer->getFromDB($computers_id_1));
        $this->assertTrue($computer->getFromDB($computers_id_0));

        // Final manual rollback as this class do not extends DBTestCase
        $DB->rollBack();
    }

    public function testCommitThenRollbackSavepoints()
    {
        global $DB;

        $DB->beginTransaction();

        $computer = new \Computer();
        $DB->beginTransaction();
        $computers_id_0 = $computer->add([
            'name'        => 'computer0',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_0);
        $DB->beginTransaction();
        $computers_id_1 = $computer->add([
            'name'        => 'computer1',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_1);
        $this->assertTrue($computer->getFromDB($computers_id_1));

        // Inner transaction is commited, both computer still exists
        $DB->commit();
        $this->assertTrue($computer->getFromDB($computers_id_1));
        $this->assertTrue($computer->getFromDB($computers_id_0));

        // Outer transaction is rollbacked, both computers are removed.
        $DB->rollBack();
        $this->assertFalse($computer->getFromDB($computers_id_1));
        $this->assertFalse($computer->getFromDB($computers_id_0));

        // Final manual rollback as this class do not extends DBTestCase
        $DB->rollBack();
    }

    public function testQueryWarningsAreLogged()
    {
        $db = new \DB();

        $db->doQuery('SELECT 1/0');
        $this->hasPhpLogRecordThatContains('1365: Division by 0', LogLevel::WARNING);

        $db->doQuery('SELECT CAST("1a" AS SIGNED), CAST("123b" AS SIGNED)');
        $this->hasPhpLogRecordThatContains(
            '1292: Truncated incorrect INTEGER value: \'1a\'' . "\n" . '1292: Truncated incorrect INTEGER value: \'123b\'',
            LogLevel::WARNING
        );
    }

    public static function fetchResultProvider(): iterable
    {
        foreach (['fetchArray', 'fetchRow', 'fetchAssoc', 'fetchObject'] as $method) {
            // No more results => null.
            yield [
                'method'   => $method,
                'row'      => null,
                'expected' => null,
            ];

            // Fetch failed => false.
            yield [
                'method'   => $method,
                'row'      => false,
                'expected' => false,
            ];

            // Data produced by GLPI <= 10.0 XSS cleaning process.
            yield [
                'method'   => $method,
                'row'      => [
                    'id'      => 10,
                    'content' => '&lt;strong&gt;string&lt;/strong&gt;',
                    'extra'   => null,
                ],
                'expected' => [
                    'id'      => 10,
                    'content' => '<strong>string</strong>',
                    'extra'   => null,
                ],
            ];

            // Data produced by GLPI 10.0 XSS cleaning process.
            yield [
                'method'   => $method,
                'row'      => [
                    'id'      => 10,
                    'content' => '&#60;p&#62;HTML containing a code snippet&#60;/p&#62;&#60;pre&#62;&#38;lt;a href=&#38;quot;/test&#38;quot;&#38;gt;link&#38;lt;/a&#38;gt;&#60;/pre&#62;',
                    'extra'   => null,
                ],
                'expected' => [
                    'id'      => 10,
                    'content' => '<p>HTML containing a code snippet</p><pre>&lt;a href=&quot;/test&quot;&gt;link&lt;/a&gt;</pre>',
                    'extra'   => null,
                ],
            ];

            // Data produced by GLPI 11.0.
            yield [
                'method'   => $method,
                'row'      => [
                    'id'      => 10,
                    'content' => '<p>HTML containing a code snippet</p><pre>&lt;a href=&quot;/test&quot;&gt;link&lt;/a&gt;</pre>',
                    'extra'   => null,
                ],
                'expected' => [
                    'id'      => 10,
                    'content' => '<p>HTML containing a code snippet</p><pre>&lt;a href=&quot;/test&quot;&gt;link&lt;/a&gt;</pre>',
                    'extra'   => null,
                ],
            ];
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('fetchResultProvider')]
    public function testDecodeFetchResult(string $method, mixed $row, mixed $expected)
    {
        if ($method === 'fetchObject') {
            $row = is_array($row) ? (object) $row : $row;
            $expected = is_array($expected) ? (object) $expected : $expected;
        }

        $mysqli_result = $this->createMock(\mysqli_result::class);
        $mysqli_method = strtolower(preg_replace('/[A-Z]/', '_$0', $method)); // e.g. fetchArray -> fetch_array
        $mysqli_result->method($mysqli_method)->willReturn($row);

        $instance = new \DB();

        $instance->setMustUnsanitizeData(true);
        $this->assertEquals($expected, $instance->{$method}($mysqli_result));

        $instance->setMustUnsanitizeData(false);
        $this->assertEquals($row, $instance->{$method}($mysqli_result));
    }

    public static function dataDrop()
    {
        return [
            [
                'tablename',
                'TABLE',
                false,
                'DROP TABLE `tablename`',
            ], [
                'viewname',
                'VIEW',
                false,
                'DROP VIEW `viewname`',
            ], [
                'tablename',
                'TABLE',
                true,
                'DROP TABLE IF EXISTS `tablename`',
            ], [
                'viewname',
                'VIEW',
                true,
                'DROP VIEW IF EXISTS `viewname`',
            ],
        ];
    }

    #[DataProvider('dataDrop')]
    public function testBuildDrop($name, $type, $exists, $expected)
    {
        $instance = new \DB();
        $this->assertSame($expected, $instance->buildDrop($name, $type, $exists));
    }

    public function testBuildDropWException()
    {
        $instance = new \DB();
        $this->expectExceptionMessage('Unknown type to drop: UNKNOWN');
        $this->assertSame('', $instance->buildDrop('aname', 'UNKNOWN'));
    }

    public function testExecuteStatementValueMismatch()
    {
        $instance = new \DB();
        $stmt = $instance->prepare("SELECT ? AS `a`, 'x?y' AS `b`");

        $this->expectException(StatementException::class);
        $this->expectExceptionMessage('Number of placeholders (1) in SQL statement does not match number of values (2).');
        $instance->executeStatement($stmt, [1, 2]);
    }

    public function testTableExistsNegativeCacheAndLikeEscaping(): void
    {
        $instance = new class extends \DB {
            public int $list_tables_calls = 0;

            public function listTables($table = 'glpi\_%', array $where = [])
            {
                $this->list_tables_calls++;
                return parent::listTables($table, $where);
            }
        };

        // First glpi_* lookup warms all glpi_% tables in 1 query.
        $this->assertTrue($instance->tableExists('glpi_configs'));
        $this->assertSame(1, $instance->list_tables_calls);

        // Missing glpi_* tables hit negative cache with 0 extra queries.
        $this->assertFalse($instance->tableExists('glpi_plugin_nonexistent_xyz'));
        $this->assertFalse($instance->tableExists('glpi_plugin_nonexistent_xyz'));
        $this->assertSame(1, $instance->list_tables_calls);

        // Non-glpi_ missing table queries once, then caches false.
        $this->assertFalse($instance->tableExists('fakeTable'));
        $this->assertSame(2, $instance->list_tables_calls);
        $this->assertFalse($instance->tableExists('fakeTable'));
        $this->assertSame(2, $instance->list_tables_calls);

        // Underscore wildcard must not match glpi_configs.
        $this->assertFalse($instance->tableExists('glpi_conf_gs', false));

        // DDL invalidates schema cache immediately.
        $tmp_table = 'glpi_test_neg_cache_' . bin2hex(random_bytes(4));
        $this->assertFalse($instance->tableExists($tmp_table));
        try {
            $instance->doQuery("CREATE TEMPORARY TABLE `{$tmp_table}` (`id` INT UNSIGNED NOT NULL)");
            // clearSchemaCache() ran on CREATE; re-checking a known table re-queries once.
            $before = $instance->list_tables_calls;
            $this->assertTrue($instance->tableExists('glpi_configs'));
            $this->assertSame($before + 1, $instance->list_tables_calls);
        } finally {
            $instance->doQuery("DROP TEMPORARY TABLE IF EXISTS `{$tmp_table}`");
        }
    }

    public function testPreparedSelectRecordsRowCountInDebugProfile(): void
    {
        global $DB;

        $use_mode = $_SESSION['glpi_use_mode'] ?? null;
        $_SESSION['glpi_use_mode'] = \Session::DEBUG_MODE;
        try {
            $rows = iterator_to_array($DB->request([
                'FROM'  => 'glpi_configs',
                'LIMIT' => 3,
            ]));
        } finally {
            if ($use_mode === null) {
                unset($_SESSION['glpi_use_mode']);
            } else {
                $_SESSION['glpi_use_mode'] = $use_mode;
            }
        }

        $queries = Profile::getCurrent()->getDebugInfo()['sql']['queries'];
        $query = end($queries);
        $this->assertSame(count($rows), $query['rows']);
        $this->assertSame(3, $query['rows']);
    }
}
