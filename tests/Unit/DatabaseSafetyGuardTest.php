<?php

namespace Tests\Unit;

use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class DatabaseSafetyGuardTest extends TestCase
{
    public function test_guard_refuses_mysql_production_database(): void
    {
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => 'pdf_utility_platform',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("refusing to run tests on mysql database 'pdf_utility_platform'");

        TestCase::assertDatabaseIsSafe();
    }

    public function test_guard_refuses_mariadb_production_database(): void
    {
        config([
            'database.default' => 'mariadb',
            'database.connections.mariadb.driver' => 'mariadb',
            'database.connections.mariadb.database' => 'pdf_utility_platform',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("refusing to run tests on mariadb database 'pdf_utility_platform'");

        TestCase::assertDatabaseIsSafe();
    }

    public function test_guard_allows_mysql_scratch_database(): void
    {
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => 'pdf_upload_scratch',
        ]);

        TestCase::assertDatabaseIsSafe();
        $this->assertTrue(true);
    }

    public function test_guard_allows_sqlite_memory_database(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        TestCase::assertDatabaseIsSafe();
        $this->assertTrue(true);
    }

    public function test_guard_refuses_sqlite_file_database(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => 'pdf_upload_scratch',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("refusing to run tests on SQLite database 'pdf_upload_scratch'");

        TestCase::assertDatabaseIsSafe();
    }

    public function test_guard_executes_before_trait_setup_and_migrations(): void
    {
        $reflector = new ReflectionMethod(TestCase::class, 'setUpTheTestEnvironment');
        $file = file($reflector->getFileName());
        $lines = array_slice($file, $reflector->getStartLine() - 1, $reflector->getEndLine() - $reflector->getStartLine() + 1);
        $code = implode('', $lines);

        $guardPos = strpos($code, 'assertDatabaseIsSafe');
        $traitsPos = strpos($code, 'setUpTraits');

        $this->assertNotFalse($guardPos, 'setUpTheTestEnvironment must call assertDatabaseIsSafe');
        $this->assertNotFalse($traitsPos, 'setUpTheTestEnvironment must call setUpTraits');
        $this->assertLessThan($traitsPos, $guardPos, 'assertDatabaseIsSafe must execute before setUpTraits to prevent migrations from running on unauthorized databases');
    }
}
