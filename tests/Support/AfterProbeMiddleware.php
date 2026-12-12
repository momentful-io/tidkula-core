<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Support;

use Closure;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/** A deterministic writer rendezvous immediately after the bounded SELECT count executes. */
final class AfterProbeMiddleware implements Middleware
{
    public function __construct(private readonly Closure $afterProbe) {}

    public function wrap(Driver $driver): Driver
    {
        return new class ($driver, $this->afterProbe) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly Closure $afterProbe)
            {
                parent::__construct($driver);
            }

            public function connect(array $params): Connection
            {
                return new class (parent::connect($params), $this->afterProbe) extends AbstractConnectionMiddleware {
                    public function __construct(Connection $connection, private readonly Closure $afterProbe)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        $statement = parent::prepare($sql);
                        if (!str_starts_with($sql, 'SELECT count(*) FROM (')) {
                            return $statement;
                        }
                        return new class ($statement, $this->afterProbe) extends AbstractStatementMiddleware {
                            public function __construct(Statement $statement, private readonly Closure $afterProbe)
                            {
                                parent::__construct($statement);
                            }

                            public function execute(): Result
                            {
                                $result = parent::execute();
                                ($this->afterProbe)();
                                return $result;
                            }
                        };
                    }
                };
            }
        };
    }
}
