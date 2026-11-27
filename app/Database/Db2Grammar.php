<?php

namespace App\Database;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\Grammar;

final class Db2Grammar extends Grammar
{
    protected function wrapValue($value): string
    {
        return parent::wrapValue(strtoupper($value));
    }

    protected function compileLimit(Builder $query, $limit): string
    {
        return 'fetch first '.(int) $limit.' rows only';
    }

    protected function compileLock(Builder $query, $value): string
    {
        if ($value !== true) {
            return parent::compileLock($query, $value) ?? '';
        }

        return 'for read only with rs use and keep exclusive locks';
    }
}
