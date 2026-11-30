<?php

use App\Http\Controllers\MunisController;
use Illuminate\Support\Facades\Route;

Route::get('/munis/munis', [MunisController::class, 'wsdl']);
Route::post('/munis/munis', [MunisController::class, 'handle']);
