<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Storage\Dbal;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\DriverManager;

/**
 * Plays a connection whose every call fails until it is opened again, by default with what PDO pgsql
 * says once the server closed it.
 */
final class DroppedConnection implements Middleware
{
    public bool $dropped = false;
    public bool $staysDropped = false;
    public string $error = 'no connection to the server';
    public int $opened = 0;

    /**
     * @param array<string, mixed> $params
     *
     * @return array{Connection, self}
     */
    public static function connect(array $params): array
    {
        $switch = new self();
        $configuration = new Configuration();
        $configuration->setMiddlewares([$switch]);

        return [DriverManager::getConnection($params, $configuration), $switch];
    }

    public function wrap(Driver $driver): Driver
    {
        return new class ($driver, $this) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly DroppedConnection $switch)
            {
                parent::__construct($driver);
            }

            public function connect(array $params): DriverConnection
            {
                $this->switch->dropped = $this->switch->staysDropped;
                ++$this->switch->opened;

                return new DroppableConnection(parent::connect($params), $this->switch);
            }
        };
    }

    public function guard(): void
    {
        if ($this->dropped) {
            throw new class ($this->error) extends AbstractException {};
        }
    }
}

final class DroppableConnection extends AbstractConnectionMiddleware
{
    public function __construct(DriverConnection $connection, private readonly DroppedConnection $switch)
    {
        parent::__construct($connection);
    }

    public function beginTransaction(): void
    {
        $this->switch->guard();
        parent::beginTransaction();
    }

    public function query(string $sql): Result
    {
        $this->switch->guard();

        return parent::query($sql);
    }

    public function prepare(string $sql): Statement
    {
        $this->switch->guard();

        return parent::prepare($sql);
    }
}
