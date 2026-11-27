<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Db2ConnectionTest extends TestCase
{
    public function test_db2_payment_lookup_compiles_with_a_transaction_lock_and_bound_application_number(): void
    {
        $lookup = DB::connection('db2')->table('statpdf.applications')
            ->where('appnum', '0000000001')
            ->lockForUpdate()
            ->limit(1);

        $this->assertSame(
            'select * from "STATPDF"."APPLICATIONS" where "APPNUM" = ? fetch first 1 rows only for read only with rs use and keep exclusive locks',
            $lookup->toSql(),
        );
        $this->assertSame(['0000000001'], $lookup->getBindings());
    }
}
