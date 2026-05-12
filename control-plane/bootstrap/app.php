<?php

use App\Domain\Charger\ChargerNotFoundException;
use App\Domain\Group\GroupNotFoundException;
use App\Domain\Rule\ConcurrentRuleWriteException;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\Exceptions\UnknownRuleTypeException;
use App\Domain\Rule\RuleNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Map Domain exceptions to HTTP responses (§13 error mapping).
        $exceptions->render(function (InvalidRuleParamsException $e) {
            return response()->json([
                'error'   => 'invalid_rule_params',
                'message' => $e->getMessage(),
                'fields'  => $e->fieldErrors,
            ], 422);
        });
        $exceptions->render(function (UnknownRuleTypeException $e) {
            return response()->json([
                'error'   => 'unknown_rule_type',
                'message' => $e->getMessage(),
                'type'    => $e->type->value,
            ], 422);
        });
        $exceptions->render(function (ConcurrentRuleWriteException $e) {
            return response()->json([
                'error'   => 'concurrent_rule_write',
                'message' => 'Another writer is updating this (group, source). Retry.',
                'source'  => $e->source,
                'group_id'=> $e->groupId->uuid,
            ], 409);
        });
        $exceptions->render(fn(GroupNotFoundException $e)   => response()->json(['error' => 'group_not_found',   'message' => $e->getMessage()], 404));
        $exceptions->render(fn(ChargerNotFoundException $e) => response()->json(['error' => 'charger_not_found', 'message' => $e->getMessage()], 404));
        $exceptions->render(fn(RuleNotFoundException $e)    => response()->json(['error' => 'rule_not_found',    'message' => $e->getMessage()], 404));
    })->create();
