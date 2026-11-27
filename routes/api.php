<?php

use App\Http\Controllers\MunisController;
use Illuminate\Support\Facades\Route;

Route::get('/munis', [MunisController::class, 'wsdl']);
Route::post('/munis', [MunisController::class, 'handle']);
