<?php

namespace App\Database;

use Exception;
use Illuminate\Database\Connection;
use PDO;
use PDOException;
use RuntimeException;

final class Db2Connection extends Connection
{
    public static function fromConfig(array $config): self
    {
        return new self(static function () use ($config): PDO {
            $schema = strtoupper(trim($config['schema']));
            if (! preg_match('/\A[A-Z][A-Z0-9_]{0,127}\z/', $schema)) {
                throw new RuntimeException('Configure a valid DB_SCHEMA for Db2.');
            }

            [$driver, $dsn] = self::dataSource($config);
            if (! in_array($driver, PDO::getAvailableDrivers(), true)) {
                throw new RuntimeException("Enable the PHP pdo_{$driver} extension for Db2.");
            }
            $pdo = new PDO($driver.':'.$dsn, $config['username'], $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_CASE => PDO::CASE_LOWER,
            ]);
            $pdo->exec('SET CURRENT SCHEMA = "'.$schema.'"');

            return $pdo;
        }, $config['database'] ?: $config['dsn'], '', $config);
    }

    private static function dataSource(array $config): array
    {
        $dsn = trim($config['dsn']);
        $host = trim($config['host']);
        if ($dsn === '{IBM i Access ODBC Driver}') {
            if (! preg_match('/\A[a-zA-Z0-9_.:-]+\z/', $host)) {
                throw new RuntimeException('Configure a valid DB_HOST for IBM i Access ODBC.');
            }

            $database = trim($config['database']);
            if ($database !== '' && ! preg_match('/\A[a-zA-Z0-9_@#$*-]+\z/', $database)) {
                throw new RuntimeException('Configure a valid IBM i relational database name.');
            }

            $ssl = (int) $config['ssl'];
            $connectionString = "DRIVER={$dsn};SYSTEM={$host};NAM=0;CMT=1;DFT=5;SSL={$ssl};SIGNON=2;";
            if ($database !== '') {
                $connectionString .= "DATABASE={$database};";
            }

            return ['odbc', $connectionString];
        }

        if ($host === '' || str_contains($dsn, '=')) {
            if ($dsn === '') {
                throw new RuntimeException('Configure DB2_DSN or DB_HOST and DB_DATABASE for Db2.');
            }

            return ['odbc', $dsn];
        }

        $database = trim($config['database']) ?: $dsn;
        if ($database === '') {
            throw new RuntimeException('Configure DB_DATABASE for the Db2 host connection.');
        }
        $port = $config['port'];
        if (! preg_match('/\A[a-zA-Z0-9_.:-]+\z/', $host)
            || ! preg_match('/\A[a-zA-Z0-9_@#$-]+\z/', $database)
            || $port < 1 || $port > 65535) {
            throw new RuntimeException('Configure a valid Db2 database, host and port.');
        }

        return ['ibm', "DATABASE={$database};HOSTNAME={$host};PORT={$port};PROTOCOL=TCPIP;CONNECTTIMEOUT=5"];
    }

    protected function getDefaultQueryGrammar(): Db2Grammar
    {
        return new Db2Grammar($this);
    }

    protected function isUniqueConstraintError(Exception $exception): bool
    {
        return $exception instanceof PDOException
            && (string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23505';
    }
}
