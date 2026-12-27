<?php

declare(strict_types=1);

namespace App\Modules\Costs\Infrastructure;

use App\Modules\Costs\Domain\CostAndQuotePolicy;
use App\Modules\Identity\Application\TransactionalMandateRunner;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use Illuminate\Support\Facades\DB;

final class PgCostRepository
{
    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function classifyWorkOrder(
        MandateContext $mandate,
        string $woId,
        int $baseRevision,
        int $durationMinutes,
        bool $usesParts,
        string $reason,
        string $proofId,
    ): array {
        $wo = DB::selectOne(
            'SELECT id, client_id, site_id, coverage_id, state, revision FROM field.wo WHERE id = ?::uuid FOR UPDATE',
            [$woId]
        );
        if ($wo === null) {
            throw ProblemException::notFound('Perintah kerja tidak ditemukan.');
        }
        if ((string) $wo->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Perintah kerja berada di luar lokasi mandat.');
        }
        if ((int) $wo->revision !== $baseRevision) {
            throw ProblemException::conflict(
                'REVISION_CONFLICT',
                'Revisi perintah kerja sudah berubah.',
                (int) $wo->revision
            );
        }

        $tariff = $this->loadActiveTariff($wo->coverage_id !== null ? (string) $wo->coverage_id : null);
        $k01 = $this->loadActiveSetting((string) $wo->client_id, (string) $wo->site_id, $wo->coverage_id !== null ? (string) $wo->coverage_id : null, 'K01');

        $classification = CostAndQuotePolicy::classifyWork($durationMinutes, $usesParts, $tariff, $k01);
        $newRev = ((int) $wo->revision) + 1;

        DB::update(
            'UPDATE field.wo SET classification = ?, classified_by = ?::uuid, classification_proof_id = ?::uuid, revision = ? WHERE id = ?::uuid',
            [$classification, $mandate->mandateId, $proofId, $newRev, $woId]
        );

        return [
            'id' => (string) $wo->id,
            'state' => $classification,
            'revision' => $newRev,
        ];
    }

    /**
     * @param  list<array{description: string, unit: string, quantity: string, unit_price: string}>  $lines
     * @return array<string, mixed>
     */
    public function draftQuote(
        MandateContext $mandate,
        string $woId,
        int $baseRevision,
        array $lines,
        string $currency,
        string $scope,
    ): array {
        $wo = DB::selectOne(
            'SELECT id, client_id, site_id, coverage_id, state, revision FROM field.wo WHERE id = ?::uuid',
            [$woId]
        );
        if ($wo === null) {
            throw ProblemException::notFound('Perintah kerja tidak ditemukan.');
        }
        if ((string) $wo->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Perintah kerja berada di luar lokasi mandat.');
        }
        if ((int) $wo->revision !== $baseRevision) {
            throw ProblemException::conflict(
                'REVISION_CONFLICT',
                'Revisi perintah kerja sudah berubah.',
                (int) $wo->revision
            );
        }

        $tariff = $this->loadActiveTariff($wo->coverage_id !== null ? (string) $wo->coverage_id : null);
        $k02 = $this->loadActiveSetting((string) $wo->client_id, (string) $wo->site_id, $wo->coverage_id !== null ? (string) $wo->coverage_id : null, 'K02');
        $totals = CostAndQuotePolicy::calculateQuoteTotals($lines, $tariff, $k02);

        $maxRevRow = DB::selectOne(
            'SELECT COALESCE(MAX(revision), 0) AS max_rev FROM costs.quote WHERE wo_id = ?::uuid',
            [$woId]
        );
        $nextRev = ((int) ($maxRevRow->max_rev ?? 0)) + 1;

        $row = DB::selectOne(
            'INSERT INTO costs.quote (client_id, site_id, wo_id, revision, amount, basis, fee, state, scope, currency)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?)
             RETURNING id, wo_id, revision, state, basis, fee, amount',
            [
                (string) $wo->client_id,
                (string) $wo->site_id,
                $woId,
                $nextRev,
                $totals['amount_idr'],
                $totals['basis_idr'],
                $totals['fee_idr'],
                'draft',
                $scope,
                $currency,
            ]
        );

        foreach ($lines as $line) {
            DB::insert(
                'INSERT INTO costs.line (client_id, site_id, quote_id, label, qty, unit, unit_price)
                 VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?::numeric, ?, ?::numeric)',
                [
                    (string) $wo->client_id,
                    (string) $wo->site_id,
                    (string) $row->id,
                    $line['description'],
                    $line['quantity'],
                    $line['unit'],
                    $line['unit_price'],
                ]
            );
        }

