<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http;

use App\Modules\Identity\Application\AuthService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateSessionMiddleware
{
    public const SESSION_COOKIE = 'nr_session';

    public const ATTR_SESSION = 'nr.session_context';

    public function __construct(
        private readonly AuthService $authService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $rawToken = $request->cookie(self::SESSION_COOKIE);
        $session = $this->authService->resolveAuthenticatedSession(is_string($rawToken) ? $rawToken : null);
        $request->attributes->set(self::ATTR_SESSION, $session);

        return $next($request);
    }
}
