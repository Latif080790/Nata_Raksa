<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure;

use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Identity\Domain\SessionContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class PgAuthRepository
{
    /**
     * @return array{login_id: string, person_id: string, person_name: string, password_hash: string, mfa_secret: ?string, session_epoch: int, person_disabled: bool}|null
     */
    public function findLogin(string $loginKey): ?array
    {
        $rows = DB::select('SELECT * FROM iam.auth_find_login(?)', [$loginKey]);
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];

        return [
            'login_id' => (string) $row->login_id,
            'person_id' => (string) $row->person_id,
            'person_name' => (string) $row->person_name,
            'password_hash' => (string) $row->password_hash,
            'mfa_secret' => $row->mfa_secret !== null && $row->mfa_secret !== '' ? (string) $row->mfa_secret : null,
            'session_epoch' => (int) $row->session_epoch,
            'person_disabled' => (bool) $row->person_disabled,
        ];
    }

    /**
     * @return array{session_id: string, challenge_id: ?string}
     */
    public function createSession(
        string $tokenHash,
        string $loginId,
        bool $mfaVerified,
        int $ttlSeconds,
        ?string $ip,
        ?string $userAgent,
    ): array {
        $rows = DB::select(
            'SELECT * FROM iam.auth_create_session(?, ?::uuid, ?, ?, ?, ?)',
            [$tokenHash, $loginId, $mfaVerified, $ttlSeconds, $ip, $userAgent]
        );
        $row = $rows[0];

        return [
            'session_id' => (string) $row->session_id,
            'challenge_id' => $row->challenge_id !== null ? (string) $row->challenge_id : null,
        ];
    }

    public function resolveSession(string $tokenHash): ?SessionContext
    {
        $rows = DB::select('SELECT * FROM iam.auth_resolve_session(?)', [$tokenHash]);
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];

        return new SessionContext(
            sessionId: (string) $row->session_id,
            loginId: (string) $row->login_id,
            personId: (string) $row->person_id,
            personName: (string) $row->person_name,
            mfaVerified: (bool) $row->mfa_verified,
            rawTokenHash: $tokenHash,
        );
    }

    public function getMfaSecretForChallenge(string $tokenHash, string $challengeId): ?string
    {
        $rows = DB::select(
            'SELECT iam.auth_get_mfa_secret_for_challenge(?, ?::uuid) AS secret',
            [$tokenHash, $challengeId]
        );
        if ($rows === [] || $rows[0]->secret === null || $rows[0]->secret === '') {
            return null;
        }

        return (string) $rows[0]->secret;
    }

    /**
     * @return array{person_id: string, person_name: string}|null
     */
    public function completeMfa(
        string $tokenHash,
        string $challengeId,
        string $newTokenHash,
        bool $codeValid,
    ): ?array {
        try {
            $rows = DB::select(
                'SELECT * FROM iam.auth_complete_mfa(?, ?::uuid, ?, ?)',
                [$tokenHash, $challengeId, $newTokenHash, $codeValid]
            );
        } catch (QueryException $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'session_expired')) {
                throw ProblemException::unauthorized();
            }
            if (str_contains($msg, 'challenge_locked')) {
                throw ProblemException::forbidden('Batas percobaan MFA terlampaui. Sesi ditutup.', 'MFA_LOCKED');
            }
            throw ProblemException::forbidden('Tantangan MFA tidak berlaku atau sudah kedaluwarsa.', 'CHALLENGE_INVALID');
        }

        if ($rows === []) {
            return null;
        }

        return [
            'person_id' => (string) $rows[0]->person_id,
            'person_name' => (string) $rows[0]->person_name,
        ];
    }

    public function logoutSession(string $tokenHash): bool
    {
        $rows = DB::select('SELECT iam.auth_logout_session(?) AS ok', [$tokenHash]);

        return $rows !== [] && (bool) $rows[0]->ok;
    }

    /**
     * @return list<MandateContext>
     */
    public function listActiveMandatesForPerson(string $personId): array
    {
        return DB::transaction(function () use ($personId): array {
            DB::statement('SET LOCAL ROLE nr_runtime');
            DB::select("SELECT set_config('nr.person', ?, true)", [$personId]);
            $rows = DB::select('SELECT * FROM iam.auth_list_my_mandates()');

            $result = [];
            foreach ($rows as $row) {
                $result[] = new MandateContext(
                    mandateId: (string) $row->mandate_id,
                    personId: $personId,
                    roleCode: (string) $row->role_code,
                    action: (string) $row->action,
                    siteId: (string) $row->site_id,
                    clientId: (string) $row->client_id,
                    branchId: (string) $row->branch_id,
                    expiresAt: CarbonImmutable::parse((string) $row->expires_at)->toIso8601String(),
                );
            }

            return $result;
        });
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function revokeAccountSessions(string $targetAccountId, string $reason, string $requestId): array
    {
        try {
            $rows = DB::select(
                'SELECT * FROM iam.revoke_account_sessions(?::uuid, ?, ?::uuid)',
                [$targetAccountId, $reason, $requestId]
            );
        } catch (QueryException $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'target_not_found')) {
                throw ProblemException::notFound('Akun sasaran tidak ditemukan dalam cakupan administrasi Anda.');
            }
            if (str_contains($msg, 'forbidden_mandate')) {
                throw ProblemException::forbidden('Mandat AD AKS01 diperlukan untuk mencabut sesi.');
            }
            throw $e;
        }

        $row = $rows[0];

        return [
            'id' => (string) $row->account_id,
            'state' => 'revoked',
            'revision' => (int) $row->new_epoch,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function withdrawMandate(
        string $targetMandateId,
        int $baseRevision,
        string $reason,
        string $requestId,
    ): array {
        try {
            $rows = DB::select(
                'SELECT * FROM iam.withdraw_target_mandate(?::uuid, ?, ?, ?::uuid)',
                [$targetMandateId, $baseRevision, $reason, $requestId]
            );
        } catch (QueryException $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'target_not_found')) {
                throw ProblemException::notFound('Mandat sasaran tidak ditemukan dalam cakupan wewenang Anda.');
            }
            if (str_contains($msg, 'stale_revision')) {
                throw ProblemException::conflict('STALE_REVISION', 'Revisi mandat telah berubah. Muat ulang sebelum mengirim keputusan.');
            }
            if (str_contains($msg, 'forbidden_mandate')) {
                throw ProblemException::forbidden('Mandat OW atau PK (AKS04) diperlukan untuk menarik mandat.');
            }
            throw $e;
        }

        $row = $rows[0];

        return [
            'id' => (string) $row->mandate_id,
            'state' => (string) $row->new_state,
            'revision' => (int) $row->new_revision,
        ];
    }
}
