<?php

declare(strict_types=1);

namespace App\Modules\Assets\Infrastructure;

use App\Modules\Assets\Domain\CoverageActivationPolicy;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PgAssetRepository
{
    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function createSurvey(
        MandateContext $mandate,
        string $requestId,
        string $siteId,
        ?string $coverageId,
        string $surveyedAt,
    ): array {
        if ($coverageId !== null) {
            $cov = DB::selectOne(
                'SELECT id FROM nr.coverage WHERE id = ?::uuid AND client_id = ?::uuid AND site_id = ?::uuid',
                [$coverageId, $mandate->clientId, $siteId]
            );
            if ($cov === null) {
                throw ProblemException::notFound('Cakupan kontrak tidak ditemukan pada outlet ini.');
            }
        }

        $surveyId = (string) Str::uuid();
        $ts = CarbonImmutable::parse($surveyedAt)->utc()->toIso8601String();

        DB::insert(
            "INSERT INTO assets.survey (
                id, client_id, site_id, coverage_id, surveyor, surveyed_at, state, revision
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::timestamptz, 'draft', 1
            )",
            [$surveyId, $mandate->clientId, $siteId, $coverageId, $mandate->personId, $ts]
        );

        $this->writeAudit($mandate, $siteId, 'AUD01', 'survey', $surveyId, 1, null, [
            'state' => 'draft',
            'coverage_id' => $coverageId,
            'surveyed_at' => $ts,
        ], 'create_survey', $requestId);

        return [
            'id' => $surveyId,
            'state' => 'draft',
            'revision' => 1,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function addFinding(
        MandateContext $mandate,
        string $requestId,
        string $surveyId,
        ?string $assetId,
        string $discipline,
        string $point,
        string $severity,
        ?string $readingRaw,
        ?string $unit,
        string $photoId,
        string $remarks,
    ): array {
        $survey = DB::selectOne(
            'SELECT id, site_id, state FROM assets.survey WHERE id = ?::uuid FOR UPDATE',
            [$surveyId]
        );
        if ($survey === null) {
            throw ProblemException::notFound('Survei audit tidak ditemukan pada cakupan outlet Anda.');
        }
        if ((string) $survey->state !== 'draft') {
            throw ProblemException::conflict(
                'SURVEY_ALREADY_RELEASED',
                'Survei yang telah dirilis tidak dapat ditambahi temuan baru.'
            );
        }

        if ($assetId !== null) {
            $asset = DB::selectOne(
                'SELECT id FROM assets.asset WHERE id = ?::uuid AND site_id = ?::uuid',
                [$assetId, (string) $survey->site_id]
            );
            if ($asset === null) {
                throw ProblemException::notFound('Aset tidak ditemukan pada outlet survei ini.');
            }
        }

        $numericReading = null;
        if ($readingRaw !== null && is_numeric($readingRaw)) {
            $numericReading = number_format((float) $readingRaw, 5, '.', '');
        }

        $findingId = (string) Str::uuid();
        $resolvedAt = $severity === 'green' ? CarbonImmutable::now('UTC')->toIso8601String() : null;
        $findingState = match ($severity) {
            'red' => 'open_red',
            'yellow' => 'open_yellow',
            default => 'normal',
        };

        DB::insert(
            'INSERT INTO assets.finding (
                id, client_id, site_id, survey_id, asset_id, discipline, point, severity,
                reading, reading_text, unit, photo_id, remarks, resolved_at, revision
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?,
                ?::numeric, ?, ?, ?::uuid, ?, ?::timestamptz, 1
            )',
            [
                $findingId,
                $mandate->clientId,
                (string) $survey->site_id,
                $surveyId,
                $assetId,
                $discipline,
                $point,
                $severity,
                $numericReading,
                $readingRaw,
                $unit,
                $photoId,
                $remarks,
                $resolvedAt,
            ]
        );

        $this->writeAudit($mandate, (string) $survey->site_id, 'AUD01', 'finding', $findingId, 1, null, [
            'survey_id' => $surveyId,
            'discipline' => $discipline,
            'point' => $point,
            'severity' => $severity,
        ], 'add_survey_finding', $requestId);

        return [
            'id' => $findingId,
            'state' => $findingState,
            'revision' => 1,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function releaseSurvey(
        MandateContext $mandate,
        string $requestId,
        string $surveyId,
        int $baseRevision,
        string $fileId,
    ): array {
        $survey = DB::selectOne(
            'SELECT id, site_id, surveyor, state, revision FROM assets.survey WHERE id = ?::uuid FOR UPDATE',
            [$surveyId]
        );
        if ($survey === null) {
            throw ProblemException::notFound('Survei audit tidak ditemukan dalam cakupan outlet Anda.');
        }

        CoverageActivationPolicy::assertIndependentReviewer(
            $mandate->personId,
            (string) $survey->surveyor,
            'AUD02 rilis survei'
        );

        $currentRev = (int) $survey->revision;
        if ($currentRev !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi survei telah berubah.', $currentRev);
        }
        if ((string) $survey->state !== 'draft') {
            throw ProblemException::conflict('SURVEY_ALREADY_RELEASED', 'Survei sudah pernah dirilis.');
        }

        $findingCountRow = DB::selectOne(
            'SELECT count(*)::int AS cnt FROM assets.finding WHERE survey_id = ?::uuid',
            [$surveyId]
        );
        if ((int) ($findingCountRow->cnt ?? 0) < 1) {
            throw ProblemException::conflict(
                'SURVEY_EMPTY_FINDINGS',
                'Survei tidak dapat dirilis tanpa minimal satu catatan pengukuran atau temuan.'
            );
        }

        $newRevision = $currentRev + 1;
        DB::update(
            "UPDATE assets.survey
             SET state = 'released',
                 revision = ?,
                 released_by = ?::uuid,
                 release_file_id = ?::uuid,
                 released_at = clock_timestamp()
             WHERE id = ?::uuid",
            [$newRevision, $mandate->mandateId, $fileId, $surveyId]
        );

        DB::update(
            'UPDATE assets.finding SET qc_by = ?::uuid WHERE survey_id = ?::uuid AND qc_by IS NULL',
            [$mandate->mandateId, $surveyId]
        );

        $this->writeAudit($mandate, (string) $survey->site_id, 'AUD02', 'survey', $surveyId, $newRevision, [
            'state' => 'draft',
            'revision' => $currentRev,
        ], [
            'state' => 'released',
            'revision' => $newRevision,
            'file_id' => $fileId,
        ], 'release_survey', $requestId);

        return [
            'id' => $surveyId,
            'state' => 'released',
            'revision' => $newRevision,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function createRetest(
        MandateContext $mandate,
        string $requestId,
        string $findingId,
        string $proofId,
        string $result,
    ): array {
        $finding = DB::selectOne(
            'SELECT id, site_id, photo_id, severity, resolved_at FROM assets.finding WHERE id = ?::uuid FOR UPDATE',
            [$findingId]
        );
        if ($finding === null) {
            throw ProblemException::notFound('Temuan audit tidak ditemukan dalam cakupan outlet Anda.');
        }

        if ($finding->photo_id !== null && strtolower((string) $finding->photo_id) === strtolower($proofId)) {
            throw ProblemException::conflict(
                'INITIAL_PROOF_REUSE_FORBIDDEN',
                'Uji ulang wajib melampirkan bukti baru dan tidak boleh memakai ulang bukti uji pertama.'
            );
        }

        $retestId = (string) Str::uuid();
        DB::insert(
            "INSERT INTO assets.retest (
                id, client_id, site_id, finding_id, tester_person_id, proof_id, result, state, revision
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'pending_inspection', 1
            )",
            [
                $retestId,
                $mandate->clientId,
                (string) $finding->site_id,
                $findingId,
                $mandate->personId,
                $proofId,
                $result,
            ]
        );

        $this->writeAudit($mandate, (string) $finding->site_id, 'AUD03', 'retest', $retestId, 1, null, [
            'finding_id' => $findingId,
            'proof_id' => $proofId,
            'state' => 'pending_inspection',
        ], 'submit_finding_retest', $requestId);

        return [
            'id' => $retestId,
            'state' => 'pending_inspection',
            'revision' => 1,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function inspectRetest(
        MandateContext $mandate,
        string $requestId,
        string $retestId,
        bool $passed,
        string $reason,
    ): array {
        $retest = DB::selectOne(
            'SELECT id, site_id, finding_id, tester_person_id, state, revision
             FROM assets.retest
             WHERE id = ?::uuid
             FOR UPDATE',
            [$retestId]
        );
        if ($retest === null) {
            throw ProblemException::notFound('Catatan uji ulang tidak ditemukan dalam cakupan outlet Anda.');
        }

        CoverageActivationPolicy::assertIndependentReviewer(
            $mandate->personId,
            (string) $retest->tester_person_id,
            'AUD03 inspeksi uji ulang'
        );

        if ((string) $retest->state !== 'pending_inspection') {
            throw ProblemException::conflict(
                'RETEST_ALREADY_DECIDED',
                "Uji ulang ini sudah diputuskan dengan status '{$retest->state}'."
            );
        }

        $newState = $passed ? 'passed' : 'failed';
        $newRevision = ((int) $retest->revision) + 1;

        DB::update(
            'UPDATE assets.retest
             SET state = ?,
                 revision = ?,
                 inspected_by = ?::uuid,
                 decision_reason = ?,
                 inspected_at = clock_timestamp()
             WHERE id = ?::uuid',
            [$newState, $newRevision, $mandate->mandateId, $reason, $retestId]
        );

        if ($passed) {
            // Menyelesaikan temuan tanpa menimpa photo_id atau remarks awal
            DB::update(
                'UPDATE assets.finding
                 SET resolved_at = COALESCE(resolved_at, clock_timestamp()),
                     qc_by = ?::uuid,
                     revision = revision + 1
                 WHERE id = ?::uuid',
                [$mandate->mandateId, (string) $retest->finding_id]
            );
        }

        $this->writeAudit($mandate, (string) $retest->site_id, 'AUD03', 'retest', $retestId, $newRevision, [
            'state' => 'pending_inspection',
        ], [
            'state' => $newState,
            'passed' => $passed,
            'finding_id' => (string) $retest->finding_id,
        ], $reason, $requestId);

        return [
            'id' => $retestId,
            'state' => $newState,
            'revision' => $newRevision,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function createHandover(
        MandateContext $mandate,
        string $requestId,
        string $coverageId,
        string $surveyId,
        string $fileId,
        string $effectiveDate,
    ): array {
        $cov = DB::selectOne(
            'SELECT id, site_id FROM nr.coverage WHERE id = ?::uuid AND site_id = ?::uuid',
            [$coverageId, $mandate->siteId]
        );
        if ($cov === null) {
            throw ProblemException::notFound('Cakupan kontrak tidak ditemukan pada outlet mandat ini.');
        }

        $survey = DB::selectOne(
            'SELECT id, site_id, state FROM assets.survey WHERE id = ?::uuid AND site_id = ?::uuid',
            [$surveyId, $mandate->siteId]
        );
        if ($survey === null) {
            throw ProblemException::notFound('Survei audit tidak ditemukan pada outlet ini.');
        }
        if ((string) $survey->state !== 'released') {
            throw ProblemException::conflict('SURVEY_NOT_RELEASED', 'BAST hanya dapat dibuat dari survei yang telah dirilis oleh PIC.');
        }

        $redRow = DB::selectOne(
            "SELECT count(*)::int AS cnt
             FROM assets.finding
             WHERE survey_id = ?::uuid AND severity = 'red' AND resolved_at IS NULL",
            [$surveyId]
        );
        if ((int) ($redRow->cnt ?? 0) > 0) {
            throw ProblemException::conflict(
                'RED_FINDINGS_UNRESOLVED',
                'BAST kondisi normal ditolak karena masih ada temuan merah yang belum diselesaikan.'
            );
        }

        $handoverId = (string) Str::uuid();
        DB::insert(
            "INSERT INTO assets.handover (
                id, client_id, site_id, coverage_id, survey_id, signed_by, file_id, effective_date, state, revision
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::date, 'draft', 1
            )",
            [
                $handoverId,
                $mandate->clientId,
                $mandate->siteId,
                $coverageId,
                $surveyId,
                $mandate->mandateId,
                $fileId,
                $effectiveDate,
            ]
        );

        $this->writeAudit($mandate, $mandate->siteId, 'AUD04', 'handover', $handoverId, 1, null, [
            'coverage_id' => $coverageId,
            'survey_id' => $surveyId,
            'effective_date' => $effectiveDate,
            'state' => 'draft',
        ], 'create_handover_bast', $requestId);

        return [
            'id' => $handoverId,
            'state' => 'draft',
            'revision' => 1,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function signHandover(
        MandateContext $mandate,
        string $requestId,
        string $handoverId,
        int $baseRevision,
        string $proofId,
    ): array {
        $h = DB::selectOne(
            'SELECT id, site_id, state, revision, tp_signed_by, pk_signed_by, withdrawn_at
             FROM assets.handover
             WHERE id = ?::uuid
             FOR UPDATE',
            [$handoverId]
        );
        if ($h === null) {
            throw ProblemException::notFound('Dokumen BAST tidak ditemukan dalam cakupan outlet Anda.');
        }
        if ($h->withdrawn_at !== null || (string) $h->state === 'withdrawn') {
            throw ProblemException::conflict('HANDOVER_WITHDRAWN', 'Dokumen BAST telah ditarik.');
        }

        $currentRev = (int) $h->revision;
        if ($currentRev !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi BAST telah berubah.', $currentRev);
        }

        $tpSignedBy = $h->tp_signed_by !== null ? (string) $h->tp_signed_by : null;
        $pkSignedBy = $h->pk_signed_by !== null ? (string) $h->pk_signed_by : null;
        $newRevision = $currentRev + 1;

        if ($mandate->roleCode === 'TP') {
            if ($pkSignedBy !== null && strtolower($pkSignedBy) === strtolower($mandate->personId)) {
                throw ProblemException::forbidden(
                    'Identitas orang yang sama tidak boleh menandatangani BAST sebagai TP dan PK sekaligus.',
                    'CONFLICT_OF_INTEREST'
                );
            }
            $tpSignedBy = $mandate->personId;
            $newState = ($tpSignedBy !== null && $pkSignedBy !== null) ? 'signed' : 'partially_signed';
            DB::update(
                'UPDATE assets.handover
                 SET tp_signed_by = ?::uuid,
                     tp_proof_id = ?::uuid,
                     tp_signed_at = clock_timestamp(),
                     state = ?,
                     revision = ?
                 WHERE id = ?::uuid',
                [$mandate->personId, $proofId, $newState, $newRevision, $handoverId]
            );
        } else {
            if ($tpSignedBy !== null && strtolower($tpSignedBy) === strtolower($mandate->personId)) {
                throw ProblemException::forbidden(
                    'Identitas orang yang sama tidak boleh menandatangani BAST sebagai TP dan PK sekaligus.',
                    'CONFLICT_OF_INTEREST'
                );
            }
            $pkSignedBy = $mandate->personId;
            $newState = ($tpSignedBy !== null && $pkSignedBy !== null) ? 'signed' : 'partially_signed';
            DB::update(
                'UPDATE assets.handover
                 SET pk_signed_by = ?::uuid,
                     pk_proof_id = ?::uuid,
                     pk_signed_at = clock_timestamp(),
                     state = ?,
                     revision = ?
                 WHERE id = ?::uuid',
                [$mandate->personId, $proofId, $newState, $newRevision, $handoverId]
            );
        }

        $this->writeAudit($mandate, (string) $h->site_id, 'AUD04', 'handover', $handoverId, $newRevision, [
            'state' => (string) $h->state,
            'revision' => $currentRev,
        ], [
            'state' => $newState,
            'revision' => $newRevision,
            'proof_id' => $proofId,
        ], 'sign_handover_bast', $requestId);

        return [
            'id' => $handoverId,
            'state' => $newState,
            'revision' => $newRevision,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function startCoverage(
        MandateContext $mandate,
        string $requestId,
        string $coverageId,
        string $handoverId,
        string $settingId,
    ): array {
        $cov = DB::selectOne(
            'SELECT c.id, c.site_id, c.terms_id, c.state, c.revision, t.state AS terms_state
             FROM nr.coverage c
             JOIN nr.terms t ON t.id = c.terms_id AND t.client_id = c.client_id
             WHERE c.id = ?::uuid
             FOR UPDATE OF c',
            [$coverageId]
        );
        if ($cov === null) {
            throw ProblemException::notFound('Cakupan outlet tidak ditemukan dalam mandat Anda.');
        }

        if ((string) $cov->terms_state !== 'active') {
            throw ProblemException::conflict(
                'TERMS_NOT_ACTIVE',
                'Versi kontrak induk belum aktif (memerlukan tanda tangan OW dan PK).'
            );
        }

        $handover = DB::selectOne(
            'SELECT id, coverage_id, survey_id, state, withdrawn_at
             FROM assets.handover
             WHERE id = ?::uuid AND coverage_id = ?::uuid',
            [$handoverId, $coverageId]
        );
        if ($handover === null || $handover->withdrawn_at !== null) {
            throw ProblemException::notFound('BAST tidak ditemukan untuk cakupan outlet ini.');
        }
        if ((string) $handover->state !== 'signed') {
            throw ProblemException::conflict(
                'HANDOVER_NOT_SIGNED',
                'Aktivasi retainer ditolak karena BAST belum ditandatangani lengkap oleh TP dan PK.'
            );
        }

        $setting = DB::selectOne(
            "SELECT s.id, s.value_json, p.code AS param_code
             FROM nr.setting s
             JOIN iam.parameter p ON p.id = s.parameter_id
             WHERE s.id = ?::uuid
               AND s.withdrawn_at IS NULL
               AND s.effective_from <= clock_timestamp()",
            [$settingId]
        );

        $activationMode = null;
        if ($setting !== null && (string) $setting->param_code === 'K05') {
            /** @var array<string, mixed>|null $decoded */
            $decoded = json_decode((string) $setting->value_json, true);
            if (is_array($decoded) && isset($decoded['activation_mode']) && is_string($decoded['activation_mode'])) {
                $activationMode = $decoded['activation_mode'];
            }
        }

        $cohortRows = DB::select('SELECT * FROM assets.evaluate_cohort_readiness(?::uuid)', [$coverageId]);
        if ($cohortRows === []) {
            throw ProblemException::notFound('Cakupan tidak dapat dievaluasi.');
        }
        $cohort = $cohortRows[0];

        $mode = CoverageActivationPolicy::assertCohortCanActivate(
            activationMode: $activationMode,
            totalCoverages: (int) $cohort->total_coverages,
            readyCoverages: (int) $cohort->ready_coverages,
            targetReady: (bool) $cohort->target_ready,
            unresolvedRedOnTarget: (int) $cohort->unresolved_red_on_target,
        );

        if ((string) $cov->state === 'active') {
            return [
                'id' => $coverageId,
                'state' => 'active',
                'revision' => (int) $cov->revision,
            ];
        }

        if ($mode === 'simultaneous') {
            DB::select('SELECT assets.activate_simultaneous_cohort(?::uuid, ?::uuid)', [$coverageId, $settingId]);
            $updatedRow = DB::selectOne('SELECT revision FROM nr.coverage WHERE id = ?::uuid', [$coverageId]);
            $newRevision = (int) ($updatedRow->revision ?? (((int) $cov->revision) + 1));
        } else {
            $newRevision = ((int) $cov->revision) + 1;
            DB::update(
                "UPDATE nr.coverage
                 SET state = 'active',
                     revision = ?,
                     activated_at = clock_timestamp(),
                     activated_by = ?::uuid,
                     activation_setting_id = ?::uuid,
                     activation_handover_id = ?::uuid
                 WHERE id = ?::uuid",
                [$newRevision, $mandate->mandateId, $settingId, $handoverId, $coverageId]
            );
        }

        $this->writeAudit($mandate, (string) $cov->site_id, 'AUD05', 'coverage', $coverageId, $newRevision, [
            'state' => (string) $cov->state,
        ], [
            'state' => 'active',
            'mode' => $mode,
            'handover_id' => $handoverId,
            'setting_id' => $settingId,
        ], 'activate_retainer_coverage', $requestId);

        return [
            'id' => $coverageId,
            'state' => 'active',
            'revision' => $newRevision,
        ];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, has_more: bool}
     */
    public function queryAssets(
        string $siteId,
        ?string $afterCreatedAt,
        ?string $afterId,
        int $limit,
    ): array {
        $sql = 'SELECT id, site_id, code, kind, area, state, created_at
                FROM assets.asset
                WHERE site_id = ?::uuid';
        $bindings = [$siteId];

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
            $asset = $this->formatAssetRow($row);
            $asset['_cursor_ts'] = CarbonImmutable::parse((string) $row->created_at)->toIso8601String();
            $rows[] = $asset;
        }

        return [
            'rows' => $rows,
            'has_more' => $hasMore,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function createAsset(
        MandateContext $mandate,
        string $requestId,
        string $siteId,
        string $code,
        string $kind,
        ?string $area,
        ?string $serialNumber,
        ?string $photoId,
        ?string $replacesId,
    ): array {
        if ($replacesId !== null) {
            $oldAsset = DB::selectOne(
                'SELECT id, state FROM assets.asset WHERE id = ?::uuid AND site_id = ?::uuid FOR UPDATE',
                [$replacesId, $siteId]
            );
            if ($oldAsset === null) {
                throw ProblemException::notFound('Unit aset lama yang akan diganti tidak ditemukan pada outlet ini.');
            }
            if ((string) $oldAsset->state === 'replaced') {
                throw ProblemException::conflict(
                    'ASSET_ALREADY_REPLACED',
                    'Unit aset lama ini sudah pernah digantikan oleh unit lain.'
                );
            }
        }

        $assetId = (string) Str::uuid();
        $qrUuid = (string) Str::uuid();

        try {
            DB::insert(
                "INSERT INTO assets.asset (
                    id, client_id, site_id, code, qr, kind, area, serial_no, state, replaces, photo_id, revision
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?, ?, ?, 'active', ?::uuid, ?::uuid, 1
                )",
                [
                    $assetId,
                    $mandate->clientId,
                    $siteId,
                    $code,
                    $qrUuid,
                    $kind,
                    $area,
                    $serialNumber,
                    $replacesId,
                    $photoId,
                ]
            );

            if ($replacesId !== null) {
                DB::update(
                    "UPDATE assets.asset
                     SET state = 'replaced', revision = revision + 1
                     WHERE id = ?::uuid AND site_id = ?::uuid",
                    [$replacesId, $siteId]
                );
            }
        } catch (QueryException $e) {
            if ($e->getCode() === '23505') {
                throw ProblemException::conflict('ASSET_CODE_EXISTS', 'Kode aset atau relasi penggantian sudah terdaftar.');
            }
            throw $e;
        }

        $this->writeAudit($mandate, $siteId, 'AST01', 'asset', $assetId, 1, null, [
            'code' => $code,
            'qr' => $qrUuid,
            'kind' => $kind,
            'replaces_id' => $replacesId,
        ], 'register_asset', $requestId);

        $out = [
            'id' => $assetId,
            'site_id' => $siteId,
            'code' => $code,
            'kind' => $kind,
            'state' => 'active',
        ];
        if ($area !== null) {
            $out['area'] = $area;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function lookupAssetByCodeOrQr(string $siteId, string $codeOrQr): array
    {
        $row = DB::selectOne(
            'SELECT id, site_id, code, kind, area, state
             FROM assets.asset
             WHERE site_id = ?::uuid
               AND (code = ? OR qr::text = ?)',
            [$siteId, $codeOrQr, strtolower($codeOrQr)]
        );
        if ($row === null) {
            throw ProblemException::notFound('Kode aset atau QR tidak ditemukan dalam cakupan outlet Anda.');
        }

        return $this->formatAssetRow($row);
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function createSchedule(
        MandateContext $mandate,
        string $requestId,
        string $assetId,
        string $coverageId,
        string $plannedAt,
        string $frequency,
    ): array {
        $asset = DB::selectOne(
            'SELECT id, site_id FROM assets.asset WHERE id = ?::uuid AND site_id = ?::uuid',
            [$assetId, $mandate->siteId]
        );
        if ($asset === null) {
            throw ProblemException::notFound('Aset tidak ditemukan pada outlet mandat ini.');
        }

        $cov = DB::selectOne(
            'SELECT id FROM nr.coverage WHERE id = ?::uuid AND site_id = ?::uuid',
            [$coverageId, $mandate->siteId]
        );
        if ($cov === null) {
            throw ProblemException::notFound('Cakupan kontrak tidak ditemukan pada outlet mandat ini.');
        }

        $scheduleId = (string) Str::uuid();
        $plannedIso = CarbonImmutable::parse($plannedAt)->utc()->toIso8601String();

        try {
            DB::insert(
                "INSERT INTO assets.schedule (
                    id, client_id, site_id, asset_id, coverage_id, planned_at, original_planned_at,
                    frequency, state, revision
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::timestamptz, ?::timestamptz,
                    ?, 'planned', 1
                )",
                [
                    $scheduleId,
                    $mandate->clientId,
                    $mandate->siteId,
                    $assetId,
                    $coverageId,
                    $plannedIso,
                    $plannedIso,
                    $frequency,
                ]
            );
        } catch (QueryException $e) {
            if ($e->getCode() === '23505') {
                throw ProblemException::conflict(
                    'SCHEDULE_SLOT_EXISTS',
                    'Jadwal berkala untuk aset dan tanggal rencana tersebut sudah ada.'
                );
            }
            throw $e;
        }

        $this->writeAudit($mandate, $mandate->siteId, 'AST03', 'schedule', $scheduleId, 1, null, [
            'asset_id' => $assetId,
            'planned_at' => $plannedIso,
            'frequency' => $frequency,
            'state' => 'planned',
        ], 'create_preventive_schedule', $requestId);

        return [
            'id' => $scheduleId,
            'state' => 'planned',
            'revision' => 1,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function confirmSchedule(
        MandateContext $mandate,
        string $requestId,
        string $scheduleId,
        int $baseRevision,
    ): array {
        $sched = DB::selectOne(
            'SELECT id, site_id, state, revision FROM assets.schedule WHERE id = ?::uuid FOR UPDATE',
            [$scheduleId]
        );
        if ($sched === null) {
            throw ProblemException::notFound('Jadwal pemeliharaan tidak ditemukan dalam cakupan outlet Anda.');
        }

        $currentRev = (int) $sched->revision;
        if ($currentRev !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi jadwal telah berubah.', $currentRev);
        }
        if ((string) $sched->state !== 'planned') {
            throw ProblemException::conflict(
                'INVALID_SCHEDULE_STATE',
                "Jadwal berstatus '{$sched->state}' tidak dapat disetujui ulang."
            );
        }

        $newRevision = $currentRev + 1;
        DB::update(
            "UPDATE assets.schedule
             SET state = 'approved',
                 revision = ?,
                 approved_by = ?::uuid
             WHERE id = ?::uuid",
            [$newRevision, $mandate->mandateId, $scheduleId]
        );

        $this->writeAudit($mandate, (string) $sched->site_id, 'AST03', 'schedule', $scheduleId, $newRevision, [
            'state' => 'planned',
            'revision' => $currentRev,
        ], [
            'state' => 'approved',
            'revision' => $newRevision,
        ], 'approve_preventive_schedule', $requestId);

        return [
            'id' => $scheduleId,
            'state' => 'approved',
            'revision' => $newRevision,
        ];
    }

    /**
     * @return array{id: string, site_id: string, asset_id: string, coverage_id: string, state: string, revision: int}
     */
    public function lockScheduleForMaintenance(string $scheduleId): array
    {
        $sched = DB::selectOne(
            'SELECT id, site_id, asset_id, coverage_id, state, revision
             FROM assets.schedule
             WHERE id = ?::uuid
             FOR UPDATE',
            [$scheduleId]
        );
        if ($sched === null) {
            throw ProblemException::notFound('Jadwal pemeliharaan tidak ditemukan dalam cakupan outlet Anda.');
        }

        return [
            'id' => (string) $sched->id,
            'site_id' => (string) $sched->site_id,
            'asset_id' => (string) $sched->asset_id,
            'coverage_id' => (string) $sched->coverage_id,
            'state' => (string) $sched->state,
            'revision' => (int) $sched->revision,
        ];
    }

    /**
     * @param  list<array{item: string, result: string, note?: string}>  $checks
     * @param  list<string>  $proofIds
     * @return array{id: string, state: string, revision: int}
     */
    public function saveMaintenanceChecks(
        MandateContext $mandate,
        string $requestId,
        string $scheduleId,
        int $currentRevision,
        string $siteId,
        array $checks,
        array $proofIds,
        ?string $correctiveTicketId,
    ): array {
        $newRevision = $currentRevision + 1;

        DB::update(
            "UPDATE assets.schedule
             SET state = 'checked',
                 revision = ?,
                 checklist = ?::jsonb,
                 proof_ids = ?::jsonb,
                 checked_by = ?::uuid,
                 tp_reviewed_by = NULL,
                 ko_reviewed_by = NULL,
                 corrective_ticket_id = COALESCE(?::uuid, corrective_ticket_id)
             WHERE id = ?::uuid",
            [
                $newRevision,
                json_encode($checks, JSON_THROW_ON_ERROR),
                json_encode($proofIds, JSON_THROW_ON_ERROR),
                $mandate->personId,
                $correctiveTicketId,
                $scheduleId,
            ]
        );

        $this->writeAudit($mandate, $siteId, 'AST04', 'schedule', $scheduleId, $newRevision, [
            'revision' => $currentRevision,
        ], [
            'state' => 'checked',
            'checks_count' => count($checks),
            'corrective_ticket_id' => $correctiveTicketId,
        ], 'submit_preventive_maintenance', $requestId);

        return [
            'id' => $scheduleId,
            'state' => 'checked',
            'revision' => $newRevision,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function reviewMaintenance(
        MandateContext $mandate,
        string $requestId,
        string $scheduleId,
        int $baseRevision,
        string $decision,
        string $proofId,
    ): array {
        $sched = DB::selectOne(
            'SELECT id, site_id, state, revision, checked_by, tp_reviewed_by, ko_reviewed_by
             FROM assets.schedule
             WHERE id = ?::uuid
             FOR UPDATE',
            [$scheduleId]
        );
        if ($sched === null) {
            throw ProblemException::notFound('Jadwal pemeliharaan tidak ditemukan dalam cakupan outlet Anda.');
        }

        $currentRev = (int) $sched->revision;
        if ($currentRev !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi jadwal pemeliharaan telah berubah.', $currentRev);
        }

        $currentState = (string) $sched->state;
        if (! in_array($currentState, ['checked', 'tp_approved', 'ko_approved'], true)) {
            throw ProblemException::conflict(
                'INVALID_SCHEDULE_STATE',
                "Jadwal berstatus '{$currentState}' belum dapat diputuskan."
            );
        }

        if ($mandate->roleCode === 'TP' && $sched->checked_by !== null) {
            CoverageActivationPolicy::assertIndependentReviewer(
                $mandate->personId,
                (string) $sched->checked_by,
                'AST04 tinjauan pemeliharaan berkala'
            );
        }

        $newRevision = $currentRev + 1;

        if ($decision === 'reject') {
            $newState = 'rejected';
            DB::update(
                'UPDATE assets.schedule SET state = ?, revision = ? WHERE id = ?::uuid',
                [$newState, $newRevision, $scheduleId]
            );
        } elseif ($mandate->roleCode === 'TP') {
            $koReviewed = $sched->ko_reviewed_by !== null;
            $newState = $koReviewed ? 'completed' : 'tp_approved';
            DB::update(
                'UPDATE assets.schedule
                 SET tp_reviewed_by = ?::uuid,
                     tp_proof_id = ?::uuid,
                     state = ?,
                     revision = ?
                 WHERE id = ?::uuid',
                [$mandate->mandateId, $proofId, $newState, $newRevision, $scheduleId]
            );
        } else {
            $tpReviewed = $sched->tp_reviewed_by !== null;
            $newState = $tpReviewed ? 'completed' : 'ko_approved';
            DB::update(
                'UPDATE assets.schedule
                 SET ko_reviewed_by = ?::uuid,
                     ko_proof_id = ?::uuid,
                     state = ?,
                     revision = ?
                 WHERE id = ?::uuid',
                [$mandate->mandateId, $proofId, $newState, $newRevision, $scheduleId]
            );
        }

        $this->writeAudit($mandate, (string) $sched->site_id, 'AST04', 'schedule', $scheduleId, $newRevision, [
            'state' => $currentState,
            'revision' => $currentRev,
        ], [
            'state' => $newState,
            'revision' => $newRevision,
            'decision' => $decision,
        ], "review_maintenance:{$decision}", $requestId);

        return [
            'id' => $scheduleId,
            'state' => $newState,
            'revision' => $newRevision,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatAssetRow(object $row): array
    {
        $asset = [
            'id' => (string) $row->id,
            'site_id' => (string) $row->site_id,
            'code' => (string) $row->code,
            'kind' => (string) $row->kind,
            'state' => (string) $row->state,
        ];
        if ($row->area !== null && trim((string) $row->area) !== '') {
            $asset['area'] = (string) $row->area;
        }

        return $asset;
    }

    /**
     * @param  array<string, mixed>|null  $oldValue
     * @param  array<string, mixed>  $newValue
     */
    private function writeAudit(
        MandateContext $mandate,
        string $siteId,
        string $action,
        string $objectType,
        string $objectId,
        int $revision,
        ?array $oldValue,
        array $newValue,
        string $reason,
        string $requestId,
    ): void {
        DB::insert(
            'INSERT INTO iam.audit (
                client_id, site_id, actor, person_id, role_code, action, object_type, object_id,
                revision, old_value, new_value, reason, request_id
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?::uuid,
                ?, ?::jsonb, ?::jsonb, ?, ?::uuid
            )',
            [
                $mandate->clientId,
                $siteId,
                $mandate->mandateId,
                $mandate->personId,
                $mandate->roleCode,
                $action,
                $objectType,
                $objectId,
                $revision,
                $oldValue !== null ? json_encode($oldValue, JSON_THROW_ON_ERROR) : null,
                json_encode($newValue, JSON_THROW_ON_ERROR),
                $reason,
                $requestId,
            ]
        );
    }
}
