<?php

use App\Http\Middleware\ActionAuditLogger;
use App\Http\Middleware\BlockMutations;
use App\Http\Middleware\EnforceMobileTokenAccess;
use App\Http\Middleware\EnsureCurrentSession;
use App\Http\Middleware\EnsurePasswordHasBeenChanged;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\HandleExplicitCors;
use App\Http\Middleware\VerifyAdminRole;
use App\Http\Middleware\VerifyExamAccess;
use App\Http\Middleware\VerifyTeacherRole;
use App\Http\Middleware\TrustDeploymentProxies;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class, TrustDeploymentProxies::class);
        $middleware->replace(\Illuminate\Http\Middleware\HandleCors::class, HandleExplicitCors::class);

        $middleware->statefulApi();
        $middleware->api(prepend: [EnforceMobileTokenAccess::class]);

        // Todos los alias de middleware consolidados en un solo arreglo
        $middleware->alias([
            'teacher.role' => VerifyTeacherRole::class,
            'block.mutations' => BlockMutations::class,
            'audit.logger' => ActionAuditLogger::class,
            'verify.admin' => VerifyAdminRole::class,
            'password.changed' => EnsurePasswordHasBeenChanged::class,
            'session.current' => EnsureCurrentSession::class,
            'role' => EnsureUserHasRole::class,
            'verify.exam.access' => VerifyExamAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'La sesión no es válida o ha expirado.'], 401);
            }
        });
        // Database guards (unique keys, RESTRICT foreign keys, no-delete triggers) answer with a clear message, never a 500.
        $exceptions->render(function (QueryException $exception, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }
            $state = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            return match ($state) {
                '23505' => response()->json(['message' => str_contains($exception->getMessage(), 'role_user_single_administrator')
                    ? 'El rol de administrador solo puede tenerlo un usuario.'
                    : 'Ya existe un registro con esos datos. Revisa los campos que deben ser únicos.'], 409),
                '23503', '23001' => response()->json(['message' => 'No se puede completar la acción porque hay registros relacionados. Desactiva el registro en lugar de eliminarlo.'], 409),
                default => null,
            };
        });
    })->create();
