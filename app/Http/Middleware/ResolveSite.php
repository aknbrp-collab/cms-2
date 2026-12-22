<?php

namespace App\Http\Middleware;

use App\Models\Site;
use App\Support\CurrentSite;
use App\Support\Standby;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve the public site from the request host.
 */
class ResolveSite
{
    public function __construct(protected CurrentSite $currentSite) {}

    public function handle(Request $request, Closure $next): Response
    {
        $standbySite = Standby::siteForHost($request->getHost());

        $site = Site::query()
            ->when(
                $standbySite,
                fn (Builder $query) => $query->where('key', $standbySite?->value),
                fn (Builder $query) => $query->where('domain', $request->getHost()),
            )
            ->where('is_active', true)
            ->first();

        abort_if($site === null, 404);
        // A registration or question sent to a copy would be lost at the next sync.
        abort_if(Standby::enabled() && ! $request->isMethodSafe(), 503);

        $this->currentSite->set($site);

        return $next($request);
    }
}
