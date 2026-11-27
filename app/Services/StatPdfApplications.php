<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class StatPdfApplications
{
    public static function table(string $name): Builder
    {
        $prefix = DB::connection()->getDriverName() === 'db2' ? 'statpdf.' : '';

        return DB::table($prefix.$name);
    }
}
