<?php

use App\Http\Controllers\BankController;
use App\Http\Controllers\IndexController;
use Illuminate\Support\Facades\Route;

Route::get('/', IndexController::class);
Route::post('/reset', [BankController::class, 'reset']);
Route::post('/event', [BankController::class, 'event']);
Route::get('/balance', [BankController::class, 'balance']);
