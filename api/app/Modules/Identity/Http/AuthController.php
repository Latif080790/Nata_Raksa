<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http;

use App\Modules\Identity\Application\AuthService;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Identity\Domain\SessionContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

final class AuthController
{
    public function __construct(
        private readonly AuthService $authService,
    ) {}

    public function csrfCookie(Request $request): Response
    {
        $existing = $request->cookie(VerifyCsrfHeaderMiddleware::COOKIE_NAME);
        $token = is_string($existing) && strlen($existing) >= 32
            ? $existing
            : bin2hex(random_bytes(24));

        $response = new Response('', 204, ['Cache-Control' => 'no-store']);
        $response->headers->setCookie($this->buildXsrfCookie($token, $request->isSecure()));

        return $response;
    }

    public function login(Request $request): JsonResponse
    {
        $body = self::decodeStrictJsonObject($request, ['login', 'password']);
        $login = $body['login'] ?? null;
        $password = $body['password'] ?? null;

        $violations = [];
        if (! is_string($login) || trim($login) === '' || mb_strlen($login) > 255) {
            $violations[] = ['field' => 'login', 'message' => 'Wajib berupa teks 1–255 karakter.'];
        }
        if (! is_string($password) || $password === '' || mb_strlen($password) > 255) {
            $violations[] = ['field' => 'password', 'message' => 'Wajib berupa teks 1–255 karakter.'];
        }
        if ($violations !== []) {
            throw ProblemException::validation('Masukan login tidak memenuhi kontrak.', $violations);
        }

        $result = $this->authService->login(
            trim((string) $login),
            (string) $password,
            $request->ip(),
            $request->userAgent()
        );

        $response = new JsonResponse($result['response'], 200, ['Cache-Control' => 'no-store']);
        $response->headers->setCookie($this->buildSessionCookie($result['raw_token'], $request->isSecure()));
        $response->headers->setCookie($this->buildXsrfCookie(bin2hex(random_bytes(24)), $request->isSecure()));

        return $response;
    }

    public function challenge(Request $request): JsonResponse
    {
        $body = self::decodeStrictJsonObject($request, ['challenge_id', 'code']);
        $challengeId = $body['challenge_id'] ?? null;
        $code = $body['code'] ?? null;

        if (! is_string($challengeId) || ! is_string($code)) {
            throw ProblemException::validation('challenge_id dan code wajib berupa teks.');
        }

        $currentRaw = $request->cookie(AuthenticateSessionMiddleware::SESSION_COOKIE);
        $result = $this->authService->verifyMfa(
            is_string($currentRaw) ? $currentRaw : null,
            $challengeId,
            $code
        );

        $response = new JsonResponse($result['me'], 200, ['Cache-Control' => 'no-store']);
        $response->headers->setCookie($this->buildSessionCookie($result['raw_token'], $request->isSecure()));
        $response->headers->setCookie($this->buildXsrfCookie(bin2hex(random_bytes(24)), $request->isSecure()));

        return $response;
    }

    public function me(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        return new JsonResponse($this->authService->me($session), 200, ['Cache-Control' => 'no-store']);
    }

    public function logout(Request $request): Response
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $this->authService->logout($session);

        $response = new Response('', 204, ['Cache-Control' => 'no-store']);
        $response->headers->clearCookie(AuthenticateSessionMiddleware::SESSION_COOKIE, '/');
        $response->headers->clearCookie(VerifyCsrfHeaderMiddleware::COOKIE_NAME, '/');

        return $response;
    }

    public function revokeSession(Request $request, string $accountId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = self::decodeStrictJsonObject($request, ['reason']);
        $reason = $body['reason'] ?? null;

        if (! is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 4000) {
            throw ProblemException::validation('Alasan pencabutan sesi wajib diisi (1–4.000 karakter).', [
                ['field' => 'reason', 'message' => 'Wajib berupa teks 1–4.000 karakter.'],
            ]);
        }

        $result = $this->authService->revokeSession(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            targetAccountId: $accountId,
            reason: trim($reason),
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function withdrawMandate(Request $request, string $mandateId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = self::decodeStrictJsonObject($request, ['base_revision', 'reason']);
        $baseRevision = $body['base_revision'] ?? null;
        $reason = $body['reason'] ?? null;

        $violations = [];
        if (! is_int($baseRevision) || $baseRevision < 1) {
            $violations[] = ['field' => 'base_revision', 'message' => 'Wajib bilangan bulat >= 1.'];
        }
        if (! is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 4000) {
            $violations[] = ['field' => 'reason', 'message' => 'Wajib berupa teks 1–4.000 karakter.'];
        }
        if ($violations !== []) {
            throw ProblemException::validation('Masukan penarikan mandat tidak valid.', $violations);
        }

        $result = $this->authService->withdrawMandate(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            targetMandateId: $mandateId,
            baseRevision: (int) $baseRevision,
            reason: trim((string) $reason),
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    /**
     * Memastikan badan JSON bertipe objek dan menolak additionalProperties sesuai kontrak OpenAPI 3.1.0.
     *
     * @param  list<string>  $allowedKeys
     * @return array<string, mixed>
     */
    public static function decodeStrictJsonObject(Request $request, array $allowedKeys): array
    {
        $raw = $request->getContent();
        if ($raw === '') {
            throw ProblemException::badRequest('Badan permintaan JSON wajib disertakan.');
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw ProblemException::badRequest('Badan permintaan harus berupa objek JSON yang sah.');
        }

        $extra = array_diff(array_keys($decoded), $allowedKeys);
        if ($extra !== []) {
            $violations = array_map(
                static fn (string $field): array => ['field' => $field, 'message' => 'Bidang tidak diizinkan oleh kontrak.'],
                array_values($extra)
            );
            throw ProblemException::validation('Terdapat bidang di luar kontrak (additionalProperties: false).', $violations);
        }

        return $decoded;
    }

    private function buildSessionCookie(string $rawToken, bool $secure): Cookie
    {
        return Cookie::create(
            name: AuthenticateSessionMiddleware::SESSION_COOKIE,
            value: $rawToken,
            expire: time() + 28800,
            path: '/',
            domain: null,
            secure: $secure,
            httpOnly: true,
            raw: false,
            sameSite: Cookie::SAMESITE_LAX
        );
    }

    private function buildXsrfCookie(string $token, bool $secure): Cookie
    {
        return Cookie::create(
            name: VerifyCsrfHeaderMiddleware::COOKIE_NAME,
            value: $token,
            expire: time() + 28800,
            path: '/',
            domain: null,
            secure: $secure,
            httpOnly: false,
            raw: false,
            sameSite: Cookie::SAMESITE_LAX
        );
    }
}
