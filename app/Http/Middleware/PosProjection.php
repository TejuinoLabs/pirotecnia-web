<?php

namespace App\Http\Middleware;

use App\Services\Cashier\PosAccess;
use Closure;
use Illuminate\Http\JsonResponse;

/** A shared web/API response boundary for the cashier's explicit projections. */
class PosProjection
{
    public function handle($request, Closure $next)
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        if (! $response instanceof JsonResponse || ! $request->user()) {
            return $response;
        }
        $access = app(PosAccess::class);
        $user = $request->user();
        $costs = $access->allows($user, 'finance.costs.view');
        $profits = $access->allows($user, 'finance.profit.view');
        $filter = function ($data) use (&$filter, $costs, $profits) {
            if (! is_array($data)) {
                return $data;
            }
            foreach ($data as $key => $value) {
                if (is_string($key) && ((! $costs && in_array($key, ['cost', 'purchase_cost', 'purchase_price', 'unit_cost', 'cost_cents', 'total_cost', 'total_cost_cents'], true)) || (! $profits && preg_match('/^(?:gross_|net_)?(?:profit|margin)(?:_cents|_percent|_percentage)?$/D', $key)) || in_array($key, ['salary', 'employee_salary'], true))) {
                    unset($data[$key]);
                } else {
                    $data[$key] = $filter($value);
                }
            }

            return $data;
        };

        return $response->setData($filter($response->getData(true)));
    }
}
