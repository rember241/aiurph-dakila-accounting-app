<?php

namespace App\Http\Middleware;

use App\Services\FinancialRead;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class FinancialReadSnapshot
{
    public function handle(Request $request, Closure $next): Response
    {
        // Keep session updates outside the read-only report transaction.
        $response = FinancialRead::snapshot(fn () => $next($request));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
