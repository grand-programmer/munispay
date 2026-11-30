<?php

return [
    'endpoint' => env('MUNIS_ENDPOINT_URL', rtrim(env('APP_URL', 'http://statmunis.loc'), '/').'/munis/munis'),
    'currency' => (string) env('MUNIS_CURRENCY', '860'),
    'amount_unit' => env('MUNIS_AMOUNT_UNIT'),
    'payee' => [
        'branch' => (string) env('MUNIS_PAYEE_BRANCH', ''),
        'account' => (string) env('MUNIS_PAYEE_ACCOUNT', ''),
        'name' => (string) env('MUNIS_PAYEE_NAME', ''),
        'inn' => (string) env('MUNIS_PAYEE_INN', ''),
    ],
];
