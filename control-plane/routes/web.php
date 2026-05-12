<?php

use App\Http\Controllers\Ui\AuditController;
use App\Http\Controllers\Ui\ChargersController;
use App\Http\Controllers\Ui\DashboardController;
use App\Http\Controllers\Ui\GatewayController;
use App\Http\Controllers\Ui\GroupsController;
use App\Http\Controllers\Ui\PumpController;
use App\Http\Controllers\Ui\RulesController;
use App\Http\Controllers\Ui\SystemController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DashboardController::class, 'show'])->name('dashboard');

// Groups + chargers (created in Task 2)
Route::get('/groups',                       [GroupsController::class, 'index'])->name('groups.index');
Route::post('/groups',                      [GroupsController::class, 'store'])->name('groups.store');
Route::get('/groups/{group}',               [GroupsController::class, 'show'])->name('groups.show');
Route::delete('/groups/{group}',            [GroupsController::class, 'destroy'])->name('groups.destroy');
Route::post('/groups/{group}/chargers',     [ChargersController::class, 'store'])->name('chargers.store');

// Rules (created in Task 3)
Route::get('/groups/{group}/rules/new',     [RulesController::class, 'create'])->name('rules.create');
Route::post('/groups/{group}/rules',        [RulesController::class, 'store'])->name('rules.store');
Route::get('/rules/{rule}',                 [RulesController::class, 'show'])->name('rules.show');
Route::get('/rules/{rule}/edit',            [RulesController::class, 'edit'])->name('rules.edit');
Route::put('/rules/{rule}',                 [RulesController::class, 'update'])->name('rules.update');
Route::post('/rules/{rule}/pause',          [RulesController::class, 'pause'])->name('rules.pause');
Route::post('/rules/{rule}/resume',         [RulesController::class, 'resume'])->name('rules.resume');
Route::delete('/rules/{rule}',              [RulesController::class, 'destroy'])->name('rules.destroy');

// Observability (Task 4)
Route::get('/audit',                        [AuditController::class, 'index'])->name('audit');
Route::get('/system',                       [SystemController::class, 'index'])->name('system');

// Daemons + gateway (Task 5)
Route::post('/pump/{which}',                [PumpController::class, 'pump'])
    ->where('which', 'all|outbox|scheduler|reconciler|audit|boot-converge')
    ->name('pump');
Route::get('/gateway',                      [GatewayController::class, 'show'])->name('gateway.show');
Route::post('/gateway/reset',               [GatewayController::class, 'reset'])->name('gateway.reset');
Route::post('/gateway/inject-failure',      [GatewayController::class, 'injectFailure'])->name('gateway.inject');
