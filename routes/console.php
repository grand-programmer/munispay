<?php

use App\Services\StatPdfApplications;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::command('munis:db-check', function () {
    foreach (['applications', 'application_price', 'application_status'] as $table) {
        StatPdfApplications::table($table)->first(['id']);
    }
    DB::table('munis_payments')->first(['id']);

    $this->info('StatPDF source tables and Munis payments are accessible.');

    return 0;
})->purpose('Check connectivity and access to StatPDF and Munis tables');
