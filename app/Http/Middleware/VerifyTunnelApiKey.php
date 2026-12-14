<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protects endpoints exposed through the Cloudflare tunnel (consumed by mystore).
 *
 * When an API key is configured, requests must send it in the `X-API-KEY`
 * header (or as a bearer token). When no key is configured the endpoint is open,
 * which preserves the previous behaviour of the invoice validation routes.
 */
class VerifyTunnelApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $apiKey = config('services.invoice_api.key', env('INVOICE_API_KEY', env('CF_TUNNEL_API_KEY')));

        if (!empty($apiKey)) {
            $providedKey = $request->header('X-API-KEY') ?? $request->bearerToken();

            if (!is_string($providedKey) || !hash_equals((string) $apiKey, $providedKey)) {
                return response()->json([
                    'status' => false,
                    'valid' => false,
                    'message' => 'Unauthorized: Invalid or missing API key.',
                ], 401);
            }
        }

        return $next($request);
    }
}