        return $this->mapQuoteRow($row);
    }

    /**
     * Proyeksi aman tanpa pernah mengembalikan biaya internal (costs.rap / margin).
     *
     * @return array<string, mixed>
     */
    public function getQuote(string $quoteId): array
    {
        $row = DB::selectOne(
            'SELECT id, wo_id, revision, state, basis, fee, amount FROM costs.quote WHERE id = ?::uuid',
            [$quoteId]
        );
        if ($row === null) {
            throw ProblemException::notFound('RAB tidak ditemukan dalam cakupan mandat Anda.');
        }

        return $this->mapQuoteRow($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function sendQuote(MandateContext $mandate, string $quoteId, int $baseRevision): array
    {
        $q = DB::selectOne(
            'SELECT id, wo_id, site_id, revision, state, basis, fee, amount FROM costs.quote WHERE id = ?::uuid FOR UPDATE',
            [$quoteId]
        );
        if ($q === null) {
            throw ProblemException::notFound('RAB tidak ditemukan.');
        }
        if ((string) $q->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('RAB berada di luar lokasi mandat.');
        }
        if ((int) $q->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi RAB sudah berubah.', (int) $q->revision);
        }
        if (! in_array((string) $q->state, ['draft', 'review'], true)) {
            throw ProblemException::conflict('INVALID_STATE', 'Hanya RAB berstatus draft atau review yang dapat dirilis.');
        }

        $row = DB::selectOne(
            'UPDATE costs.quote SET state = ? WHERE id = ?::uuid RETURNING id, wo_id, revision, state, basis, fee, amount',
            ['awaiting_client', $quoteId]
        );

        return $this->mapQuoteRow($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function recordClientDecision(
        MandateContext $mandate,
        string $quoteId,
        int $baseRevision,
        string $decision,
        int $amountIdr,
        string $proofId,
        string $channel,
        string $decidedAt,
    ): array {
        $q = DB::selectOne(
            'SELECT id, client_id, site_id, wo_id, revision, state, amount, superseded_by FROM costs.quote WHERE id = ?::uuid FOR UPDATE',
            [$quoteId]
        );
        if ($q === null) {
            throw ProblemException::notFound('RAB tidak ditemukan.');
        }
        if ((string) $q->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('RAB berada di luar lokasi mandat.');
        }
        if ((int) $q->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi RAB sudah berubah.', (int) $q->revision);
        }
        if ($q->superseded_by !== null || ! in_array((string) $q->state, ['awaiting_client', 'awaiting_internal'], true)) {
            throw ProblemException::conflict('INVALID_STATE', 'RAB tidak berada dalam status menunggu keputusan klien.');
        }

        CostAndQuotePolicy::assertClientApprovalCeiling($mandate->ceiling, $amountIdr);
        if ($amountIdr !== (int) $q->amount) {
            throw ProblemException::conflict('AMOUNT_MISMATCH', 'Nominal keputusan tidak sesuai dengan total RAB.');
        }

        $approved = $decision === 'approved';
        $ap = DB::selectOne(
            'INSERT INTO costs.approval (client_id, site_id, quote_id, mandate_id, kind, amount, approved, proof_id, channel, decided_at)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?::uuid, ?, ?::timestamptz)
             RETURNING id, quote_id',
            [
                (string) $q->client_id,
                (string) $q->site_id,
                $quoteId,
                $mandate->mandateId,
                'client_portal',
                $amountIdr,
                $approved ? 'true' : 'false',
                $proofId,
                $channel,
                $decidedAt,
            ]
        );

        $nextState = match ($decision) {
            'approved' => 'awaiting_internal',
            'rejected' => 'rejected',
            default => 'review',
        };
        DB::update('UPDATE costs.quote SET state = ? WHERE id = ?::uuid', [$nextState, $quoteId]);

        return [
            'id' => (string) $ap->id,
            'quote_id' => (string) $ap->quote_id,
            'decision' => $decision,
            'revision' => (int) $q->revision,
        ];
    }

    /**
     * Mencatat bukti persetujuan eksternal (OP/TP/PK) tanpa mengubah state costs.quote secara langsung
     * agar OP/TP tidak memerlukan izin UPDATE costs.quote; verifikasi akhir dilakukan FK melalui verifyDecision.
     *
     * @return array{id: string, state: string, revision: int}
     */
    public function recordExternalProof(
        MandateContext $mandate,
        string $quoteId,
        int $baseRevision,
        string $channel,
        int $amountIdr,
        string $decidedAt,
        string $proofId,
        string $decision,
    ): array {
        $q = DB::selectOne(
            'SELECT id, client_id, site_id, revision, state, amount, superseded_by FROM costs.quote WHERE id = ?::uuid',
            [$quoteId]
        );
        if ($q === null) {
            throw ProblemException::notFound('RAB tidak ditemukan.');
        }
        if ((string) $q->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('RAB berada di luar lokasi mandat.');
        }
        if ((int) $q->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi RAB sudah berubah.', (int) $q->revision);
        }
        if ($q->superseded_by !== null || in_array((string) $q->state, ['rejected', 'superseded'], true)) {
            throw ProblemException::conflict('INVALID_STATE', 'Versi RAB tidak lagi dapat menerima bukti persetujuan.');
        }

        if ($mandate->roleCode === 'PK') {
            CostAndQuotePolicy::assertClientApprovalCeiling($mandate->ceiling, $amountIdr);
        }

        $approved = $decision === 'approved';
        $ap = DB::selectOne(
            'INSERT INTO costs.approval (client_id, site_id, quote_id, mandate_id, kind, amount, approved, proof_id, channel, decided_at)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?::uuid, ?, ?::timestamptz)
             RETURNING id',
            [
                (string) $q->client_id,
                (string) $q->site_id,
                $quoteId,
                $mandate->mandateId,
                'external_evidence',
                $amountIdr,
                $approved ? 'true' : 'false',
                $proofId,
                $channel,
                $decidedAt,
            ]
        );

        return [
            'id' => (string) $ap->id,
            'state' => 'recorded',
            'revision' => (int) $q->revision,
        ];
    }

    /**
     * Memverifikasi bukti keputusan (RAB04), merilis costs.quote ke 'cleared' + decision_ref,
     * dan menerbitkan satu fin.obligation per WO ('deposit' bila tercakup fin.wallet_site, selain itu 'invoice').
     *
     * @return array<string, mixed>
     */
    public function verifyDecision(
        MandateContext $mandate,
        string $quoteId,
        int $baseRevision,
        string $evidenceId,
        bool $matched,
    ): array {
        $q = DB::selectOne(
            'SELECT id, client_id, site_id, wo_id, revision, state, amount, basis, fee, superseded_by
             FROM costs.quote WHERE id = ?::uuid FOR UPDATE',
            [$quoteId]
        );
        if ($q === null) {
            throw ProblemException::notFound('RAB tidak ditemukan.');
        }
        if ((string) $q->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('RAB berada di luar lokasi mandat.');
        }
        if ((int) $q->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi RAB sudah berubah.', (int) $q->revision);
        }
        if ($q->superseded_by !== null || (string) $q->state === 'superseded') {
            throw ProblemException::conflict('QUOTE_SUPERSEDED', 'Versi RAB telah digantikan revisi baru (T10).');
        }

        $ap = DB::selectOne(
            'SELECT id, quote_id, amount, approved, withdrawn_at FROM costs.approval WHERE id = ?::uuid',
            [$evidenceId]
        );
        if ($ap === null || (string) $ap->quote_id !== $quoteId || $ap->withdrawn_at !== null) {
            throw ProblemException::notFound('Bukti persetujuan tidak ditemukan untuk RAB ini.');
        }

        if (! $matched) {
            $nextState = (bool) $ap->approved ? 'review' : 'rejected';
            $row = DB::selectOne(
                'UPDATE costs.quote SET state = ? WHERE id = ?::uuid RETURNING id, wo_id, revision, state, basis, fee, amount',
                [$nextState, $quoteId]
            );

            return $this->mapQuoteRow($row);
        }

        if (! (bool) $ap->approved || (int) $ap->amount !== (int) $q->amount) {
            throw ProblemException::conflict(
                'APPROVAL_MISMATCH',
                'Bukti persetujuan belum disetujui atau nominalnya tidak sesuai dengan total RAB.'
            );
        }

        $row = DB::selectOne(
            'UPDATE costs.quote SET state = ?, decision_ref = ? WHERE id = ?::uuid
             RETURNING id, wo_id, revision, state, basis, fee, amount',
            ['cleared', 'APR/'.$evidenceId, $quoteId]
        );

        // Pastikan satu fin.obligation per WO: 'deposit' jika outlet/terms terhubung ke fin.wallet_site
        $existingOb = DB::selectOne('SELECT id FROM fin.obligation WHERE wo_id = ?::uuid', [(string) $q->wo_id]);
        if ($existingOb === null) {
            $hasWallet = DB::selectOne(
                'SELECT ws.id FROM field.wo w
                 JOIN nr.coverage cv ON cv.id = w.coverage_id
                 JOIN fin.wallet_site ws ON ws.site_id = w.site_id
                   AND ws.terms_id = cv.terms_id
                   AND ws.contract_id = cv.contract_id
                 WHERE w.id = ?::uuid',
                [(string) $q->wo_id]
            );
            $method = $hasWallet !== null ? 'deposit' : 'invoice';
            DB::insert(
                'INSERT INTO fin.obligation (client_id, site_id, wo_id, source_key, method)
                 VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?)
                 ON CONFLICT (wo_id) DO NOTHING',
                [(string) $q->client_id, (string) $q->site_id, (string) $q->wo_id, 'WO/'.$q->wo_id, $method]
            );
        }

        return $this->mapQuoteRow($row);
    }

    /**
     * Membuat revisi baru RAB (T10): versi lama ditandai 'superseded',
     * versi baru dibuat dengan decision_ref NULL dan status 'review' tanpa mewarisi persetujuan lama.
     *
     * @param  list<array{description: string, unit: string, quantity: string, unit_price: string}>  $lines
     * @return array<string, mixed>
     */
    public function reviseQuote(
        MandateContext $mandate,
        string $quoteId,
        int $baseRevision,
        array $lines,
        string $scope,
    ): array {
        $old = DB::selectOne(
            'SELECT id, client_id, site_id, wo_id, revision, currency, state, superseded_by
             FROM costs.quote WHERE id = ?::uuid FOR UPDATE',
            [$quoteId]
        );
        if ($old === null) {
            throw ProblemException::notFound('RAB tidak ditemukan.');
        }
        if ((string) $old->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('RAB berada di luar lokasi mandat.');
        }
        if ((int) $old->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi RAB sudah berubah.', (int) $old->revision);
        }
        if ($old->superseded_by !== null || (string) $old->state === 'superseded') {
            throw ProblemException::conflict('QUOTE_SUPERSEDED', 'RAB ini sudah digantikan revisi yang lebih baru.');
        }

        $wo = DB::selectOne('SELECT coverage_id FROM field.wo WHERE id = ?::uuid', [(string) $old->wo_id]);
        $tariff = $this->loadActiveTariff($wo !== null && $wo->coverage_id !== null ? (string) $wo->coverage_id : null);
        $k02 = $this->loadActiveSetting((string) $old->client_id, (string) $old->site_id, $wo !== null && $wo->coverage_id !== null ? (string) $wo->coverage_id : null, 'K02');
        $totals = CostAndQuotePolicy::calculateQuoteTotals($lines, $tariff, $k02);

        $maxRevRow = DB::selectOne(
            'SELECT COALESCE(MAX(revision), 0) AS max_rev FROM costs.quote WHERE wo_id = ?::uuid',
            [(string) $old->wo_id]
        );
        $nextRev = ((int) ($maxRevRow->max_rev ?? 0)) + 1;

        $newRow = DB::selectOne(
            'INSERT INTO costs.quote (client_id, site_id, wo_id, revision, amount, basis, fee, state, decision_ref, scope, currency)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?, NULL, ?, ?)
             RETURNING id, wo_id, revision, state, basis, fee, amount',
            [
                (string) $old->client_id,
                (string) $old->site_id,
                (string) $old->wo_id,
                $nextRev,
                $totals['amount_idr'],
                $totals['basis_idr'],
                $totals['fee_idr'],
                'review',
                $scope,
                (string) $old->currency,
            ]
        );

        foreach ($lines as $line) {
            DB::insert(
                'INSERT INTO costs.line (client_id, site_id, quote_id, label, qty, unit, unit_price)
                 VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?::numeric, ?, ?::numeric)',
                [
                    (string) $old->client_id,
                    (string) $old->site_id,
                    (string) $newRow->id,
                    $line['description'],
                    $line['quantity'],
                    $line['unit'],
                    $line['unit_price'],
                ]
            );
        }

        DB::update(
            'UPDATE costs.quote SET state = ?, superseded_by = ?::uuid WHERE id = ?::uuid',
            ['superseded', (string) $newRow->id, $quoteId]
        );

        return $this->mapQuoteRow($newRow);
    }

    /**
     * @return array<string, mixed>
     */
    public function reviewRevision(MandateContext $mandate, string $quoteId, int $baseRevision, string $decision): array
    {
        $q = DB::selectOne(
            'SELECT id, site_id, revision, state, amount, superseded_by FROM costs.quote WHERE id = ?::uuid FOR UPDATE',
            [$quoteId]
        );
        if ($q === null) {
            throw ProblemException::notFound('RAB tidak ditemukan.');
        }
        if ((string) $q->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('RAB berada di luar lokasi mandat.');
        }
        if ((int) $q->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi RAB sudah berubah.', (int) $q->revision);
        }
        if ($q->superseded_by !== null || (string) $q->state !== 'review') {
            throw ProblemException::conflict('INVALID_STATE', 'Revisi RAB tidak sedang menunggu peninjauan.');
        }

        if ($mandate->roleCode === 'PK') {
            CostAndQuotePolicy::assertClientApprovalCeiling($mandate->ceiling, (int) $q->amount);
            $nextState = $decision === 'approve' ? 'awaiting_internal' : 'rejected';
        } else {
            $nextState = $decision === 'approve' ? 'awaiting_client' : 'rejected';
        }

        $row = DB::selectOne(
            'UPDATE costs.quote SET state = ? WHERE id = ?::uuid RETURNING id, wo_id, revision, state, basis, fee, amount',
            [$nextState, $quoteId]
        );

        return $this->mapQuoteRow($row);
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function requestMaterials(
        MandateContext $mandate,
        string $woId,
        string $sku,
        string $qty,
        string $unit,
    ): array {
        $wo = DB::selectOne('SELECT id, client_id, site_id FROM field.wo WHERE id = ?::uuid', [$woId]);
        if ($wo === null) {
            throw ProblemException::notFound('Perintah kerja tidak ditemukan.');
        }
        if ((string) $wo->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Perintah kerja berada di luar lokasi mandat.');
        }

        $row = DB::selectOne(
            'INSERT INTO costs.material_request (client_id, site_id, wo_id, requester_id, sku, qty, unit, state, revision)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::numeric, ?, ?, 1)
             RETURNING id, state, revision',
            [(string) $wo->client_id, (string) $wo->site_id, $woId, $mandate->personId, $sku, $qty, $unit, 'requested']
        );

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * Mengecek stok bebas (received + returned - used - damaged - allocated_other_wos).
     *
     * @return array{id: string, state: string, revision: int}
     */
    public function checkStock(MandateContext $mandate, string $materialId, int $baseRevision): array
    {
        $req = DB::selectOne(
            'SELECT id, client_id, site_id, wo_id, sku, unit, qty, state, revision
             FROM costs.material_request WHERE id = ?::uuid FOR UPDATE',
            [$materialId]
        );
        if ($req === null) {
            throw ProblemException::notFound('Permintaan material tidak ditemukan.');
        }
        if ((string) $req->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Permintaan material berada di luar lokasi mandat.');
        }
        if ((int) $req->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi permintaan material sudah berubah.', (int) $req->revision);
        }

        $moveRows = DB::select(
            'SELECT movement, qty::text AS qty FROM costs.stock_move
             WHERE client_id = ?::uuid AND site_id = ?::uuid AND sku = ? AND unit = ?',
            [(string) $req->client_id, (string) $req->site_id, (string) $req->sku, (string) $req->unit]
        );
        $moves = array_map(
            static fn ($r): array => ['movement' => (string) $r->movement, 'qty' => (string) $r->qty],
            $moveRows
        );

        $allocRows = DB::select(
            'SELECT allocated_qty::text AS qty FROM costs.material_request
             WHERE client_id = ?::uuid AND site_id = ?::uuid AND sku = ? AND unit = ?
               AND state = ? AND id <> ?::uuid',
            [(string) $req->client_id, (string) $req->site_id, (string) $req->sku, (string) $req->unit, 'allocated', $materialId]
        );
        $allocs = array_map(static fn ($r): string => (string) $r->qty, $allocRows);

        $freeScaled4 = CostAndQuotePolicy::computeFreeStockScaled4($moves, $allocs);
        $reqScaled4 = CostAndQuotePolicy::decimalToScaled4((string) $req->qty, 'qty');

        $enough = CostAndQuotePolicy::cmpUint($freeScaled4, $reqScaled4) >= 0;
        $nextState = $enough ? 'allocated' : 'insufficient_stock';
        $allocQty = $enough ? (string) $req->qty : '0';
        $newRev = ((int) $req->revision) + 1;

        $row = DB::selectOne(
            'UPDATE costs.material_request
             SET state = ?, allocated_qty = ?::numeric, checked_by = ?::uuid, revision = ?
             WHERE id = ?::uuid
             RETURNING id, state, revision',
            [$nextState, $allocQty, $mandate->mandateId, $newRev, $materialId]
        );

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function createPurchase(
        MandateContext $mandate,
        string $woId,
        string $quoteId,
        int $amountIdr,
        string $description,
        string $fundSource,
    ): array {
        $q = DB::selectOne(
            'SELECT id, client_id, site_id, wo_id, state FROM costs.quote WHERE id = ?::uuid',
            [$quoteId]
        );
        if ($q === null || (string) $q->wo_id !== $woId) {
            throw ProblemException::notFound('RAB tidak ditemukan untuk perintah kerja ini.');
        }
        if ((string) $q->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Perintah kerja berada di luar lokasi mandat.');
        }
        if (in_array((string) $q->state, ['rejected', 'superseded'], true)) {
            throw ProblemException::conflict('INVALID_STATE', 'RAB tidak aktif untuk dasar pembelian.');
        }

        $wo = DB::selectOne('SELECT coverage_id FROM field.wo WHERE id = ?::uuid', [$woId]);
        $sumRow = DB::selectOne(
            'SELECT COALESCE(SUM(amount), 0) AS total FROM costs.purchase
             WHERE wo_id = ?::uuid AND state <> ?',
            [$woId, 'rejected']
        );
        $cumulative = ((int) ($sumRow->total ?? 0)) + $amountIdr;
        $i01 = $this->loadActiveSetting(
            (string) $q->client_id,
            (string) $q->site_id,
            $wo !== null && $wo->coverage_id !== null ? (string) $wo->coverage_id : null,
            'I01'
        );

        $state = CostAndQuotePolicy::evaluateDirectPurchaseState($cumulative, $mandate->ceiling, $i01);
        $authId = $state === 'authorized' ? $mandate->mandateId : null;

        $row = DB::selectOne(
            'INSERT INTO costs.purchase (client_id, site_id, wo_id, buyer_id, amount, authorization_id, fund_source, state, revision, description)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?, ?, 1, ?)
             RETURNING id, state, revision',
            [
                (string) $q->client_id,
                (string) $q->site_id,
                $woId,
                $mandate->personId,
                $amountIdr,
                $authId,
                $fundSource,
                $state,
                $description,
            ]
        );

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function decidePurchase(
        MandateContext $mandate,
        string $purchaseId,
        int $baseRevision,
        string $decision,
        string $reason,
        string $proofId,
    ): array {
        $p = DB::selectOne(
            'SELECT id, site_id, buyer_id, amount, state, revision FROM costs.purchase WHERE id = ?::uuid FOR UPDATE',
            [$purchaseId]
        );
        if ($p === null) {
            throw ProblemException::notFound('Pengajuan pembelian tidak ditemukan.');
        }
        if ((string) $p->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Pengajuan pembelian berada di luar lokasi mandat.');
        }
        if ((int) $p->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi pembelian sudah berubah.', (int) $p->revision);
        }
        if ((string) $p->state !== 'awaiting_authorization') {
            throw ProblemException::conflict('INVALID_STATE', 'Pengajuan pembelian tidak sedang menunggu otorisasi.');
        }

        // Pemisahan tugas (R05): pengaju pembelian tidak boleh mengesahkan pembelian sendiri
        TransactionalMandateRunner::assertNoSelfBeneficiaryConflict($mandate, (string) $p->buyer_id);

        if ($decision === 'approve' && $mandate->ceiling !== null && (int) $p->amount > $mandate->ceiling) {
            throw ProblemException::forbidden('Nilai pembelian melampaui plafon otorisasi mandat.', 'CEILING_EXCEEDED');
        }

        $nextState = $decision === 'approve' ? 'approved' : 'rejected';
        $newRev = ((int) $p->revision) + 1;

        $row = DB::selectOne(
            'UPDATE costs.purchase
             SET state = ?, authorization_id = ?::uuid, decision_reason = ?, decision_proof_id = ?::uuid, revision = ?
             WHERE id = ?::uuid
             RETURNING id, state, revision',
            [$nextState, $mandate->mandateId, $reason, $proofId, $newRev, $purchaseId]
        );

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * Mencatat mutasi stok (received|used|damaged|returned) untuk perhitungan stok bebas & audit (BEL03 / BP-09 Uji 09).
     *
     * @return array{id: string, state: string, revision: int}
     */
    public function recordStockMovement(
        MandateContext $mandate,
        string $woId,
        ?string $purchaseId,
        string $movement,
        string $sku,
        string $qty,
        string $unit,
        string $occurredAt,
        string $proofId,
    ): array {
        $wo = DB::selectOne('SELECT id, client_id, site_id FROM field.wo WHERE id = ?::uuid', [$woId]);
        if ($wo === null) {
            throw ProblemException::notFound('Perintah kerja tidak ditemukan.');
        }
        if ((string) $wo->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Perintah kerja berada di luar lokasi mandat.');
        }

        if ($purchaseId !== null) {
            $pur = DB::selectOne(
                'SELECT id, wo_id FROM costs.purchase WHERE id = ?::uuid',
                [$purchaseId]
            );
            if ($pur === null || (string) $pur->wo_id !== $woId) {
                throw ProblemException::notFound('Referensi pembelian tidak cocok dengan perintah kerja ini.');
            }
        }

        if (in_array($movement, ['used', 'damaged'], true)) {
            $moveRows = DB::select(
                'SELECT movement, qty::text AS qty FROM costs.stock_move
                 WHERE client_id = ?::uuid AND site_id = ?::uuid AND sku = ? AND unit = ?',
                [(string) $wo->client_id, (string) $wo->site_id, $sku, $unit]
            );
            $moves = array_map(
                static fn ($r): array => ['movement' => (string) $r->movement, 'qty' => (string) $r->qty],
                $moveRows
            );
            $available = CostAndQuotePolicy::computeFreeStockScaled4($moves, []);
            $needed = CostAndQuotePolicy::decimalToScaled4($qty, 'quantity');
            if (CostAndQuotePolicy::cmpUint($available, $needed) < 0) {
                throw ProblemException::conflict('INSUFFICIENT_STOCK', 'Mutasi keluar melebihi saldo stok yang tersedia.');
            }
        }

        $row = DB::selectOne(
            'INSERT INTO costs.stock_move (client_id, site_id, wo_id, purchase_id, sku, unit, qty, movement, recipient, occurred_at, proof_id)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?::numeric, ?, ?::uuid, ?::timestamptz, ?::uuid)
             RETURNING id',
            [
                (string) $wo->client_id,
                (string) $wo->site_id,
                $woId,
                $purchaseId,
                $sku,
                $unit,
                $qty,
                $movement,
                $mandate->personId,
                $occurredAt,
                $proofId,
            ]
        );

        return ['id' => (string) $row->id, 'state' => $movement, 'revision' => 1];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadActiveTariff(?string $coverageId): ?array
    {
        if ($coverageId === null) {
            return null;
        }
        $row = DB::selectOne(
            'SELECT t.tariff FROM nr.coverage cv
             JOIN nr.terms t ON t.id = cv.terms_id AND t.client_id = cv.client_id
             WHERE cv.id = ?::uuid',
            [$coverageId]
        );
        if ($row === null || $row->tariff === null) {
            return null;
        }
        $decoded = is_string($row->tariff) ? json_decode($row->tariff, true) : $row->tariff;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadActiveSetting(string $clientId, string $siteId, ?string $coverageId, string $code): ?array
    {
        $row = DB::selectOne(
            'SELECT s.value_json
             FROM nr.setting s
             JOIN iam.parameter p ON p.id = s.parameter_id
             WHERE s.client_id = ?::uuid
               AND s.site_id = ?::uuid
               AND (s.coverage_id IS NULL OR s.coverage_id = ?::uuid)
               AND p.code = ?
               AND s.withdrawn_at IS NULL
               AND s.effective_from <= statement_timestamp()
             ORDER BY (s.coverage_id IS NOT NULL) DESC, s.revision DESC
             LIMIT 1',
            [$clientId, $siteId, $coverageId, $code]
        );
        if ($row === null || $row->value_json === null) {
            return null;
        }
        $decoded = is_string($row->value_json) ? json_decode($row->value_json, true) : $row->value_json;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapQuoteRow(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'wo_id' => (string) $row->wo_id,
            'revision' => (int) $row->revision,
            'state' => (string) $row->state,
            'basis_idr' => (int) $row->basis,
            'fee_idr' => (int) $row->fee,
            'amount_idr' => (int) $row->amount,
        ];
    }
}
