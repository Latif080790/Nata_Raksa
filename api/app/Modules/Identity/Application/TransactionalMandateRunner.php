<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Domain\IdentityGatewayPort;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Identity\Domain\SessionContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class TransactionalMandateRunner implements IdentityGatewayPort
{
    private const UUID_REGEX = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public static function assertValidUuid(?string $value, string $label = 'ID'): string
    {
        if ($value === null || ! preg_match(self::UUID_REGEX, $value)) {
            throw ProblemException::badRequest("{$label} harus berformat UUID yang valid.");
        }

        return strtolower($value);
    }

    /**
     * Memeriksa konflik kepentingan pribadi (AKS05 / R05 / U02):
     * Satu identitas orang tidak pernah boleh mengesahkan klaim/pembayaran untuk dirinya sendiri,
     * sekalipun berganti peran pada akun yang sama.
     */
    public static function assertNoSelfBeneficiaryConflict(MandateContext $actor, string $beneficiaryPersonId): void
    {
        if (strtolower($actor->personId) === strtolower($beneficiaryPersonId)) {
            throw ProblemException::forbidden(
                'Konflik kepentingan (R05/AKS05): penerima manfaat tidak dapat mengesahkan transaksi milik sendiri.',
                'CONFLICT_OF_INTEREST'
            );
        }
    }

    public function runReadWithMandate(
        SessionContext $session,
        string $mandateId,
        array $allowedActions,
        array $candidateRoles,
        ?string $requiredSiteId,
        callable $callback,
    ): mixed {
        if (! $session->mfaVerified) {
            throw ProblemException::unauthorized('Verifikasi dua faktor belum diselesaikan.');
        }
        $mandateUuid = self::assertValidUuid($mandateId, 'X-Mandate-Id');
        $siteUuid = $requiredSiteId !== null ? self::assertValidUuid($requiredSiteId, 'site_id') : null;

        return DB::transaction(function () use ($session, $mandateUuid, $allowedActions, $candidateRoles, $siteUuid, $callback) {
            $mandate = $this->activateAndVerifyMandate(
                $session->personId,
                $mandateUuid,
                $allowedActions,
                $candidateRoles,
                $siteUuid
            );

            return $callback($mandate);
        });
    }

    public function runIdempotentWriteWithMandate(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $operation,
        string $canonicalPayloadJson,
        array $allowedActions,
        array $candidateRoles,
        ?string $requiredSiteId,
        callable $callback,
        ?callable $replayAuthorizationCheck = null,
    ): array {
        if (! $session->mfaVerified) {
            throw ProblemException::unauthorized('Verifikasi dua faktor belum diselesaikan.');
        }
        $mandateUuid = self::assertValidUuid($mandateId, 'X-Mandate-Id');
        $keyUuid = self::assertValidUuid($idempotencyKey, 'Idempotency-Key');
        $siteUuid = $requiredSiteId !== null ? self::assertValidUuid($requiredSiteId, 'site_id') : null;
        $payloadHash = hash('sha256', $canonicalPayloadJson);

        return DB::transaction(function () use (
            $session,
            $mandateUuid,
            $keyUuid,
            $operation,
            $payloadHash,
            $allowedActions,
            $candidateRoles,
            $siteUuid,
            $callback,
            $replayAuthorizationCheck
        ): array {
            // 1. Validasi sesi, mandat, aksi, masa berlaku, cabang, klien & lokasi SEBELUM membaca hasil lama
            $mandate = $this->activateAndVerifyMandate(
                $session->personId,
                $mandateUuid,
                $allowedActions,
                $candidateRoles,
                $siteUuid
            );

            // Kunci advisory transaksi per (client_id, operation, request_key) untuk mendeteksi dua koneksi paralel (IT07)
            $lockKey = crc32($mandate->clientId.':'.$operation.':'.$keyUuid);
            $acquired = DB::selectOne('SELECT pg_try_advisory_xact_lock(?) AS locked', [$lockKey]);
            if ($acquired === null || ! (bool) $acquired->locked) {
                throw ProblemException::conflict(
                    'DUPLICATE_IN_PROGRESS',
                    'Permintaan dengan Idempotency-Key yang sama sedang diproses.'
                );
            }

            // 2. Cek apakah kunci idempotensi sudah pernah tercatat pada klien & operasi ini
            $existing = DB::selectOne(
                'SELECT person_id, mandate_id, site_id, payload_sha256, state, target_id, response_status, response_body
                 FROM iam.idempotency_key
                 WHERE client_id = ?::uuid AND operation = ? AND request_key = ?::uuid
                 FOR UPDATE',
                [$mandate->clientId, $operation, $keyUuid]
            );

            if ($existing !== null) {
                if (
                    strtolower((string) $existing->person_id) !== strtolower($mandate->personId)
                    || strtolower((string) $existing->site_id) !== strtolower($mandate->siteId)
                    || (string) $existing->payload_sha256 !== $payloadHash
                ) {
                    throw ProblemException::conflict(
                        'KEY_REUSED',
                        'Idempotency-Key telah dipakai untuk isi atau konteks permintaan yang berbeda.'
                    );
                }

                if ((string) $existing->state !== 'completed') {
                    throw ProblemException::conflict(
                        'DUPLICATE_IN_PROGRESS',
                        'Permintaan dengan Idempotency-Key yang sama sedang diproses.'
                    );
                }

                /** @var array<string, mixed> $savedBody */
                $savedBody = json_decode((string) $existing->response_body, true, 512, JSON_THROW_ON_ERROR);
                $targetId = $existing->target_id !== null ? (string) $existing->target_id : null;

                if ($replayAuthorizationCheck !== null) {
                    $replayAuthorizationCheck($mandate, $savedBody, $targetId);
                }

                return [
                    'status' => (int) $existing->response_status,
                    'body' => $savedBody,
                ];
            }

            // 3. Daftarkan kunci in_progress, jalankan operasi modul dalam transaksi yang sama, lalu simpan hasil
            try {
                DB::insert(
                    "INSERT INTO iam.idempotency_key (
                        client_id, site_id, person_id, mandate_id, operation, request_key, payload_sha256, state
                    ) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?, 'in_progress')",
                    [
                        $mandate->clientId,
                        $mandate->siteId,
                        $mandate->personId,
                        $mandate->mandateId,
                        $operation,
                        $keyUuid,
                        $payloadHash,
                    ]
                );
            } catch (QueryException $e) {
                if ($e->getCode() === '23505') {
                    throw ProblemException::conflict(
                        'KEY_REUSED',
                        'Idempotency-Key telah digunakan pada operasi ini.'
                    );
                }
                throw $e;
            }

            $outcome = $callback($mandate);

            DB::update(
                "UPDATE iam.idempotency_key
                 SET state = 'completed',
                     target_id = ?::uuid,
                     response_status = ?,
                     response_body = ?::jsonb
                 WHERE client_id = ?::uuid AND operation = ? AND request_key = ?::uuid",
                [
                    $outcome['target_id'] ?? null,
                    $outcome['status'],
                    json_encode($outcome['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    $mandate->clientId,
                    $operation,
                    $keyUuid,
                ]
            );

            return [
                'status' => $outcome['status'],
                'body' => $outcome['body'],
            ];
        });
    }

    /**
     * @param  list<string>  $allowedActions
     * @param  list<string>  $candidateRoles
     */
    private function activateAndVerifyMandate(
        string $personId,
        string $mandateId,
        array $allowedActions,
        array $candidateRoles,
        ?string $requiredSiteId,
    ): MandateContext {
        DB::statement('SET LOCAL ROLE nr_runtime');
        DB::select(
            "SELECT set_config('nr.person', ?, true), set_config('nr.mandate', ?, true)",
            [$personId, $mandateId]
        );

        $rows = DB::select('SELECT * FROM iam.auth_list_my_mandates()');
        $matched = null;
        foreach ($rows as $row) {
            if (strtolower((string) $row->mandate_id) === $mandateId) {
                $matched = $row;
                break;
            }
        }

        if ($matched === null) {
            throw ProblemException::forbidden('Mandat tidak aktif, telah dicabut, kedaluwarsa, atau bukan milik akun ini.');
        }

        $roleCode = (string) $matched->role_code;
        $action = (string) $matched->action;
        $siteId = strtolower((string) $matched->site_id);

        if ($candidateRoles !== [] && ! in_array($roleCode, $candidateRoles, true)) {
            throw ProblemException::forbidden('Peran pada mandat ini tidak diizinkan untuk operasi tersebut.');
        }

        if ($allowedActions !== [] && ! in_array($action, $allowedActions, true)) {
            throw ProblemException::forbidden('Tindakan pada mandat ini tidak sesuai dengan operasi yang diminta.');
        }

        if ($requiredSiteId !== null && $siteId !== $requiredSiteId) {
            throw ProblemException::forbidden('Lokasi (site_id) berada di luar cakupan mandat yang dipilih.');
        }

        return new MandateContext(
            mandateId: (string) $matched->mandate_id,
            personId: $personId,
            roleCode: $roleCode,
            action: $action,
            siteId: $siteId,
            clientId: strtolower((string) $matched->client_id),
            branchId: strtolower((string) $matched->branch_id),
            expiresAt: CarbonImmutable::parse((string) $matched->expires_at)->toIso8601String(),
        );
    }
}
