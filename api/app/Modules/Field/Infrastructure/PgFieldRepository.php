<?php

declare(strict_types=1);

namespace App\Modules\Field\Infrastructure;

use App\Modules\Field\Domain\FieldWorkPort;
use App\Modules\Field\Domain\FieldWorkPolicy;

use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PgFieldRepository implements FieldWorkPort
{
    /**
     * @return array{rows: list<array<string, mixed>>, has_more: bool}
     */
    public function queryWorkOrders(
        string $siteId,
        ?string $state,
        ?string $afterCreatedAt,
        ?string $afterId,
        int $limit,
    ): array {
        $sql = 'SELECT id, number, site_id, state, revision, scope, criteria, ticket_id, project_id, schedule_id, finding_id, created_at
                FROM field.wo
                WHERE site_id = ?::uuid';
        $bindings = [$siteId];

        if ($state !== null && $state !== '') {
            $sql .= ' AND state = ?';
            $bindings[] = $state;
        }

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
            $w = $this->formatWork($row);
            $w['_cursor_ts'] = CarbonImmutable::parse((string) $row->created_at)->toIso8601String();
            $rows[] = $w;
        }

        return [
            'rows' => $rows,
            'has_more' => $hasMore,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function createWork(
        MandateContext $mandate,
        string $requestId,
        string $siteId,
        string $sourceKind,
        string $sourceId,
        string $scope,
        string $criteria,
        ?string $coverageId,
        ?string $accessAt,
    ): array {
        $ticketId = $sourceKind === 'ticket' ? $sourceId : null;
        $scheduleId = $sourceKind === 'schedule' ? $sourceId : null;
        $projectId = $sourceKind === 'project' ? $sourceId : null;
        $findingId = $sourceKind === 'finding' ? $sourceId : null;

        if ($coverageId !== null) {
            $cov = DB::selectOne('SELECT id FROM nr.coverage WHERE id = ?::uuid AND site_id = ?::uuid', [$coverageId, $siteId]);
            if ($cov === null) {
                throw ProblemException::notFound('Cakupan kontrak tidak ditemukan pada outlet ini.');
            }
        }

        $woId = (string) Str::uuid();
        $now = CarbonImmutable::now('UTC');
        $number = 'WO-'.$now->format('Y').'-'.strtoupper(substr(str_replace('-', '', $woId), 0, 8));
        $accessIso = $accessAt !== null ? CarbonImmutable::parse($accessAt)->utc()->toIso8601String() : null;

        try {
            DB::insert(
                "INSERT INTO field.wo (
                    id, client_id, site_id, number, coverage_id, ticket_id, schedule_id, project_id, finding_id,
                    scope, criteria, state, revision, access_at
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                    ?, ?, 'draft', 1, ?::timestamptz
                )",
                [
                    $woId,
                    $mandate->clientId,
                    $siteId,
                    $number,
                    $coverageId,
                    $ticketId,
                    $scheduleId,
                    $projectId,
                    $findingId,
                    $scope,
                    $criteria,
                    $accessIso,
                ]
            );
        } catch (QueryException $e) {
            if ($e->getCode() === '23503') {
                throw ProblemException::notFound('Sumber pekerjaan tidak ditemukan pada outlet ini.');
            }
            throw $e;
        }

        $this->writeAudit($mandate, $siteId, 'WO01', 'wo', $woId, 1, null, [
            'number' => $number,
            'source_kind' => $sourceKind,
            'source_id' => $sourceId,
            'state' => 'draft',
        ], 'create_work_order', $requestId);

        $row = DB::selectOne(
            'SELECT id, number, site_id, state, revision, scope, criteria, ticket_id, project_id, schedule_id, finding_id
             FROM field.wo WHERE id = ?::uuid',
            [$woId]
        );

        return $this->formatWork($row);
    }

    /** @return array<string, mixed>|null */
    public function find(string $woId, bool $forUpdate = false): ?array
    {
        $row = DB::selectOne(
            'SELECT id, client_id, site_id, coverage_id, state, revision FROM field.wo WHERE id = ?::uuid'.($forUpdate ? ' FOR UPDATE' : ''),
            [$woId]
        );

        return $row === null ? null : [
            'id' => (string) $row->id,
            'client_id' => (string) $row->client_id,
            'site_id' => (string) $row->site_id,
            'coverage_id' => $row->coverage_id !== null ? (string) $row->coverage_id : null,
            'state' => (string) $row->state,
            'revision' => (int) $row->revision,
        ];
    }

    public function updateClassification(string $woId, string $classification, string $classifiedBy, string $proofId, int $revision): void
    {
        DB::update(
            'UPDATE field.wo SET classification = ?, classified_by = ?::uuid, classification_proof_id = ?::uuid, revision = ? WHERE id = ?::uuid',
            [$classification, $classifiedBy, $proofId, $revision, $woId]
        );
    }

    public function countIncompleteForTicket(string $ticketId): int
    {
        $row = DB::selectOne(
            "SELECT count(*)::int AS cnt FROM field.wo WHERE ticket_id = ?::uuid AND state NOT IN ('accepted', 'cancelled')",
            [$ticketId]
        );

        return (int) ($row->cnt ?? 0);
    }


    /**
     * @return array<string, mixed>
     */
    public function getWork(string $woId): array
    {
        $row = DB::selectOne(
            'SELECT id, number, site_id, state, revision, scope, criteria, ticket_id, project_id, schedule_id, finding_id
             FROM field.wo WHERE id = ?::uuid',
            [$woId]
        );
        if ($row === null) {
            throw ProblemException::notFound('Perintah kerja tidak ditemukan dalam cakupan akses Anda.');
        }

        return $this->formatWork($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function issueWork(
        MandateContext $mandate,
        string $requestId,
        string $woId,
        int $baseRevision,
    ): array {
        $wo = DB::selectOne(
            'SELECT id, site_id, state, revision FROM field.wo WHERE id = ?::uuid FOR UPDATE',
            [$woId]
        );
        if ($wo === null) {
            throw ProblemException::notFound('Perintah kerja tidak ditemukan dalam cakupan outlet Anda.');
        }
        $currentRev = (int) $wo->revision;
        if ($currentRev !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi perintah kerja telah berubah.', $currentRev);
        }
        if ((string) $wo->state !== 'draft') {
            throw ProblemException::conflict('INVALID_WO_STATE', "WO berstatus '{$wo->state}' tidak dapat diterbitkan.");
        }

        $nextRev = $currentRev + 1;
        DB::update(
            "UPDATE field.wo SET state = 'issued', revision = ? WHERE id = ?::uuid",
            [$nextRev, $woId]
        );

        $this->writeAudit($mandate, (string) $wo->site_id, 'WO01', 'wo', $woId, $nextRev, [
            'state' => 'draft',
            'revision' => $currentRev,
        ], [
            'state' => 'issued',
            'revision' => $nextRev,
        ], 'issue_work_order', $requestId);

        return $this->getWork($woId);
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function assignPerson(
        MandateContext $mandate,
        string $requestId,
        string $woId,
        int $baseRevision,
        string $personId,
        string $slot,
        bool $leader,
        ?int $feeIdr,
        ?string $expiresAt,
    ): array {
        $wo = DB::selectOne(
            'SELECT id, site_id, state, revision FROM field.wo WHERE id = ?::uuid FOR UPDATE',
            [$woId]
        );
        if ($wo === null) {
            throw ProblemException::notFound('Perintah kerja tidak ditemukan dalam cakupan outlet Anda.');
        }

        $currentRev = (int) $wo->revision;
        if ($currentRev !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi perintah kerja telah berubah.', $currentRev);
        }
        if (! in_array((string) $wo->state, ['issued', 'assigned', 'in_progress', 'correction', 'blocked'], true)) {
            throw ProblemException::conflict('INVALID_WO_STATE', "WO berstatus '{$wo->state}' tidak dapat ditugaskan.");
        }

        $siteId = (string) $wo->site_id;
        $isFreelancer = DB::selectOne(
            "SELECT iam.person_has_role_at_site(?::uuid, ?::uuid, ?::uuid, ARRAY['FL']) AS ok",
            [$personId, $mandate->clientId, $siteId]
        );
        $isInternalTech = DB::selectOne(
            "SELECT iam.person_has_role_at_site(?::uuid, ?::uuid, ?::uuid, ARRAY['TK','SP','SK']) AS ok",
            [$personId, $mandate->clientId, $siteId]
        );

        $flOk = $isFreelancer !== null && (bool) $isFreelancer->ok;
        $intOk = $isInternalTech !== null && (bool) $isInternalTech->ok;

        if (! $flOk && ! $intOk) {
            throw ProblemException::forbidden(
                'Personel yang ditunjuk tidak memiliki mandat pelaksana aktif pada outlet ini.',
                'INVALID_ASSIGNEE_MANDATE'
            );
        }

        $assignState = $flOk ? 'offered' : 'accepted';
        $assignId = (string) Str::uuid();
        $expIso = $expiresAt !== null
            ? CarbonImmutable::parse($expiresAt)->utc()->toIso8601String()
            : CarbonImmutable::now('UTC')->addHours(24)->toIso8601String();

        try {
            DB::insert(
                'INSERT INTO field.assignment (
                    id, client_id, site_id, wo_id, person_id, slot, leader, state, fee, expires_at, revision
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?::timestamptz, 1
                )',
                [
                    $assignId,
                    $mandate->clientId,
                    $siteId,
                    $woId,
                    $personId,
                    $slot,
                    $leader,
                    $assignState,
                    $feeIdr,
                    $expIso,
                ]
            );
        } catch (QueryException $e) {
            if ($e->getCode() === '23505') {
                throw ProblemException::conflict(
                    'SLOT_ALREADY_ASSIGNED',
                    'Posisi kerja atau ketua tim pada perintah kerja ini sudah terisi.'
                );
            }
            throw $e;
        }

        $nextWoState = $assignState === 'accepted' && (string) $wo->state === 'issued'
            ? 'assigned'
            : (string) $wo->state;
        $nextWoRev = $currentRev + 1;

        DB::update(
            'UPDATE field.wo SET state = ?, revision = ? WHERE id = ?::uuid',
            [$nextWoState, $nextWoRev, $woId]
        );

        $this->writeAudit($mandate, $siteId, 'WO02', 'assignment', $assignId, 1, null, [
            'wo_id' => $woId,
            'person_id' => $personId,
            'slot' => $slot,
            'leader' => $leader,
            'state' => $assignState,
            'fee_idr' => $feeIdr,
        ], 'assign_work_order', $requestId);

        return [
            'id' => $assignId,
            'state' => $assignState,
            'revision' => 1,
        ];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, has_more: bool}
     */
    public function queryOffers(?string $afterTs, ?string $afterId, int $limit): array
    {
        $raw = DB::select(
            'SELECT * FROM field.list_visible_offers(?::timestamptz, ?::uuid, ?)',
            [$afterTs, $afterId, $limit + 1]
        );
        $hasMore = count($raw) > $limit;
        if ($hasMore) {
            array_pop($raw);
        }

        $rows = [];
        foreach ($raw as $r) {
            $rows[] = [
                'id' => (string) $r->id,
                'wo_id' => (string) $r->wo_id,
                'scope' => (string) $r->scope,
                'own_fee_idr' => (int) $r->own_fee_idr,
                'expires_at' => CarbonImmutable::parse((string) $r->expires_at)->toIso8601String(),
                'revision' => (int) $r->revision,
                'state' => (string) $r->state,
                '_cursor_ts' => CarbonImmutable::parse((string) $r->created_at)->toIso8601String(),
            ];
        }

        return [
            'rows' => $rows,
            'has_more' => $hasMore,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function answerOffer(
        MandateContext $mandate,
        string $requestId,
        string $offerId,
        int $baseRevision,
        string $decision,
        ?string $reason,
    ): array {
        $offer = DB::selectOne(
            'SELECT id, site_id, wo_id, person_id, slot, state, revision, expires_at, revoked_at
             FROM field.assignment
             WHERE id = ?::uuid
             FOR UPDATE',
            [$offerId]
        );
        if ($offer === null || strtolower((string) $offer->person_id) !== strtolower($mandate->personId)) {
            throw ProblemException::notFound('Tawaran pekerjaan tidak ditemukan untuk akun Anda.');
        }

        $currentRev = (int) $offer->revision;
        if ($currentRev !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi tawaran telah berubah.', $currentRev);
        }
        if ((string) $offer->state !== 'offered' || $offer->revoked_at !== null) {
            throw ProblemException::conflict('OFFER_UNAVAILABLE', "Tawaran berstatus '{$offer->state}' tidak dapat dijawab.");
        }
        if ($offer->expires_at !== null && CarbonImmutable::parse((string) $offer->expires_at)->isPast()) {
            throw ProblemException::conflict('OFFER_EXPIRED', 'Batas waktu penerimaan tawaran telah berakhir.');
        }

        $newRevision = $currentRev + 1;
        if ($decision === 'accept') {
            try {
                DB::update(
                    "UPDATE field.assignment
                     SET state = 'accepted', revision = ?, answered_at = clock_timestamp()
                     WHERE id = ?::uuid",
                    [$newRevision, $offerId]
                );
            } catch (QueryException $e) {
                if ($e->getCode() === '23505') {
                    throw ProblemException::conflict('SLOT_ALREADY_FILLED', 'Posisi pekerjaan ini telah diisi oleh petugas lain.');
                }
                throw $e;
            }

            // Transisikan WO issued -> assigned tanpa menambah revisi ganda
            DB::update(
                "UPDATE field.wo SET state = 'assigned' WHERE id = ?::uuid AND state = 'issued'",
                [(string) $offer->wo_id]
            );
            $newState = 'accepted';
        } else {
            // Penolakan menutup akses WO seketika (revoked_at terisi) agar slot dapat ditawarkan ke FL pengganti (U09)
            DB::update(
                "UPDATE field.assignment
                 SET state = 'declined', revision = ?, decline_reason = ?, revoked_at = clock_timestamp(), answered_at = clock_timestamp()
                 WHERE id = ?::uuid",
                [$newRevision, $reason ?? 'ditolak_tenaga_lepas', $offerId]
            );
            $newState = 'declined';
        }

        $this->writeAudit($mandate, (string) $offer->site_id, 'WO02', 'assignment', $offerId, $newRevision, [
            'state' => 'offered',
            'revision' => $currentRev,
        ], [
            'state' => $newState,
            'revision' => $newRevision,
            'reason' => $reason,
        ], "answer_offer:{$decision}", $requestId);

        return [
            'id' => $offerId,
            'state' => $newState,
            'revision' => $newRevision,
        ];
    }

    /**
     * @return array{synced_at: string, tasks: list<array<string, mixed>>, revoked_ids: list<string>}
     */
    public function syncPull(MandateContext $mandate): array
    {
        $rawTasks = DB::select(
            "SELECT id, number, site_id, state, revision, scope, criteria, ticket_id, project_id, schedule_id, finding_id
             FROM field.wo
             WHERE site_id = ?::uuid
               AND state NOT IN ('cancelled')
             ORDER BY created_at DESC, id DESC
             LIMIT 100",
            [$mandate->siteId]
        );
        $tasks = array_map([$this, 'formatWork'], $rawTasks);

        $rawRevoked = DB::select(
            'SELECT wo_id FROM field.list_revoked_wo_ids(?::uuid, ?::uuid)',
            [$mandate->clientId, $mandate->siteId]
        );
        $revokedIds = array_map(static fn (object $r): string => (string) $r->wo_id, $rawRevoked);

        return [
            'synced_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'tasks' => $tasks,
            'revoked_ids' => $revokedIds,
        ];
    }

    /**
     * WO03 (E03, U22, U24): Sinkronisasi idempoten satu draf kunjungan luring.
     *
     * @param  list<array{item: string, result: string, note?: string}>|null  $checks
     * @param  list<string>  $proofIds
     * @param  array{latitude: float, longitude: float, notice_at: string}|null  $position
     * @return array{id: string, wo_id: string, device_op: string, revision: int, state: string}
     */
    public function saveVisit(
        MandateContext $mandate,
        string $requestId,
        string $woId,
        int $baseRevision,
        string $assignmentId,
        string $deviceOp,
        string $arrivedAt,
        ?string $departedAt,
        string $worklog,
        ?array $checks,
        array $proofIds,
        ?array $position,
    ): array {
        // 1. Cek penugasan aktif (U24: tolak 403 bila sudah dicabut/ditolak)
        $assign = DB::selectOne(
            'SELECT id, site_id, wo_id, person_id, state, revoked_at
             FROM field.assignment
             WHERE id = ?::uuid AND wo_id = ?::uuid',
            [$assignmentId, $woId]
        );
        if (
            $assign === null
            || strtolower((string) $assign->person_id) !== strtolower($mandate->personId)
            || (string) $assign->state !== 'accepted'
            || $assign->revoked_at !== null
        ) {
            throw ProblemException::forbidden(
                'Penugasan perintah kerja tidak aktif, telah ditolak, atau dicabut (U24).',
                'ASSIGNMENT_REVOKED'
            );
        }

        // 2. Cek idempotensi device_op lintas sesi / pengiriman ulang (E03)
        $existingVisit = DB::selectOne(
            'SELECT id, wo_id, device_op, base_revision FROM field.visit WHERE assignment_id = ?::uuid AND device_op = ?::uuid',
            [$assignmentId, $deviceOp]
        );
        if ($existingVisit !== null) {
            return [
                'id' => (string) $existingVisit->id,
                'wo_id' => (string) $existingVisit->wo_id,
                'device_op' => (string) $existingVisit->device_op,
                'revision' => (int) $existingVisit->base_revision + 1,
                'state' => 'recorded',
            ];
        }

        $existingReview = DB::selectOne(
            'SELECT id, wo_id, device_op, base_revision FROM field.sync_review WHERE author = ?::uuid AND device_op = ?::uuid',
            [$mandate->personId, $deviceOp]
        );
        if ($existingReview !== null) {
            return [
                'id' => (string) $existingReview->id,
                'wo_id' => (string) $existingReview->wo_id,
                'device_op' => (string) $existingReview->device_op,
                'revision' => (int) $existingReview->base_revision,
                'state' => 'pending_review',
            ];
        }

        $wo = DB::selectOne(
            'SELECT id, site_id, state, revision FROM field.wo WHERE id = ?::uuid FOR UPDATE',
            [$woId]
        );
        if ($wo === null) {
            throw ProblemException::notFound('Perintah kerja tidak ditemukan dalam cakupan akses Anda.');
        }

        $currentWoState = (string) $wo->state;
        $currentWoRev = (int) $wo->revision;
        $siteId = (string) $wo->site_id;
        $arrivedIso = CarbonImmutable::parse($arrivedAt)->utc()->toIso8601String();
        $departedIso = $departedAt !== null ? CarbonImmutable::parse($departedAt)->utc()->toIso8601String() : null;

        // 3. Jika konflik revisi atau WO sudah masuk QC/selesai -> simpan di field.sync_review (U22, jangan timpa QC!)
        if (FieldWorkPolicy::shouldRouteVisitToSyncReview($currentWoState, $currentWoRev, $baseRevision)) {
            $reviewId = (string) Str::uuid();
            $proposed = [
                'assignment_id' => $assignmentId,
                'arrived_at' => $arrivedIso,
                'departed_at' => $departedIso,
                'worklog' => $worklog,
                'checks' => $checks,
                'proof_ids' => $proofIds,
                'position' => $position,
            ];

            DB::insert(
                "INSERT INTO field.sync_review (
                    id, client_id, site_id, wo_id, author, device_op, base_revision, proposed, state
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::jsonb, 'pending_review'
                )",
                [
                    $reviewId,
                    $mandate->clientId,
                    $siteId,
                    $woId,
                    $mandate->personId,
                    $deviceOp,
                    $baseRevision,
                    json_encode($proposed, JSON_THROW_ON_ERROR),
                ]
            );

            $this->writeAudit($mandate, $siteId, 'WO03', 'sync_review', $reviewId, $currentWoRev, [
                'wo_state' => $currentWoState,
                'wo_revision' => $currentWoRev,
            ], [
                'base_revision' => $baseRevision,
                'device_op' => $deviceOp,
                'state' => 'pending_review',
            ], 'offline_visit_conflict_routed_to_review', $requestId);

            return [
                'id' => $reviewId,
                'wo_id' => $woId,
                'device_op' => $deviceOp,
                'revision' => $currentWoRev,
                'state' => 'pending_review',
            ];
        }

        // 4. Jalur normal: simpan kunjungan, bukti, dan naikkan revisi WO
        $visitId = (string) Str::uuid();
        $noticeAt = $position !== null ? CarbonImmutable::parse($position['notice_at'])->utc()->toIso8601String() : null;
        $locJson = $position !== null ? json_encode(['latitude' => $position['latitude'], 'longitude' => $position['longitude']], JSON_THROW_ON_ERROR) : null;

        DB::insert(
            'INSERT INTO field.visit (
                id, client_id, site_id, wo_id, assignment_id, device_op, base_revision,
                arrived_at, departed_at, worklog, checks, location_notice_at, location
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?,
                ?::timestamptz, ?::timestamptz, ?, ?::jsonb, ?::timestamptz, ?::jsonb
            )',
            [
                $visitId,
                $mandate->clientId,
                $siteId,
                $woId,
                $assignmentId,
                $deviceOp,
                $baseRevision,
                $arrivedIso,
                $departedIso,
                $worklog,
                $checks !== null ? json_encode($checks, JSON_THROW_ON_ERROR) : null,
                $noticeAt,
                $locJson,
            ]
        );

        foreach ($proofIds as $fileId) {
            DB::insert(
                "INSERT INTO field.evidence (client_id, site_id, visit_id, file_id, kind)
                 VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, 'visit')",
                [$mandate->clientId, $siteId, $visitId, $fileId]
            );
        }

        $nextWoRev = $currentWoRev + 1;
        DB::update(
            "UPDATE field.wo SET state = 'in_progress', revision = ? WHERE id = ?::uuid",
            [$nextWoRev, $woId]
        );

        $this->writeAudit($mandate, $siteId, 'WO03', 'visit', $visitId, $nextWoRev, [
            'wo_state' => $currentWoState,
            'wo_revision' => $currentWoRev,
        ], [
            'device_op' => $deviceOp,
            'wo_state' => 'in_progress',
            'wo_revision' => $nextWoRev,
        ], 'save_field_visit', $requestId);

        return [
            'id' => $visitId,
            'wo_id' => $woId,
            'device_op' => $deviceOp,
            'revision' => $nextWoRev,
            'state' => 'recorded',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function resumeVisit(
        MandateContext $mandate,
        string $requestId,
        string $woId,
        int $baseRevision,
        string $reason,
        string $nextAt,
        string $proofId,
    ): array {
        $wo = DB::selectOne('SELECT id, site_id, state, revision FROM field.wo WHERE id = ?::uuid FOR UPDATE', [$woId]);
        if ($wo === null) {
            throw ProblemException::notFound('Perintah kerja tidak ditemukan dalam cakupan outlet Anda.');
        }
        if ((int) $wo->revision !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi perintah kerja telah berubah.', (int) $wo->revision);
        }

        $nextRev = $baseRevision + 1;
        $nextIso = CarbonImmutable::parse($nextAt)->utc()->toIso8601String();
        DB::update(
            "UPDATE field.wo SET state = 'blocked', access_at = ?::timestamptz, revision = ? WHERE id = ?::uuid",
            [$nextIso, $nextRev, $woId]
        );

        $this->writeAudit($mandate, (string) $wo->site_id, 'WO03', 'wo', $woId, $nextRev, [
            'state' => (string) $wo->state,
            'revision' => $baseRevision,
        ], [
            'state' => 'blocked',
            'next_at' => $nextIso,
            'proof_id' => $proofId,
            'revision' => $nextRev,
        ], $reason, $requestId);

        return $this->getWork($woId);
    }

    /**
     * @param  list<string>  $visitIds
     * @param  list<string>  $beforeIds
     * @param  list<string>  $afterIds
     * @return array<string, mixed>
     */
    public function submitQc(
        MandateContext $mandate,
        string $requestId,
        string $woId,
        int $baseRevision,
        array $visitIds,
        array $beforeIds,
        array $afterIds,
        string $testResult,
    ): array {
        $wo = DB::selectOne('SELECT id, site_id, state, revision FROM field.wo WHERE id = ?::uuid FOR UPDATE', [$woId]);
        if ($wo === null) {
            throw ProblemException::notFound('Perintah kerja tidak ditemukan dalam cakupan akses Anda.');
        }
        if ((int) $wo->revision !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi perintah kerja telah berubah.', (int) $wo->revision);
        }
        if (! in_array((string) $wo->state, ['in_progress', 'correction', 'assigned'], true)) {
            throw ProblemException::conflict('INVALID_WO_STATE', "WO berstatus '{$wo->state}' tidak dapat diajukan ke QC.");
        }

        $siteId = (string) $wo->site_id;
        foreach ($visitIds as $vid) {
            $v = DB::selectOne('SELECT id FROM field.visit WHERE id = ?::uuid AND wo_id = ?::uuid', [$vid, $woId]);
            if ($v === null) {
                throw ProblemException::notFound('Kunjungan tidak ditemukan pada perintah kerja ini.');
            }
        }

        $primaryVisit = $visitIds[0];
        foreach ($beforeIds as $fid) {
            DB::insert(
                "INSERT INTO field.evidence (client_id, site_id, visit_id, file_id, kind)
                 VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, 'before')
                 ON CONFLICT (visit_id, file_id) DO NOTHING",
                [$mandate->clientId, $siteId, $primaryVisit, $fid]
            );
        }
        foreach ($afterIds as $fid) {
            DB::insert(
                "INSERT INTO field.evidence (client_id, site_id, visit_id, file_id, kind)
                 VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, 'after')
                 ON CONFLICT (visit_id, file_id) DO NOTHING",
                [$mandate->clientId, $siteId, $primaryVisit, $fid]
            );
        }

        $nextRev = $baseRevision + 1;
        DB::update(
            "UPDATE field.wo SET state = 'qc_pending', test_result = ?, revision = ? WHERE id = ?::uuid",
            [$testResult, $nextRev, $woId]
        );

        $this->writeAudit($mandate, $siteId, 'WO04', 'wo', $woId, $nextRev, [
            'state' => (string) $wo->state,
            'revision' => $baseRevision,
        ], [
            'state' => 'qc_pending',
            'test_result' => $testResult,
            'revision' => $nextRev,
        ], 'submit_qc', $requestId);

        return $this->getWork($woId);
    }

    /**
     * @return array<string, mixed>
     */
    public function decideQc(
        MandateContext $mandate,
        string $requestId,
        string $woId,
        int $baseRevision,
        string $decision,
        string $reason,
        string $proofId,
        string $mode,
    ): array {
        $wo = DB::selectOne('SELECT id, site_id, state, revision FROM field.wo WHERE id = ?::uuid FOR UPDATE', [$woId]);
        if ($wo === null) {
            throw ProblemException::notFound('Perintah kerja tidak ditemukan dalam cakupan outlet Anda.');
        }
        if ((int) $wo->revision !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi perintah kerja telah berubah.', (int) $wo->revision);
        }
        if ((string) $wo->state !== 'qc_pending') {
            throw ProblemException::conflict('INVALID_WO_STATE', "WO berstatus '{$wo->state}' tidak sedang menunggu QC.");
        }

        // U10 / R01: PIC pemeriksa tidak boleh pernah menjadi pelaksana WO ini
        $assignedRow = DB::selectOne(
            'SELECT field.person_is_assigned_on_wo(?::uuid, ?::uuid) AS assigned',
            [$woId, $mandate->personId]
        );
        FieldWorkPolicy::assertIndependentQcReviewer(
            $mandate->personId,
            $assignedRow !== null && (bool) $assignedRow->assigned
        );

        // Fail-safe I03: mode 'remote' wajib memiliki keputusan aktif I03
        $i03Json = null;
        if ($mode === 'remote') {
            $settingRow = DB::selectOne(
                "SELECT s.value_json
                 FROM nr.setting s
                 JOIN iam.parameter p ON p.id = s.parameter_id
                 WHERE s.client_id = ?::uuid
                   AND p.code = 'I03'
                   AND s.withdrawn_at IS NULL
                   AND s.effective_from <= clock_timestamp()
                 ORDER BY s.revision DESC LIMIT 1",
                [$mandate->clientId]
            );
            if ($settingRow !== null) {
                $decoded = json_decode((string) $settingRow->value_json, true);
                if (is_array($decoded)) {
                    $i03Json = $decoded;
                }
            }
        }
        FieldWorkPolicy::assertRemoteQcAuthorized($mode, $i03Json);

        $qcId = (string) Str::uuid();
        $passed = $decision === 'pass';
        DB::insert(
            'INSERT INTO field.qc (
                id, client_id, site_id, wo_id, wo_revision, reviewer, passed, reason, proof_id, mode
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?, ?, ?::uuid, ?
            )',
            [
                $qcId,
                $mandate->clientId,
                (string) $wo->site_id,
                $woId,
                $baseRevision,
                $mandate->mandateId,
                $passed,
                $reason,
                $proofId,
                $mode,
            ]
        );

        $transition = FieldWorkPolicy::transitionAfterQc($baseRevision, $decision);
        DB::update(
            'UPDATE field.wo SET state = ?, revision = ? WHERE id = ?::uuid',
            [$transition['next_state'], $transition['next_revision'], $woId]
        );

        $this->writeAudit($mandate, (string) $wo->site_id, 'WO04', 'qc', $qcId, $transition['next_revision'], [
            'wo_state' => 'qc_pending',
            'wo_revision' => $baseRevision,
        ], [
            'passed' => $passed,
            'mode' => $mode,
            'wo_state' => $transition['next_state'],
            'wo_revision' => $transition['next_revision'],
        ], $reason, $requestId);

        return $this->getWork($woId);
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function latestQc(string $woId): array
    {
        $row = DB::selectOne(
            'SELECT id, wo_revision, passed FROM field.qc WHERE wo_id = ?::uuid ORDER BY created_at DESC, id DESC LIMIT 1',
            [$woId]
        );
        if ($row === null) {
            throw ProblemException::notFound('Belum ada catatan pemeriksaan QC untuk perintah kerja ini.');
        }

        return [
            'id' => (string) $row->id,
            'state' => (bool) $row->passed ? 'passed' : 'correction',
            'revision' => (int) $row->wo_revision,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function receiveWork(
        MandateContext $mandate,
        string $requestId,
        string $woId,
        int $baseRevision,
        string $qcId,
        string $decision,
        string $proofId,
        ?string $reason,
    ): array {
        $wo = DB::selectOne('SELECT id, site_id, state, revision FROM field.wo WHERE id = ?::uuid FOR UPDATE', [$woId]);
        if ($wo === null) {
            throw ProblemException::notFound('Perintah kerja tidak ditemukan dalam cakupan outlet Anda.');
        }
        if ((int) $wo->revision !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi perintah kerja telah berubah.', (int) $wo->revision);
        }
        if ((string) $wo->state !== 'awaiting_acceptance') {
            throw ProblemException::conflict('INVALID_WO_STATE', "WO berstatus '{$wo->state}' belum siap diserahterimakan.");
        }

        $qc = DB::selectOne(
            'SELECT id, wo_revision, passed FROM field.qc WHERE id = ?::uuid AND wo_id = ?::uuid',
            [$qcId, $woId]
        );
        if ($qc === null || ! (bool) $qc->passed) {
            throw ProblemException::conflict('QC_NOT_PASSED', 'Penerimaan memerlukan bukti QC terbaru yang telah lulus.');
        }

        $acceptId = (string) Str::uuid();
        $accepted = $decision === 'accept';
        try {
            DB::insert(
                'INSERT INTO field.acceptance (
                    id, client_id, site_id, wo_id, qc_id, receiver, accepted, proof_id, reason
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?
                )',
                [
                    $acceptId,
                    $mandate->clientId,
                    (string) $wo->site_id,
                    $woId,
                    $qcId,
                    $mandate->mandateId,
                    $accepted,
                    $proofId,
                    $reason,
                ]
            );
        } catch (QueryException $e) {
            if ($e->getCode() === '23505') {
                throw ProblemException::conflict('QC_ALREADY_REVIEWED', 'Bukti QC ini sudah pernah diterima atau ditolak.');
            }
            throw $e;
        }

        $transition = FieldWorkPolicy::transitionAfterAcceptance($baseRevision, $decision);
        DB::update(
            'UPDATE field.wo SET state = ?, revision = ? WHERE id = ?::uuid',
            [$transition['next_state'], $transition['next_revision'], $woId]
        );

        $this->writeAudit($mandate, (string) $wo->site_id, 'WO05', 'acceptance', $acceptId, $transition['next_revision'], [
            'wo_state' => 'awaiting_acceptance',
            'wo_revision' => $baseRevision,
        ], [
            'accepted' => $accepted,
            'wo_state' => $transition['next_state'],
            'wo_revision' => $transition['next_revision'],
        ], $reason ?? "receive_work:{$decision}", $requestId);

        return $this->getWork($woId);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatWork(object $row): array
    {
        $w = [
            'id' => (string) $row->id,
            'number' => (string) $row->number,
            'site_id' => (string) $row->site_id,
            'state' => (string) $row->state,
            'revision' => (int) $row->revision,
            'scope' => (string) $row->scope,
            'criteria' => (string) $row->criteria,
        ];
        foreach (['ticket_id', 'project_id', 'schedule_id', 'finding_id'] as $opt) {
            if ($row->$opt !== null && (string) $row->$opt !== '') {
                $w[$opt] = (string) $row->$opt;
            }
        }

        return $w;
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
