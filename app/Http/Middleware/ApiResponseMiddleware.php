<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiResponseMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->is('api/*') || ! $response instanceof JsonResponse) {
            return $response;
        }

        $payload = $response->getData(true);
        $payload = is_array($payload) ? $payload : [];

        if (array_key_exists('success', $payload)) {
            return $response;
        }

        if ($response->getStatusCode() >= 400) {
            $response->setData([
                'success' => false,
                'message' => $payload['message'] ?? 'The request could not be completed.',
                'errors' => $payload['errors'] ?? [],
            ]);

            return $response;
        }

        $response->setData([
            'success' => true,
            'message' => $payload['message'] ?? 'Request completed successfully.',
            'data' => $payload['data'] ?? null,
        ]);

        return $response;
    }
}
