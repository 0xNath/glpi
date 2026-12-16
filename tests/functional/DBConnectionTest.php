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

use Glpi\Tests\GLPITestCase;
use org\bovigo\vfs\vfsStream;
use PHPUnit\Framework\Attributes\DataProvider;

class DBConnectionTest extends GLPITestCase
{
    public static function setConnectionCharsetProvider()
    {
        return [
            [
                'utf8mb4'          => true,
                'expected_charset' => 'utf8mb4',
                'expected_query'   => "SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci';",
            ],
            [
                'utf8mb4'          => false,
                'expected_charset' => 'utf8',
                'expected_query'   => "SET NAMES 'utf8' COLLATE 'utf8_unicode_ci';",
            ],
        ];
    }

    #[DataProvider('setConnectionCharsetProvider')]
    public function testSetConnectionCharset(bool $utf8mb4, string $expected_charset, string $expected_query)
    {
        $dbh = $this->createMock(\mysqli::class);
        $dbh->method('set_charset')->willReturn(true);
        $queries = [];
        $dbh->expects($this->once())
            ->method('query')
            ->willReturnCallback(
                function ($query) use (&$queries) {
                    $queries[] = $query;
                    return true;
                }
            );

        \DBConnection::setConnectionCharset($dbh, $utf8mb4);

        $this->assertSame([$expected_query], $queries);
    }

    public static function mainConfigPropertiesProvider()
    {
        return [
            [
                'host'                     => 'localhost',
                'user'                     => 'glpi',
                'password'                 => 'secret',
                'name'                     => 'glpi_db',
                'use_timezones'            => false,
                'log_deprecation_warnings' => false,
                'use_utf8mb4'              => false,
                'allow_datetime'           => true,
                'allow_signed_keys'        => true,
                'expected'                 => <<<'PHP'
<?php
class DB extends DBmysql {
   public $dbhost = 'localhost';
   public $dbuser = 'glpi';
   public $dbpassword = 'secret';
   public $dbdefault = 'glpi_db';
}

PHP,
            ],
            [
                'host'                     => '127.0.0.1',
                'user'                     => 'root',
                'password'                 => '',
                'name'                     => 'db',
                'use_timezones'            => true,
                'log_deprecation_warnings' => false,
                'use_utf8mb4'              => true,
                'allow_datetime'           => false,
                'allow_signed_keys'        => false,
                'expected'                 => <<<'PHP'
<?php
class DB extends DBmysql {
   public $dbhost = '127.0.0.1';
   public $dbuser = 'root';
   public $dbpassword = '';
   public $dbdefault = 'db';
   public $use_timezones = true;
   public $use_utf8mb4 = true;
   public $allow_datetime = false;
   public $allow_signed_keys = false;
}

PHP,
            ],
            [
                'host'                     => '127.0.0.1',
                'user'                     => 'root',
                'password'                 => 'iT4%dU9*rI9#jT8>',
                'name'                     => 'db',
                'use_timezones'            => false,
                'log_deprecation_warnings' => true,
                'use_utf8mb4'              => false,
                'allow_datetime'           => true,
                'allow_signed_keys'        => true,
                'expected'                 => <<<'PHP'
<?php
class DB extends DBmysql {
   public $dbhost = '127.0.0.1';
   public $dbuser = 'root';
   public $dbpassword = 'iT4%25dU9%2ArI9%23jT8%3E';
   public $dbdefault = 'db';
   public $log_deprecation_warnings = true;
}

PHP,
            ],
        ];
    }

    #[DataProvider('mainConfigPropertiesProvider')]
    public function testCreateMainConfig(
        string $host,
        string $user,
        string $password,
        string $name,
        bool $use_timezones,
        bool $log_deprecation_warnings,
        bool $use_utf8mb4,
        bool $allow_datetime,
        bool $allow_signed_keys,
        string $expected
    ): void {
        vfsStream::setup('config-dir', null, []);

        $result = \DBConnection::createMainConfig(
            $host,
            $user,
            $password,
            $name,
            $use_timezones,
            $log_deprecation_warnings,
            $use_utf8mb4,
            $allow_datetime,
            $allow_signed_keys,
            vfsStream::url('config-dir')
        );
        $this->assertTrue($result);

        $path = vfsStream::url('config-dir/config_db.php');
        $this->assertFileExists($path);
        $this->assertEquals($expected, file_get_contents($path));
    }

