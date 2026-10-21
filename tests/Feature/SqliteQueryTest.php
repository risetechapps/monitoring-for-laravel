<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use RiseTechApps\Monitoring\Tests\Concerns\QueryDialectTests;
use RiseTechApps\Monitoring\Tests\TestCase;

/** As consultas de QueryDialectTests no SQLite em memória da TestCase. */
class SqliteQueryTest extends TestCase
{
    use QueryDialectTests;
}
