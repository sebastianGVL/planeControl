<?php

use App\Http\Controllers\SetLimitController;
use App\Http\Controllers\TestController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/set-limit', [SetLimitController::class, 'setLimit']);

Route::get('/test/calls',            [TestController::class, 'calls']);
Route::post('/test/inject-failure',  [TestController::class, 'injectFailure']);
Route::post('/test/reset',           [TestController::class, 'reset']);