    public static function replicaConfigPropertiesProvider()
    {
        return [
            [
                'host'                     => 'replica.db.domain.org',
                'user'                     => 'glpi',
                'password'                 => 'secret',
                'name'                     => 'glpi_db',
                'use_timezones'            => false,
                'log_deprecation_warnings' => false,
                'use_utf8mb4'              => false,
                'allow_datetime'           => true,
                'allow_signed_keys'        => true,
                'expected'                 => <<<'PHP'
<?php
class DBReplica extends DBmysql {
   public $dbhost = 'replica.db.domain.org';
   public $dbuser = 'glpi';
   public $dbpassword = 'secret';
   public $dbdefault = 'glpi_db';
   public $replica = true;
}

PHP,
            ],
            [
                'host'                     => 'replica1.db.domain.org replica2.db.domain.org replica3.db.domain.org ',
                'user'                     => 'root',
                'password'                 => '',
                'name'                     => 'db',
                'use_timezones'            => true,
                'log_deprecation_warnings' => false,
                'use_utf8mb4'              => true,
                'allow_datetime'           => false,
                'allow_signed_keys'        => false,
                'expected'                 => <<<'PHP'
<?php
class DBReplica extends DBmysql {
   public $dbhost = array (
  0 => 'replica1.db.domain.org',
  1 => 'replica2.db.domain.org',
  2 => 'replica3.db.domain.org',
);
   public $dbuser = 'root';
   public $dbpassword = '';
   public $dbdefault = 'db';
   public $replica = true;
   public $use_timezones = true;
   public $use_utf8mb4 = true;
   public $allow_datetime = false;
   public $allow_signed_keys = false;
}

PHP,
            ],
            [
                'host'                     => '127.0.0.1',
                'user'                     => 'root',
                'password'                 => 'iT4%dU9*rI9#jT8>',
                'name'                     => 'db',
                'use_timezones'            => false,
                'log_deprecation_warnings' => true,
                'use_utf8mb4'              => false,
                'allow_datetime'           => true,
                'allow_signed_keys'        => true,
                'expected'                 => <<<'PHP'
<?php
class DBReplica extends DBmysql {
   public $dbhost = '127.0.0.1';
   public $dbuser = 'root';
   public $dbpassword = 'iT4%25dU9%2ArI9%23jT8%3E';
   public $dbdefault = 'db';
   public $replica = true;
   public $log_deprecation_warnings = true;
}

PHP,
            ],
        ];
    }

    #[DataProvider('replicaConfigPropertiesProvider')]
    public function testCreateReplicaConnectionFile(
        string $host,
        string $user,
        string $password,
        string $name,
        bool $use_timezones,
        bool $log_deprecation_warnings,
        bool $use_utf8mb4,
        bool $allow_datetime,
        bool $allow_signed_keys,
        string $expected
    ): void {
        vfsStream::setup('config-dir', null, []);

        $result = \DBConnection::createReplicaConnectionFile(
            $host,
            $user,
            $password,
            $name,
            $use_timezones,
            $log_deprecation_warnings,
            $use_utf8mb4,
            $allow_datetime,
            $allow_signed_keys,
            vfsStream::url('config-dir')
        );
        $this->assertTrue($result);

        $path = vfsStream::url('config-dir/config_db_replica.php');
        $this->assertFileExists($path);
        $this->assertEquals($expected, file_get_contents($path), file_get_contents($path));
    }

