<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Domain\IdentityGatewayPort;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Identity\Domain\SessionContext;
use App\Modules\Identity\Infrastructure\PgAuthRepository;
use Illuminate\Support\Facades\RateLimiter;
use PragmaRX\Google2FA\Google2FA;

final class AuthService
{
    private const DUMMY_BCRYPT = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

    private const SESSION_TTL_SECONDS = 28800;

    public function __construct(
        private readonly PgAuthRepository $repository,
        private readonly IdentityGatewayPort $gateway,
    ) {}

    /**
     * @return array{raw_token: string, response: array{state: string, challenge_id?: string}}
     */
    public function login(string $loginKey, string $password, ?string $ip, ?string $userAgent): array
    {
        $throttleKey = 'nr-login:'.strtolower($loginKey).'|'.($ip ?? 'local');
        if (RateLimiter::tooManyAttempts($throttleKey, 10)) {
            throw new ProblemException(
                429,
                'RATE_LIMITED',
                'Terlalu banyak percobaan',
                'Batas percobaan masuk terlampaui. Tunggu sebelum mencoba lagi.',
                'urn:nata-raksa:problem:rate-limited',
                true
            );
        }

        $account = $this->repository->findLogin($loginKey);
        $hashToVerify = $account['password_hash'] ?? self::DUMMY_BCRYPT;
        $passwordOk = password_verify($password, $hashToVerify);

        if ($account === null || $account['person_disabled'] || ! $passwordOk) {
            RateLimiter::hit($throttleKey, 60);
            throw ProblemException::forbidden('Kredensial masuk tidak valid atau akun dinonaktifkan.', 'INVALID_CREDENTIALS');
        }

        RateLimiter::clear($throttleKey);

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $requiresMfa = $account['mfa_secret'] !== null;

        $created = $this->repository->createSession(
            $tokenHash,
            $account['login_id'],
            ! $requiresMfa,
            self::SESSION_TTL_SECONDS,
            $ip,
            $userAgent
        );

        if ($requiresMfa) {
            return [
                'raw_token' => $rawToken,
                'response' => [
                    'state' => 'mfa_required',
                    'challenge_id' => (string) $created['challenge_id'],
                ],
            ];
        }

        return [
            'raw_token' => $rawToken,
            'response' => [
                'state' => 'authenticated',
            ],
        ];
    }

    /**
     * @return array{raw_token: string, me: array{person_id: string, name: string, roles: list<array{mandate_id: string, code: string, action: string, site_id: string, expires_at: string}>}}
     */
    public function verifyMfa(?string $currentRawToken, string $challengeId, string $code): array
    {
        if ($currentRawToken === null || $currentRawToken === '') {
            throw ProblemException::unauthorized('Sesi pra-verifikasi tidak ditemukan.');
        }

        $challengeUuid = TransactionalMandateRunner::assertValidUuid($challengeId, 'challenge_id');
        if (! preg_match('/^[0-9]{6}$/', $code)) {
            throw ProblemException::validation('Kode MFA harus terdiri atas 6 digit angka.', [
                ['field' => 'code', 'message' => 'Harus 6 digit angka.'],
            ]);
        }

        $tokenHash = hash('sha256', $currentRawToken);
        $secret = $this->repository->getMfaSecretForChallenge($tokenHash, $challengeUuid);
        if ($secret === null) {
            throw ProblemException::forbidden('Tantangan MFA tidak berlaku, kedaluwarsa, atau terkunci.', 'CHALLENGE_INVALID');
        }

        $codeValid = $this->checkMfaCode($secret, $code);
        $newRawToken = bin2hex(random_bytes(32));
        $newTokenHash = hash('sha256', $newRawToken);

        $verified = $this->repository->completeMfa($tokenHash, $challengeUuid, $newTokenHash, $codeValid);
        if ($verified === null) {
            throw ProblemException::forbidden('Kode verifikasi dua faktor tidak cocok.', 'MFA_INVALID_CODE');
        }

        return [
            'raw_token' => $newRawToken,
            'me' => $this->buildMePayload($verified['person_id'], $verified['person_name']),
        ];
    }

    public function resolveAuthenticatedSession(?string $rawToken): SessionContext
    {
        if ($rawToken === null || $rawToken === '') {
            throw ProblemException::unauthorized('Cookie sesi tidak ditemukan.');
        }

        $session = $this->repository->resolveSession(hash('sha256', $rawToken));
        if ($session === null || ! $session->mfaVerified) {
            throw ProblemException::unauthorized('Sesi belum terverifikasi penuh, telah berakhir, atau dicabut.');
        }

        return $session;
    }

    /**
     * @return array{person_id: string, name: string, roles: list<array{mandate_id: string, code: string, action: string, site_id: string, expires_at: string}>}
     */
    public function me(SessionContext $session): array
    {
        return $this->buildMePayload($session->personId, $session->personName);
    }

    public function logout(SessionContext $session): void
    {
        $this->repository->logoutSession($session->rawTokenHash);
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function revokeSession(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $targetAccountId,
        string $reason,
    ): array {
        $accountUuid = TransactionalMandateRunner::assertValidUuid($targetAccountId, 'accountId');
        $canonical = json_encode(['account_id' => $accountUuid, 'reason' => $reason], JSON_THROW_ON_ERROR);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'revokeSession',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AKS01', 'session.revoke'],
            candidateRoles: ['AD'],
            requiredSiteId: null,
            callback: function () use ($accountUuid, $reason, $idempotencyKey): array {
                $record = $this->repository->revokeAccountSessions($accountUuid, $reason, $idempotencyKey);

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $record['id'],
                ];
            }
        );
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function withdrawMandate(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $targetMandateId,
        int $baseRevision,
        string $reason,
    ): array {
        $targetUuid = TransactionalMandateRunner::assertValidUuid($targetMandateId, 'mandateId');
        $canonical = json_encode([
            'mandate_id' => $targetUuid,
            'base_revision' => $baseRevision,
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'withdrawMandate',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AKS04', 'mandate.withdraw'],
            candidateRoles: ['OW', 'PK'],
            requiredSiteId: null,
            callback: function () use ($targetUuid, $baseRevision, $reason, $idempotencyKey): array {
                $record = $this->repository->withdrawMandate($targetUuid, $baseRevision, $reason, $idempotencyKey);

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $record['id'],
                ];
            }
        );
    }

    /**
     * @return array{person_id: string, name: string, roles: list<array{mandate_id: string, code: string, action: string, site_id: string, expires_at: string}>}
     */
    private function buildMePayload(string $personId, string $personName): array
    {
        $mandates = $this->repository->listActiveMandatesForPerson($personId);

        return [
            'person_id' => $personId,
            'name' => $personName,
            'roles' => array_map(
                static fn (MandateContext $m): array => [
                    'mandate_id' => $m->mandateId,
                    'code' => $m->roleCode,
                    'action' => $m->action,
                    'site_id' => $m->siteId,
                    'expires_at' => $m->expiresAt,
                ],
                $mandates
            ),
        ];
    }

    private function checkMfaCode(string $secret, string $code): bool
    {
        if (str_starts_with($secret, 'STATIC:')) {
            $expected = substr($secret, 7);

            return hash_equals($expected, $code);
        }

        return (bool) (new Google2FA)->verifyKey($secret, $code, 1);
    }
}
