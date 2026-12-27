<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http;

use App\Modules\Identity\Domain\ProblemException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyCsrfHeaderMiddleware
{
    public const COOKIE_NAME = 'XSRF-TOKEN';

    public const HEADER_NAME = 'X-XSRF-TOKEN';

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array(strtoupper($request->method()), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $cookieToken = $request->cookie(self::COOKIE_NAME);
            $headerToken = $request->header(self::HEADER_NAME);

            if (
                ! is_string($cookieToken)
                || $cookieToken === ''
                || ! is_string($headerToken)
                || $headerToken === ''
                || ! hash_equals(rawurldecode($cookieToken), $headerToken)
            ) {
                throw ProblemException::forbidden(
                    'Proteksi CSRF gagal. Panggil /sanctum/csrf-cookie dan kirim X-XSRF-TOKEN yang cocok.',
                    'CSRF_MISMATCH'
                );
            }
        }

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