    public static function updatePropertiesProvider()
    {
        return [
            [
                // Add new boolean + string variables, update float + array variables without replica
                'init_config_files'     => [
                    'config_db.php' => <<<PHP
<?php
class DB extends DBmysql {
   public \$dbuser      = 'glpi';
   public \$dbdefault   = 'glpi';
   public \$prop        = ['e'];
   public \$version     = 9.4;
}
PHP,
                ],
                'properties'            => [
                    'use_utf8mb4' => false,
                    'test'        => 'foobar',
                    'version'     => 10.2,
                    'prop'        => ['a', 'b'],
                ],
                'update_replica'          => true, // Will have no effect as replica not exists
                'expected_config_files' => [
                    'config_db.php' => <<<PHP
<?php
class DB extends DBmysql {
   public \$dbuser      = 'glpi';
   public \$dbdefault   = 'glpi';
   public \$prop        = array (
  0 => 'a',
  1 => 'b',
);
   public \$version     = 10.2;
   public \$use_utf8mb4 = false;
   public \$test = 'foobar';
}
PHP,
                ],
            ],
            [
                // Add new boolean + float + array variables, update string variables with replica
                'init_config_files'     => [
                    'config_db.php' => <<<PHP
<?php
class DB extends DBmysql {
   public \$dbuser      = 'glpi';
   public \$dbdefault   = 'glpi';
   public \$test        = 'foobar';
}
PHP,
                    'config_db_replica.php' => <<<PHP
<?php
class DB extends DBmysql {
   public \$dbhost      = 'replica.domain.org';
   public \$dbuser      = 'glpi';
   public \$dbdefault   = 'glpi';
   public \$test        = 'foobar';
}
PHP,
                ],
                'properties'            => [
                    'use_utf8mb4' => false,
                    'test'        => 'barfoo',
                    'version'     => 10.2,
                    'prop'        => ['a', 'b'],
                ],
                'update_replica'          => true,
                'expected_config_files' => [
                    'config_db.php' => <<<PHP
<?php
class DB extends DBmysql {
   public \$dbuser      = 'glpi';
   public \$dbdefault   = 'glpi';
   public \$test        = 'barfoo';
   public \$use_utf8mb4 = false;
   public \$version = 10.2;
   public \$prop = array (
  0 => 'a',
  1 => 'b',
);
}
PHP,
                    'config_db_replica.php' => <<<PHP
<?php
class DB extends DBmysql {
   public \$dbhost      = 'replica.domain.org';
   public \$dbuser      = 'glpi';
   public \$dbdefault   = 'glpi';
   public \$test        = 'barfoo';
   public \$use_utf8mb4 = false;
   public \$version = 10.2;
   public \$prop = array (
  0 => 'a',
  1 => 'b',
);
}
PHP,
                ],
            ],
            [
                // Add new float variable, update string variable without updating replica
                'init_config_files'     => [
                    'config_db.php' => <<<PHP
<?php
class DB extends DBmysql {
   public \$dbuser      = 'glpi';
   public \$dbdefault   = 'glpi';
   public \$test        = 'foobar';
}
PHP,
                    'config_db_replica.php' => <<<PHP
<?php
class DBReplica extends DBmysql {
   public \$dbhost      = 'replica.domain.org';
   public \$dbuser      = 'glpi';
   public \$dbdefault   = 'glpi';
   public \$test        = 'foobar';
}
PHP,
                ],
                'properties'            => [
                    'test'    => 'barfoo',
                    'version' => 10.2,
                ],
                'update_replica'          => false,
                'expected_config_files' => [
                    'config_db.php' => <<<PHP
<?php
class DB extends DBmysql {
   public \$dbuser      = 'glpi';
   public \$dbdefault   = 'glpi';
   public \$test        = 'barfoo';
   public \$version = 10.2;
}
PHP,
                    'config_db_replica.php' => <<<PHP
<?php
class DBReplica extends DBmysql {
   public \$dbhost      = 'replica.domain.org';
   public \$dbuser      = 'glpi';
   public \$dbdefault   = 'glpi';
   public \$test        = 'foobar';
}
PHP,
                ],
            ],
            [
                // Cannot update a config that not exists
                'init_config_files'     => [],
                'properties'            => [
                    'test'    => 'foobar',
                    'version' => 10.2,
                ],
                'update_replica'          => false,
                'expected_config_files' => [],
                'expected_result'       => false,
            ],
        ];
    }

