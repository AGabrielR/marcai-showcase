<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureSalesAccess;
use App\Http\Middleware\EnsureCentral;
use App\Http\Middleware\EnsureTenant;
use App\Http\Middleware\EnsureTenantOwner;
use App\Http\Middleware\EnsureTenantUser;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PurgeLegacySessionCookie;
use App\Http\Middleware\ResolveTenant;
use App\Services\ErrorReportService;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->web(
            prepend: [
                ResolveTenant::class,
            ],
            append: [
                PurgeLegacySessionCookie::class,
                HandleInertiaRequests::class,
                AddLinkHeadersForPreloadedAssets::class,
            ],
        );

        $middleware->encryptCookies(except: [\App\Support\DisplayTimezone::COOKIE, \App\Support\TeamDevice::COOKIE]);
        $middleware->validateCsrfTokens(except: ['erros-do-navegador', 'presenca', 'presenca/sair', 'funil', 'pagamentos/notificacao', 'pagamentos/marcai']);

        $middleware->alias([
            'tenant' => EnsureTenant::class,
            'central' => EnsureCentral::class,
            'admin' => EnsureAdmin::class,
            'sales' => EnsureSalesAccess::class,
            'tenant.user' => EnsureTenantUser::class,
            'tenant.owner' => EnsureTenantOwner::class,
            'module' => \App\Http\Middleware\EnsureModule::class,
            'team.device' => \App\Http\Middleware\RememberTeamDevice::class,
        ]);

        $middleware->redirectGuestsTo(fn () => route('login'));

        $middleware->redirectUsersTo(function () {
            $user = auth()->user();

            if ($user && $user->isSeller()) {
                return route('admin.sales');
            }

            return $user && $user->isAdmin()
                ? route('admin.dashboard')
                : route('panel.dashboard');
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (Throwable $e): void {
            try {
                app(ErrorReportService::class)->recordException($e);
            } catch (Throwable) {
            }
        });
    })->create();
