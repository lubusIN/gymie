<?php

namespace App\Http\Middleware;

use App\Filament\Pages\WorkspaceSetup as SetupPage;
use App\Services\WorkspaceSetup;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RedirectToWorkspaceSetup
{
    public function __construct(private readonly WorkspaceSetup $setup) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs(SetupPage::getRouteName(), '*.auth.logout')
            && $this->setup->mayComplete(Filament::auth()->user())
            && $this->setup->pending()) {
            return redirect()->to(SetupPage::getUrl());
        }

        return $next($request);
    }
}