    #[DataProvider('updatePropertiesProvider')]
    public function testUpdateConfigProperty(
        array $init_config_files,
        array $properties,
        bool  $update_replica,
        array $expected_config_files,
        bool  $expected_result = true
    ) {
        vfsStream::setup('config-dir', null, $init_config_files);

        foreach ($properties as $name => $new_value) {
            $result = \DBConnection::updateConfigProperty($name, $new_value, $update_replica, vfsStream::url('config-dir'));
            $this->assertEquals($expected_result, $result);
        }

        foreach ($expected_config_files as $filename => $contents) {
            $path = vfsStream::url('config-dir/' . $filename);
            $this->assertFileExists($path);
            $this->assertEquals($contents, file_get_contents($path));
        }
    }

    #[DataProvider('updatePropertiesProvider')]
    public function testUpdateConfigProperties(
        array $init_config_files,
        array $properties,
        bool $update_replica,
        array $expected_config_files,
        bool $expected_result = true
    ) {
        vfsStream::setup('config-dir', null, $init_config_files);

        $result = \DBConnection::updateConfigProperties($properties, $update_replica, vfsStream::url('config-dir'));
        $this->assertEquals($expected_result, $result);

        foreach ($expected_config_files as $filename => $contents) {
            $path = vfsStream::url('config-dir/' . $filename);
            $this->assertFileExists($path);
            $this->assertEquals($contents, file_get_contents($path));
        }
    }

