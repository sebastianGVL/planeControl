<?php

use App\Http\Controllers\SetLimitController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/set-limit', [SetLimitController::class, 'setLimit']);
