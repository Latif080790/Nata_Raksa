<?php

declare(strict_types=1);

namespace App\Modules\Clients\Infrastructure;

use App\Modules\Clients\Domain\ClientVersionRules;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PgClientRepository
{
    /**
     * @return array{rows: list<array<string, mixed>>, has_more: bool}
     */
    public function querySites(?string $afterCreatedAt, ?string $afterId, int $limit): array
    {
        $sql = 'SELECT id, name, zone, timezone, locale, revision, created_at
                FROM nr.site';
        $bindings = [];

        if ($afterCreatedAt !== null && $afterId !== null) {
            $sql .= ' WHERE (created_at < ?::timestamptz OR (created_at = ?::timestamptz AND id < ?::uuid))';
            $bindings[] = $afterCreatedAt;
            $bindings[] = $afterCreatedAt;
            $bindings[] = $afterId;
        }

        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT ?';
        $bindings[] = $limit + 1;

        $raw = DB::select($sql, $bindings);
        $hasMore = count($raw) > $limit;
        if ($hasMore) {
            array_pop($raw);
        }

        $rows = [];
        foreach ($raw as $row) {
            $rows[] = [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'zone' => (string) ($row->zone ?: 'DEFAULT'),
                'timezone' => (string) $row->timezone,
                'locale' => ClientVersionRules::normalizeUiLocale((string) $row->locale),
                'revision' => (int) $row->revision,
                '_cursor_ts' => CarbonImmutable::parse((string) $row->created_at)->toIso8601String(),
            ];
        }

        return [
            'rows' => $rows,
            'has_more' => $hasMore,
        ];
    }

    /**
     * @param  array{channel: string, value: string}  $contact
     * @return array<string, mixed>
     */
    public function createSite(
        MandateContext $mandate,
        string $requestId,
        string $clientId,
        string $branchId,
        string $name,
        string $code,
        string $address,
        string $zone,
        string $timezone,
        string $locale,
        array $contact,
        string $accessHours,
    ): array {
        $siteId = (string) Str::uuid();
        $contactJson = json_encode($contact, JSON_THROW_ON_ERROR);

        try {
            DB::insert(
                "INSERT INTO nr.site (
                    id, client_id, branch_id, code, name, address, zone, access_hours,
                    timezone, locale, state, revision, contact_channel, contact_enc
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?::jsonb,
                    ?, ?, 'draft', 1, ?, convert_to(?, 'UTF8')
                )",
                [
                    $siteId,
                    $clientId,
                    $branchId,
                    $code,
                    $name,
                    $address,
                    $zone,
                    json_encode(['schedule' => $accessHours], JSON_THROW_ON_ERROR),
                    $timezone,
                    $locale,
                    $contact['channel'],
                    $contactJson,
                ]
            );

            DB::insert(
                "INSERT INTO iam.audit (
                    client_id, site_id, actor, person_id, role_code, action, object_type, object_id,
                    revision, old_value, new_value, reason, request_id
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'KLI01', 'site', ?::uuid,
                    1, NULL, ?::jsonb, 'create_site', ?::uuid
                )",
                [
                    $mandate->clientId,
                    $mandate->siteId,
                    $mandate->mandateId,
                    $mandate->personId,
                    $mandate->roleCode,
                    $siteId,
                    json_encode(['code' => $code, 'state' => 'draft', 'zone' => $zone], JSON_THROW_ON_ERROR),
                    $requestId,
                ]
            );
        } catch (QueryException $e) {
            if ($e->getCode() === '23505') {
                throw ProblemException::conflict('SITE_CODE_EXISTS', 'Kode outlet sudah terdaftar pada klien ini.');
            }
            if ($e->getCode() === '42501') {
                throw ProblemException::forbidden('Cakupan klien atau cabang berada di luar mandat OP.');
            }
            throw $e;
        }

        return [
            'id' => $siteId,
            'name' => $name,
            'zone' => $zone,
            'timezone' => $timezone,
            'locale' => ClientVersionRules::normalizeUiLocale($locale),
            'revision' => 1,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function verifySite(
        MandateContext $mandate,
        string $requestId,
        string $siteId,
        string $proofId,
    ): array {
        $site = DB::selectOne(
            'SELECT id, client_id, state, revision FROM nr.site WHERE id = ?::uuid FOR UPDATE',
            [$siteId]
        );
        if ($site === null) {
            throw ProblemException::notFound('Outlet tidak ditemukan dalam cakupan cabang/klien Anda.');
        }

        $oldRevision = (int) $site->revision;
        $newRevision = $oldRevision + 1;

        DB::update(
            "UPDATE nr.site
             SET state = 'verified',
                 revision = ?,
                 verified_by = ?::uuid,
                 verified_proof_id = ?::uuid,
                 verified_at = clock_timestamp()
             WHERE id = ?::uuid",
            [$newRevision, $mandate->personId, $proofId, $siteId]
        );

        DB::insert(
            "INSERT INTO iam.audit (
                client_id, site_id, actor, person_id, role_code, action, object_type, object_id,
                revision, old_value, new_value, reason, request_id
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'KLI01', 'site', ?::uuid,
                ?, ?::jsonb, ?::jsonb, 'verify_site', ?::uuid
            )",
            [
                $mandate->clientId,
                $mandate->siteId,
                $mandate->mandateId,
                $mandate->personId,
                $mandate->roleCode,
                $siteId,
                $newRevision,
                json_encode(['state' => (string) $site->state, 'revision' => $oldRevision], JSON_THROW_ON_ERROR),
                json_encode(['state' => 'verified', 'revision' => $newRevision, 'proof_id' => $proofId], JSON_THROW_ON_ERROR),
                $requestId,
            ]
        );

        return [
            'id' => $siteId,
            'state' => 'verified',
            'revision' => $newRevision,
        ];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, has_more: bool}
     */
    public function queryContractTerms(
        string $contractId,
        ?string $afterCreatedAt,
        ?string $afterId,
        int $limit,
    ): array {
        $contract = DB::selectOne('SELECT id FROM nr.contract WHERE id = ?::uuid', [$contractId]);
        if ($contract === null) {
            throw ProblemException::notFound('Kontrak tidak ditemukan dalam cakupan klien Anda.');
        }

        $sql = 'SELECT id, row_revision, effective_from, effective_to, state, created_at
                FROM nr.terms
                WHERE contract_id = ?::uuid';
        $bindings = [$contractId];

        if ($afterCreatedAt !== null && $afterId !== null) {
            $sql .= ' AND (created_at < ?::timestamptz OR (created_at = ?::timestamptz AND id < ?::uuid))';
            $bindings[] = $afterCreatedAt;
            $bindings[] = $afterCreatedAt;
            $bindings[] = $afterId;
        }

        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT ?';
        $bindings[] = $limit + 1;

        $raw = DB::select($sql, $bindings);
        $hasMore = count($raw) > $limit;
        if ($hasMore) {
            array_pop($raw);
        }

        $rows = [];
        foreach ($raw as $row) {
            $item = [
                'id' => (string) $row->id,
                'revision' => (int) $row->row_revision,
                'starts_on' => (string) $row->effective_from,
                'state' => (string) $row->state,
                '_cursor_ts' => CarbonImmutable::parse((string) $row->created_at)->toIso8601String(),
            ];
            if ($row->effective_to !== null) {
                $item['ends_on'] = (string) $row->effective_to;
            }
            $rows[] = $item;
        }

        return [
            'rows' => $rows,
            'has_more' => $hasMore,
        ];
    }

    /**
     * @param  list<string>  $siteIds
     * @param  list<array{field: string, value: string, unit?: string}>  $parameters
     * @return array<string, mixed>
     */
    public function createContractTerms(
        MandateContext $mandate,
        string $requestId,
        string $contractId,
        string $startsOn,
        ?string $endsOn,
        array $siteIds,
        int $feeIdr,
        string $documentId,
        array $parameters,
    ): array {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['terms:'.$contractId]);
        $contract = DB::selectOne(
            'SELECT id, client_id FROM nr.contract WHERE id = ?::uuid',
            [$contractId]
        );
        if ($contract === null) {
            throw ProblemException::notFound('Kontrak tidak ditemukan pada klien mandat ini.');
        }
        $clientId = (string) $contract->client_id;

        foreach ($siteIds as $siteId) {
            $found = DB::selectOne(
                'SELECT 1 AS ok FROM nr.site WHERE id = ?::uuid AND client_id = ?::uuid',
                [$siteId, $clientId]
            );
            if ($found === null) {
                throw ProblemException::forbidden(
                    'Salah satu site_id dalam versi kontrak tidak terdaftar pada klien ini.',
                    'SITE_NOT_IN_CLIENT'
                );
            }
        }

        $nextVersionRow = DB::selectOne(
            'SELECT COALESCE(MAX(revision), 0) + 1 AS next_ver FROM nr.terms WHERE contract_id = ?::uuid',
            [$contractId]
        );
        $versionNumber = (int) ($nextVersionRow->next_ver ?? 1);
        $termsId = (string) Str::uuid();

        $tariffJson = json_encode([
            'fee_idr' => $feeIdr,
            'parameters' => $parameters,
            'version_number' => $versionNumber,
        ], JSON_THROW_ON_ERROR);

        DB::insert(
            "INSERT INTO nr.terms (
                id, client_id, contract_id, revision, row_revision, effective_from, effective_to,
                tariff, state, document_id
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?, 1, ?::date, ?::date,
                ?::jsonb, 'draft', ?::uuid
            )",
            [
                $termsId,
                $clientId,
                $contractId,
                $versionNumber,
                $startsOn,
                $endsOn,
                $tariffJson,
                $documentId,
            ]
        );

        foreach ($siteIds as $siteId) {
            DB::insert(
                "INSERT INTO nr.coverage (
                    client_id, site_id, terms_id, contract_id, state, revision
                ) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, 'pending', 1)",
                [$clientId, $siteId, $termsId, $contractId]
            );
        }

        DB::insert(
            "INSERT INTO iam.audit (
                client_id, site_id, actor, person_id, role_code, action, object_type, object_id,
                revision, old_value, new_value, reason, request_id
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'KLI02', 'terms', ?::uuid,
                1, NULL, ?::jsonb, 'create_contract_terms', ?::uuid
            )",
            [
                $mandate->clientId,
                $mandate->siteId,
                $mandate->mandateId,
                $mandate->personId,
                $mandate->roleCode,
                $termsId,
                json_encode([
                    'contract_id' => $contractId,
                    'version' => $versionNumber,
                    'sites_count' => count($siteIds),
                    'fee_idr' => $feeIdr,
                ], JSON_THROW_ON_ERROR),
                $requestId,
            ]
        );

        $result = [
            'id' => $termsId,
            'revision' => 1,
            'starts_on' => $startsOn,
            'state' => 'draft',
        ];
        if ($endsOn !== null) {
            $result['ends_on'] = $endsOn;
        }

        return $result;
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function signTerms(
        MandateContext $mandate,
        string $requestId,
        string $termsId,
        int $baseRevision,
        string $decision,
        string $proofId,
    ): array {
        $terms = DB::selectOne(
            'SELECT id, client_id, row_revision, state, ow_signed_by, pk_signed_by
             FROM nr.terms
             WHERE id = ?::uuid
             FOR UPDATE',
            [$termsId]
        );
        if ($terms === null) {
            throw ProblemException::notFound('Versi kontrak tidak ditemukan dalam cakupan klien Anda.');
        }

        $currentRev = (int) $terms->row_revision;
        if ($currentRev !== $baseRevision) {
            throw ProblemException::conflict(
                'STALE_REVISION',
                'Revisi versi kontrak telah berubah. Muat ulang sebelum menandatangani.',
                $currentRev
            );
        }

        $currentState = (string) $terms->state;
        if (in_array($currentState, ['rejected', 'superseded'], true)) {
            throw ProblemException::conflict(
                'INVALID_TERMS_STATE',
                "Versi kontrak berstatus '{$currentState}' tidak dapat ditandatangani."
            );
        }

        $newRevision = $currentRev + 1;
        $owSignedBy = $terms->ow_signed_by !== null ? (string) $terms->ow_signed_by : null;
        $pkSignedBy = $terms->pk_signed_by !== null ? (string) $terms->pk_signed_by : null;

        if ($decision === 'reject') {
            $newState = 'rejected';
            DB::update(
                'UPDATE nr.terms SET state = ?, row_revision = ? WHERE id = ?::uuid',
                [$newState, $newRevision, $termsId]
            );
        } else {
            if ($mandate->roleCode === 'OW') {
                if ($pkSignedBy !== null && strtolower($pkSignedBy) === strtolower($mandate->personId)) {
                    throw ProblemException::forbidden(
                        'Satu identitas orang tidak dapat menandatangani kontrak sekaligus sebagai OW dan PK.',
                        'CONFLICT_OF_INTEREST'
                    );
                }
                $owSignedBy = $mandate->personId;
                $newState = ClientVersionRules::resolveDualSignatureState($owSignedBy, $pkSignedBy);
                DB::update(
                    'UPDATE nr.terms
                     SET ow_signed_by = ?::uuid,
                         ow_proof_id = ?::uuid,
                         ow_signed_at = clock_timestamp(),
                         signed_ref = COALESCE(signed_ref, ?),
                         state = ?,
                         row_revision = ?
                     WHERE id = ?::uuid',
                    [$mandate->personId, $proofId, $proofId, $newState, $newRevision, $termsId]
                );
            } else {
                if ($owSignedBy !== null && strtolower($owSignedBy) === strtolower($mandate->personId)) {
                    throw ProblemException::forbidden(
                        'Satu identitas orang tidak dapat menandatangani kontrak sekaligus sebagai OW dan PK.',
                        'CONFLICT_OF_INTEREST'
                    );
                }
                $pkSignedBy = $mandate->personId;
                $newState = ClientVersionRules::resolveDualSignatureState($owSignedBy, $pkSignedBy);
                DB::update(
                    'UPDATE nr.terms
                     SET pk_signed_by = ?::uuid,
                         pk_proof_id = ?::uuid,
                         pk_signed_at = clock_timestamp(),
                         signed_ref = ?,
                         state = ?,
                         row_revision = ?
                     WHERE id = ?::uuid',
                    [$mandate->personId, $proofId, $proofId, $newState, $newRevision, $termsId]
                );
            }
        }

        DB::insert(
            "INSERT INTO iam.audit (
                client_id, site_id, actor, person_id, role_code, action, object_type, object_id,
                revision, old_value, new_value, reason, request_id
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'KLI02', 'terms', ?::uuid,
                ?, ?::jsonb, ?::jsonb, ?, ?::uuid
            )",
            [
                $mandate->clientId,
                $mandate->siteId,
                $mandate->mandateId,
                $mandate->personId,
                $mandate->roleCode,
                $termsId,
                $newRevision,
                json_encode(['state' => $currentState, 'revision' => $currentRev], JSON_THROW_ON_ERROR),
                json_encode(['state' => $newState, 'revision' => $newRevision, 'decision' => $decision], JSON_THROW_ON_ERROR),
                "sign_terms:{$decision}",
                $requestId,
            ]
        );

        return [
            'id' => $termsId,
            'state' => $newState,
            'revision' => $newRevision,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function createOrder(
        MandateContext $mandate,
        string $requestId,
        string $siteId,
        string $scope,
        string $acceptedOfferId,
        string $paymentMethod,
    ): array {
        $orderId = (string) Str::uuid();
        $now = CarbonImmutable::now('UTC');
        $number = 'NR-ORD-'.$now->format('Y').'-'.strtoupper(substr(str_replace('-', '', $orderId), 0, 8));

        DB::insert(
            "INSERT INTO nr.service_order (
                id, client_id, site_id, number, scope, accepted_offer_ref, payment_method, state, revision
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, 'pending_acceptance', 1
            )",
            [
                $orderId,
                $mandate->clientId,
                $siteId,
                $number,
                $scope,
                $acceptedOfferId,
                $paymentMethod,
            ]
        );

        DB::insert(
            "INSERT INTO iam.audit (
                client_id, site_id, actor, person_id, role_code, action, object_type, object_id,
                revision, old_value, new_value, reason, request_id
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'KLI03', 'service_order', ?::uuid,
                1, NULL, ?::jsonb, 'create_incidental_order', ?::uuid
            )",
            [
                $mandate->clientId,
                $siteId,
                $mandate->mandateId,
                $mandate->personId,
                $mandate->roleCode,
                $orderId,
                json_encode([
                    'number' => $number,
                    'payment_method' => $paymentMethod,
                    'state' => 'pending_acceptance',
                ], JSON_THROW_ON_ERROR),
                $requestId,
            ]
        );

        return [
            'id' => $orderId,
            'state' => 'pending_acceptance',
            'revision' => 1,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int, site_id: string}
     */
    public function lockOrderForAcceptance(string $orderId): array
    {
        $row = DB::selectOne(
            'SELECT id, site_id, state, revision FROM nr.service_order WHERE id = ?::uuid FOR UPDATE',
            [$orderId]
        );
        if ($row === null) {
            throw ProblemException::notFound('Pesanan insidental tidak ditemukan dalam cakupan outlet Anda.');
        }

        return [
            'id' => (string) $row->id,
            'site_id' => (string) $row->site_id,
            'state' => (string) $row->state,
            'revision' => (int) $row->revision,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function acceptOrder(
        MandateContext $mandate,
        string $requestId,
        string $orderId,
        int $baseRevision,
        string $proofId,
    ): array {
        $locked = $this->lockOrderForAcceptance($orderId);
        if ($locked['revision'] !== $baseRevision) {
            throw ProblemException::conflict(
                'STALE_REVISION',
                'Revisi pesanan insidental telah berubah.',
                $locked['revision']
            );
        }
        if ($locked['state'] !== 'pending_acceptance') {
            throw ProblemException::conflict(
                'INVALID_ORDER_STATE',
                "Pesanan berstatus '{$locked['state']}' tidak dapat diterima ulang."
            );
        }

        $newRevision = $locked['revision'] + 1;
        DB::update(
            "UPDATE nr.service_order
             SET state = 'accepted',
                 revision = ?,
                 accepted_by = ?::uuid,
                 accepted_proof_id = ?::uuid,
                 accepted_at = clock_timestamp()
             WHERE id = ?::uuid",
            [$newRevision, $mandate->mandateId, $proofId, $orderId]
        );

        DB::insert(
            "INSERT INTO iam.audit (
                client_id, site_id, actor, person_id, role_code, action, object_type, object_id,
                revision, old_value, new_value, reason, request_id
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'KLI03', 'service_order', ?::uuid,
                ?, ?::jsonb, ?::jsonb, 'accept_incidental_order', ?::uuid
            )",
            [
                $mandate->clientId,
                $mandate->siteId,
                $mandate->mandateId,
                $mandate->personId,
                $mandate->roleCode,
                $orderId,
                $newRevision,
                json_encode(['state' => $locked['state'], 'revision' => $locked['revision']], JSON_THROW_ON_ERROR),
                json_encode(['state' => 'accepted', 'revision' => $newRevision, 'proof_id' => $proofId], JSON_THROW_ON_ERROR),
                $requestId,
            ]
        );

        return [
            'id' => $orderId,
            'state' => 'accepted',
            'revision' => $newRevision,
        ];
    }
}