    public function testIpv6HostParsingPasswordEncodingReplicaSslAndUnreachableDelay(): void
    {
        global $DB;

        // 1. updateConfigProperties() must rawurlencode 'dbpassword' (including '%' and ';') so subsequent updates and rawurldecode() stay intact.
        vfsStream::setup('config-dir', null, [
            'config_db.php' => <<<'PHP'
<?php
class DB extends DBmysql {
   public $dbuser = 'glpi';
   public $dbpassword = 'old';
   public $dbdefault = 'glpi';
}
PHP,
        ]);
        $this->assertTrue(\DBConnection::updateConfigProperties(
            ['dbpassword' => 'p%41ss;word'],
            false,
            vfsStream::url('config-dir')
        ));
        $updated_cfg = file_get_contents(vfsStream::url('config-dir/config_db.php'));
        $this->assertStringContainsString("public \$dbpassword = 'p%2541ss%3Bword';", $updated_cfg);

        // Subsequent update on the same file must not be corrupted by ';' inside the password.
        $this->assertTrue(\DBConnection::updateConfigProperties(
            ['dbpassword' => 'next%20pass'],
            false,
            vfsStream::url('config-dir')
        ));
        $updated_cfg_2 = file_get_contents(vfsStream::url('config-dir/config_db.php'));
        $this->assertStringContainsString("public \$dbpassword = 'next%2520pass';", $updated_cfg_2);

        // 2. createReplicaConnectionFile() must propagate SSL parameters when enabled.
        $this->assertTrue(\DBConnection::createReplicaConnectionFile(
            'replica.example.org',
            'glpi',
            'secret',
            'glpi_db',
            false,
            false,
            true,
            false,
            false,
            vfsStream::url('config-dir'),
            true,
            '/etc/ssl/client-key.pem',
            '/etc/ssl/client-cert.pem',
            '/etc/ssl/ca.pem',
            '/etc/ssl/certs',
            'ECDHE-RSA-AES256-GCM-SHA384'
        ));
        $replica_cfg = file_get_contents(vfsStream::url('config-dir/config_db_replica.php'));
        $this->assertStringContainsString('public $dbssl = true;', $replica_cfg);
        $this->assertStringContainsString("public \$dbsslca = '/etc/ssl/ca.pem';", $replica_cfg);

        // 3. getDbInstanceUsingParameters() must rawurlencode password so '%41' is not decoded into 'A' by DBmysql::connect().
        $temp_user = 'glpi_pct_' . bin2hex(random_bytes(3));
        $pct_pass  = 'S3cr%41t;Pass!';
        $DB->doQuery(sprintf("CREATE USER '%s'@'127.0.0.1' IDENTIFIED BY %s", $temp_user, $DB->quote($pct_pass)));
        $DB->doQuery(sprintf("GRANT SELECT ON `%s`.* TO '%s'@'127.0.0.1'", $DB->dbdefault, $temp_user));
        try {
            $pct_db = \DBConnection::getDbInstanceUsingParameters('127.0.0.1', $temp_user, $pct_pass, $DB->dbdefault);
            try {
                $this->assertTrue($pct_db->connected, 'Password containing %XX hex sequence must connect via getDbInstanceUsingParameters()');
            } finally {
                $pct_db->close();
            }

            // 4. Persistent prefix `p:127.0.0.1:3306` and IPv6 `[::1]:3306` / `p:[::1]:3306` parsing in DBmysql.
            $persistent_db = \DBConnection::getDbInstanceUsingParameters('p:127.0.0.1:3306', $temp_user, $pct_pass, $DB->dbdefault);
            try {
                $this->assertTrue($persistent_db->connected, 'Persistent host:port p:127.0.0.1:3306 must parse cleanly');
            } finally {
                $persistent_db->close();
            }

            $parsed_ipv6 = $this->callPrivateMethod($DB, 'parseHostPortSocket', 'p:[::1]:3307');
            $this->assertSame(['host' => 'p:::1', 'port' => 3307, 'socket' => null], $parsed_ipv6);
            $parsed_bare_ipv6 = $this->callPrivateMethod($DB, 'parseHostPortSocket', '::1');
            $this->assertSame(['host' => '::1', 'port' => null, 'socket' => null], $parsed_bare_ipv6);
            $parsed_persistent_sock = $this->callPrivateMethod($DB, 'parseHostPortSocket', 'p::/var/run/mysqld/mysqld.sock');
            $this->assertSame('p:localhost', $parsed_persistent_sock['host']);
            $this->assertSame('/var/run/mysqld/mysqld.sock', $parsed_persistent_sock['socket']);

            // 5. Unreachable DBReplica must report disconnected sentinel (> 1000000000) even when glpi_logs is empty,
            //    and repeated getReadConnection() calls must memoize the failure without re-connecting on every call.
            if (!class_exists('DBReplica', false)) {
                eval('class DBReplica extends DBmysql { public static int $connect_attempts = 0; public $dbhost = "127.0.0.1:1"; public $dbuser = "nobody"; public $dbpassword = ""; public $dbdefault = "none"; public $replica = true; public function connect($choice = null) { self::$connect_attempts++; parent::connect($choice); } }');
            }
            $replica_file = GLPI_CONFIG_DIR . '/' . \DBConnection::DBREPLICA_FILE;
            $had_replica_file = file_exists($replica_file);
            if (!$had_replica_file) {
                file_put_contents($replica_file, "<?php\n");
            }
            $prev_use_replica = $GLOBALS['CFG_GLPI']['use_replica_for_search'] ?? 0;
            $GLOBALS['CFG_GLPI']['use_replica_for_search'] = 4;
            \DBConnection::resetReadConnectionCache();
            $DB->beginTransaction();
            try {
                if (property_exists('DBReplica', 'connect_attempts')) {
                    \DBReplica::$connect_attempts = 0;
                }
                $this->assertSame($DB, \DBConnection::getReadConnection());
                $this->assertSame($DB, \DBConnection::getReadConnection());
                $this->assertSame($DB, \DBConnection::getReadConnection());
                if (property_exists('DBReplica', 'connect_attempts')) {
                    $this->assertSame(1, \DBReplica::$connect_attempts, 'Unreachable replica failure must be memoized across getReadConnection() calls');
                }

                $DB->doQuery('DELETE FROM `glpi_logs`');
                $this->assertGreaterThan(1000000000, \DBConnection::getReplicateDelay());
            } finally {
                $DB->rollBack();
                $GLOBALS['CFG_GLPI']['use_replica_for_search'] = $prev_use_replica;
                \DBConnection::resetReadConnectionCache();
                if (!$had_replica_file && file_exists($replica_file)) {
                    unlink($replica_file);
                }
            }
        } finally {
            $DB->doQuery(sprintf("DROP USER IF EXISTS '%s'@'127.0.0.1'", $temp_user));
        }
    }
}
