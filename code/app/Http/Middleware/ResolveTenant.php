<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenant
{
    public function __construct(protected TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $slug = $this->extractSlug($request->getHost());

        if ($slug === null) {
            return $next($request);
        }

        $tenant = Tenant::where('slug', $slug)->first();

        if (! $tenant) {
            return Inertia::render('Errors/TenantNotFound', [
                'slug' => $slug,
                'centralUrl' => config('app.url'),
            ])->toResponse($request)->setStatusCode(404);
        }

        if (! $tenant->active) {
            return Inertia::render('Errors/TenantInactive', [
                'tenant' => ['name' => $tenant->name, 'slug' => $tenant->slug],
                'centralUrl' => config('app.url'),
            ])->toResponse($request)->setStatusCode(403);
        }

        $this->context->set($tenant);

        View::share('appName', $tenant->name);
        View::share('appThemeColor', $tenant->primary_color);
        View::share('shareMeta', [
            'title' => $tenant->name,
            'description' => $tenant->sellsProducts()
                ? 'Faça seu pedido pelo celular, sem baixar aplicativo.'
                : 'Agende seu horário pelo celular, sem baixar aplicativo.',
            'image' => $request->getSchemeAndHttpHost().'/app-icon-512.png',
            'url' => $request->getSchemeAndHttpHost(),
        ]);

        return $next($request);
    }

    protected function extractSlug(string $host): ?string
    {
        $central = strtolower(config('app.central_domain', 'localhost'));
        $host = strtolower($host);

        if ($host === $central || $host === 'www.'.$central || filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }

        foreach (['.'.$central, '-'.$central] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                $slug = substr($host, 0, -strlen($suffix));

                return $slug === '' || $slug === 'www' ? null : $slug;
            }
        }

        return null;
    }
}
