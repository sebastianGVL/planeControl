<?php

use App\Http\Controllers\Api\V1\ChargersController;
use App\Http\Controllers\Api\V1\GroupsController;
use App\Http\Controllers\Api\V1\RulesController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Groups
    Route::post('/groups',                    [GroupsController::class, 'store']);
    Route::get('/groups/{group}',             [GroupsController::class, 'show']);
    Route::delete('/groups/{group}',          [GroupsController::class, 'destroy']);

    // Chargers
    Route::post('/groups/{group}/chargers',   [ChargersController::class, 'store']);
    Route::get('/groups/{group}/chargers',    [ChargersController::class, 'index']);

    // Rules
    Route::post('/groups/{group}/rules',      [RulesController::class, 'store']);
    Route::get('/rules',                      [RulesController::class, 'index']);
    Route::get('/rules/{rule}',               [RulesController::class, 'show']);
    Route::patch('/rules/{rule}',             [RulesController::class, 'update']);
    Route::post('/rules/{rule}/pause',        [RulesController::class, 'pause']);
    Route::post('/rules/{rule}/resume',       [RulesController::class, 'resume']);
    Route::delete('/rules/{rule}',            [RulesController::class, 'destroy']);
});
