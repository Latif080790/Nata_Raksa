<?php

declare(strict_types=1);

namespace App\Modules\Finance\Infrastructure;

use App\Modules\Field\Domain\FieldWorkPort;
use App\Modules\Finance\Domain\FinProcessErrorMapper;

use App\Modules\Identity\Application\TransactionalMandateRunner;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PgFinanceRepository
{
    public function __construct(private readonly FieldWorkPort $fieldWork) {}

    /**
     * @return array<string, mixed>
     */
    public function getWalletSummary(string $walletId): array
    {
        $row = DB::selectOne(
            'SELECT w.id, w.currency, b.book, b.reserved, b.available, clock_timestamp() AS as_of
             FROM fin.wallet w
             JOIN fin.balance b ON b.id = w.id
             WHERE w.id = ?::uuid',
            [$walletId]
        );
        if ($row === null) {
            throw ProblemException::notFound('Rekening deposit tidak ditemukan dalam cakupan mandat Anda.');
        }

        return [
            'id' => (string) $row->id,
            'currency' => (string) $row->currency,
            'book_idr' => max(0, (int) $row->book),
            'held_idr' => max(0, (int) $row->reserved),
            'available_idr' => max(0, (int) $row->available),
            'as_of' => $this->toRfc3339((string) $row->as_of),
        ];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, has_more: bool}
     */
    public function queryWalletEntries(
        string $walletId,
        string $fromDate,
        string $toDate,
        ?string $afterTs,
        ?string $afterId,
        int $limit,
    ): array {
        $exists = DB::selectOne('SELECT id FROM fin.wallet WHERE id = ?::uuid', [$walletId]);
        if ($exists === null) {
            throw ProblemException::notFound('Rekening deposit tidak ditemukan dalam cakupan mandat Anda.');
        }

        $sql = 'SELECT id, kind, amount, posted_on::text AS posted_on, ref, created_at
                FROM fin.entry
                WHERE wallet_id = ?::uuid
                  AND posted_on >= ?::date
                  AND posted_on <= ?::date';
        $params = [$walletId, $fromDate, $toDate];
        if ($afterTs !== null && $afterId !== null) {
            $sql .= ' AND (created_at < ?::timestamptz OR (created_at = ?::timestamptz AND id < ?::uuid))';
            $params[] = $afterTs;
            $params[] = $afterTs;
            $params[] = $afterId;
        }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT ?';
        $params[] = $limit + 1;

        $rows = DB::select($sql, $params);
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        $mapped = [];
        foreach ($rows as $row) {
            $signed = (int) $row->amount;
            $mapped[] = [
                'id' => (string) $row->id,
                'kind' => (string) $row->kind,
                'amount_idr' => max(1, abs($signed)),
                'direction' => $signed >= 0 ? 'in' : 'out',
                'posted_on' => (string) $row->posted_on,
                'reference' => (string) $row->ref,
                '_cursor_ts' => (string) $row->created_at,
            ];
        }

        return ['rows' => $mapped, 'has_more' => $hasMore];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function createTopup(
        MandateContext $mandate,
        string $walletId,
        string $siteId,
        int $amountIdr,
        string $bankRef,
        string $proofId,
    ): array {
        $wallet = DB::selectOne('SELECT id, client_id, active FROM fin.wallet WHERE id = ?::uuid', [$walletId]);
        if ($wallet === null) {
            throw ProblemException::notFound('Rekening deposit tidak ditemukan.');
        }
        if (! (bool) $wallet->active) {
            throw ProblemException::conflict('WALLET_INACTIVE', 'Rekening deposit sedang tidak aktif.');
        }

        try {
            $row = DB::selectOne(
                'INSERT INTO fin.credit_request (client_id, site_id, wallet_id, amount, bank_ref, proof_id, requested_by, state, revision)
                 VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, ?::uuid, ?::uuid, ?, 1)
                 RETURNING id, state, revision',
                [(string) $wallet->client_id, $siteId, $walletId, $amountIdr, $bankRef, $proofId, $mandate->personId, 'pending']
            );
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), '23505')) {
                throw ProblemException::conflict('DUPLICATE_BANK_REF', 'Referensi bank untuk isi saldo deposit ini sudah pernah diajukan.');
            }
            throw $e;
        }

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function confirmTopup(
        MandateContext $mandate,
        string $creditId,
        int $baseRevision,
        string $decision,
        string $proofId,
    ): array {
        $req = DB::selectOne(
            'SELECT id, client_id, site_id, wallet_id, amount, requested_by, state, revision
             FROM fin.credit_request WHERE id = ?::uuid FOR UPDATE',
            [$creditId]
        );
        if ($req === null) {
            throw ProblemException::notFound('Pengajuan isi saldo tidak ditemukan.');
        }
        if ((string) $req->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Pengajuan isi saldo berada di luar lokasi mandat.');
        }
        if ((int) $req->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi pengajuan isi saldo sudah berubah.', (int) $req->revision);
        }
        if ((string) $req->state !== 'pending') {
            throw ProblemException::conflict('INVALID_STATE', 'Pengajuan isi saldo sudah diproses.');
        }

        TransactionalMandateRunner::assertNoSelfBeneficiaryConflict($mandate, (string) $req->requested_by);

        $newRev = ((int) $req->revision) + 1;
        if ($decision === 'reject') {
            $row = DB::selectOne(
                'UPDATE fin.credit_request
                 SET state = ?, decided_by = ?::uuid, decision_proof_id = ?::uuid, revision = ?
                 WHERE id = ?::uuid RETURNING id, state, revision',
                ['rejected', $mandate->mandateId, $proofId, $newRev, $creditId]
            );

            return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
        }

        $today = $this->siteLocalDate((string) $req->site_id);
        $this->assertWalletPeriodOpen((string) $req->wallet_id, $today);

        $entry = DB::selectOne(
            'INSERT INTO fin.entry (client_id, site_id, wallet_id, kind, amount, hold_id, proof_id, actor, ref, posted_on)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, NULL, ?::uuid, ?::uuid, ?, ?::date)
             RETURNING id',
            [(string) $req->client_id, (string) $req->site_id, (string) $req->wallet_id, 'credit', (int) $req->amount, $proofId, $mandate->mandateId, 'CR/'.$creditId, $today]
        );

        $row = DB::selectOne(
            'UPDATE fin.credit_request
             SET state = ?, decided_by = ?::uuid, decision_proof_id = ?::uuid, entry_id = ?::uuid, revision = ?
             WHERE id = ?::uuid RETURNING id, state, revision',
            ['confirmed', $mandate->mandateId, $proofId, (string) $entry->id, $newRev, $creditId]
        );

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * Memanggil fungsi atomik fin.process('reserve'|'settle', ...) secara langsung pada PostgreSQL 18
     * di bawah koneksi nr_runtime dan isolasi READ COMMITTED.
     *
     * @return array<string, mixed>
     */
    public function executeDepositProcess(
        string $operation,
        string $requestId,
        string $walletId,
        string $quoteId,
        int $amountIdr,
    ): array {
        try {
            $res = DB::selectOne(
                'SELECT fin.process(?, ?::uuid, ?::uuid, ?::uuid, ?::bigint) AS result_id',
                [$operation, $requestId, $walletId, $quoteId, $amountIdr]
            );
        } catch (QueryException $e) {
            $mapped = FinProcessErrorMapper::fromDatabaseMessage($e->getMessage());
            if ($mapped !== null) {
                throw $mapped;
            }
            throw $e;
        }

        if ($res === null || $res->result_id === null) {
            throw ProblemException::conflict('FIN_PROCESS_EMPTY', 'Fungsi atomik deposit tidak mengembalikan ID bukti.');
        }

        return [
            'proof_id' => (string) $res->result_id,
            'quote_id' => $quoteId,
            'wallet_id' => $walletId,
            'amount_idr' => $amountIdr,
            'operation' => $operation,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function changeFunding(
        MandateContext $mandate,
        string $woId,
        string $method,
        string $decision,
    ): array {
        if (! in_array($method, ['deposit', 'invoice'], true)) {
            throw ProblemException::validation('Metode pendanaan harus deposit atau invoice.');
        }

        $ob = DB::selectOne(
            'SELECT id, site_id, method FROM fin.obligation WHERE wo_id = ?::uuid FOR UPDATE',
            [$woId]
        );
        if ($ob === null) {
            throw ProblemException::notFound('Kewajiban pembiayaan untuk WO ini tidak ditemukan.');
        }
        if ((string) $ob->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Kewajiban berada di luar lokasi mandat.');
        }

        if ($decision === 'reject') {
            return ['id' => (string) $ob->id, 'state' => (string) $ob->method, 'revision' => 1];
        }

        $activeHold = DB::selectOne(
            'SELECT id FROM fin.hold WHERE obligation_id = ?::uuid LIMIT 1',
            [(string) $ob->id]
        );
        if ($activeHold !== null) {
            throw ProblemException::conflict('HOLD_ACTIVE', 'Metode pendanaan tidak dapat diubah karena sudah terdapat cadangan atau pembayaran deposit.');
        }

        DB::update('UPDATE fin.obligation SET method = ? WHERE id = ?::uuid', [$method, (string) $ob->id]);

        return ['id' => (string) $ob->id, 'state' => $method, 'revision' => 1];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function submitReceipt(
        MandateContext $mandate,
        string $quoteId,
        int $amountIdr,
        ?string $proofId,
        ?string $exceptionReason,
    ): array {
        $q = DB::selectOne(
            'SELECT id, client_id, site_id FROM costs.quote WHERE id = ?::uuid',
            [$quoteId]
        );
        if ($q === null) {
            throw ProblemException::notFound('RAB tidak ditemukan.');
        }
        if ((string) $q->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('RAB berada di luar lokasi mandat.');
        }

        $sha256 = null;
        if ($proofId !== null) {
            $file = DB::selectOne(
                'SELECT sha256 FROM docs.file WHERE id = ?::uuid AND client_id = ?::uuid AND site_id = ?::uuid',
                [$proofId, (string) $q->client_id, (string) $q->site_id]
            );
            $sha256 = $file !== null ? (string) $file->sha256 : null;
        }

        $state = $proofId !== null ? 'pending_verification' : 'exception_pending';
        try {
            $row = DB::selectOne(
                'INSERT INTO fin.receipt_submission (client_id, site_id, quote_id, amount, proof_id, proof_sha256, exception_reason, submitted_by, state, revision)
                 VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?, ?, ?::uuid, ?, 1)
                 RETURNING id, state, revision',
                [(string) $q->client_id, (string) $q->site_id, $quoteId, $amountIdr, $proofId, $sha256, $exceptionReason, $mandate->personId, $state]
            );
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), '23505')) {
                throw ProblemException::conflict('DUPLICATE_RECEIPT', 'Berkas nota yang sama (SHA-256 identik) sudah pernah diajukan.');
            }
            throw $e;
        }

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function reviewReceiptException(
        MandateContext $mandate,
        string $receiptSubmissionId,
        int $baseRevision,
        string $decision,
        string $alternativeFileId,
        string $reason,
    ): array {
        $sub = DB::selectOne(
            'SELECT id, client_id, site_id, state, revision FROM fin.receipt_submission WHERE id = ?::uuid FOR UPDATE',
            [$receiptSubmissionId]
        );
        if ($sub === null) {
            throw ProblemException::notFound('Pengajuan pengecualian nota tidak ditemukan.');
        }
        if ((string) $sub->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Pengajuan nota berada di luar lokasi mandat.');
        }
        if ((int) $sub->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi pengajuan nota sudah berubah.', (int) $sub->revision);
        }
        if ((string) $sub->state !== 'exception_pending') {
            throw ProblemException::conflict('INVALID_STATE', 'Pengajuan nota tidak sedang menunggu tinjauan pengecualian.');
        }

        // Fail-safe I02: kebijakan pengecualian nota hilang wajib ditetapkan terlebih dahulu
        $i02 = $this->loadActiveSetting((string) $sub->client_id, (string) $sub->site_id, 'I02');
        if ($i02 === null) {
            throw ProblemException::conflict(
                'I02_EXCEPTION_POLICY_UNSET',
                'Kebijakan pengecualian nota hilang (I02) belum ditetapkan pada pengaturan aktif.'
            );
        }

        $newRev = ((int) $sub->revision) + 1;
        if ($decision === 'reject') {
            $row = DB::selectOne(
                'UPDATE fin.receipt_submission
                 SET state = ?, exception_reviewed_by = ?::uuid, exception_reason_decision = ?, revision = ?
                 WHERE id = ?::uuid RETURNING id, state, revision',
                ['rejected', $mandate->mandateId, $reason, $newRev, $receiptSubmissionId]
            );

            return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
        }

        $file = DB::selectOne(
            'SELECT sha256 FROM docs.file WHERE id = ?::uuid AND client_id = ?::uuid AND site_id = ?::uuid',
            [$alternativeFileId, (string) $sub->client_id, (string) $sub->site_id]
        );
        $sha256 = $file !== null ? (string) $file->sha256 : null;

        try {
            $row = DB::selectOne(
                'UPDATE fin.receipt_submission
                 SET state = ?, proof_id = ?::uuid, proof_sha256 = ?, exception_reviewed_by = ?::uuid, exception_reason_decision = ?, revision = ?
                 WHERE id = ?::uuid RETURNING id, state, revision',
                ['pending_verification', $alternativeFileId, $sha256, $mandate->mandateId, $reason, $newRev, $receiptSubmissionId]
            );
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), '23505')) {
                throw ProblemException::conflict('DUPLICATE_RECEIPT', 'Bukti pengganti sudah pernah digunakan pada pengajuan nota lain.');
            }
            throw $e;
        }

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function verifyReceipt(
        MandateContext $mandate,
        string $receiptSubmissionId,
        int $baseRevision,
        string $proofId,
        int $amountIdr,
    ): array {
        $sub = DB::selectOne(
            'SELECT id, client_id, site_id, quote_id, amount, proof_id, state, revision
             FROM fin.receipt_submission WHERE id = ?::uuid FOR UPDATE',
            [$receiptSubmissionId]
        );
        if ($sub === null) {
            throw ProblemException::notFound('Pengajuan nota tidak ditemukan.');
        }
        if ((string) $sub->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Pengajuan nota berada di luar lokasi mandat.');
        }
        if ((int) $sub->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi pengajuan nota sudah berubah.', (int) $sub->revision);
        }
        if ((string) $sub->state !== 'pending_verification') {
            throw ProblemException::conflict('INVALID_STATE', 'Pengajuan nota belum siap diverifikasi.');
        }
        if ($sub->proof_id === null || strtolower((string) $sub->proof_id) !== strtolower($proofId)) {
            throw ProblemException::conflict('PROOF_MISMATCH', 'Berkas bukti tidak cocok dengan pengajuan nota.');
        }
        if ((int) $sub->amount !== $amountIdr) {
            throw ProblemException::conflict('AMOUNT_MISMATCH', 'Nominal verifikasi tidak cocok dengan pengajuan nota.');
        }

        try {
            $rc = DB::selectOne(
                'INSERT INTO fin.receipt (client_id, site_id, quote_id, proof_id, amount, verified_by, verified_at)
                 VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, clock_timestamp())
                 RETURNING id',
                [(string) $sub->client_id, (string) $sub->site_id, (string) $sub->quote_id, $proofId, $amountIdr, $mandate->mandateId]
            );
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), '23505')) {
                throw ProblemException::conflict('DUPLICATE_RECEIPT', 'RAB atau berkas nota ini sudah pernah diverifikasi.');
            }
            throw $e;
        }

        $newRev = ((int) $sub->revision) + 1;
        DB::update(
            'UPDATE fin.receipt_submission SET state = ?, verified_receipt_id = ?::uuid, revision = ? WHERE id = ?::uuid',
            ['verified', (string) $rc->id, $newRev, $receiptSubmissionId]
        );

        return ['id' => (string) $rc->id, 'state' => 'verified', 'revision' => $newRev];
    }

    /**
     * @param  list<string>  $sourceIds
     * @return array<string, mixed>
     */
    public function prepareInvoice(
        MandateContext $mandate,
        string $siteId,
        ?string $coverageId,
        string $kind,
        string $periodFrom,
        string $periodTo,
        string $dueOn,
        array $sourceIds,
    ): array {
        $total = 0;
        $lines = [];

        if ($kind === 'retainer') {
            if ($coverageId === null) {
                throw ProblemException::validation('Invoice retainer wajib mencantumkan coverage_id.');
            }
            $cv = DB::selectOne(
                'SELECT cv.id, cv.client_id, cv.state, t.tariff
                 FROM nr.coverage cv
                 JOIN nr.terms t ON t.id = cv.terms_id AND t.client_id = cv.client_id
                 WHERE cv.id = ?::uuid AND cv.site_id = ?::uuid',
                [$coverageId, $siteId]
            );
            if ($cv === null) {
                throw ProblemException::notFound('Cakupan kontrak tidak ditemukan.');
            }
            if ((string) $cv->state !== 'active') {
                throw ProblemException::conflict('COVERAGE_NOT_ACTIVE', 'Cakupan kontrak belum aktif (K05).');
            }
            $bast = DB::selectOne(
                'SELECT id FROM assets.handover WHERE coverage_id = ?::uuid AND site_id = ?::uuid AND withdrawn_at IS NULL LIMIT 1',
                [$coverageId, $siteId]
            );
            if ($bast === null) {
                throw ProblemException::conflict('BAST_REQUIRED', 'Invoice retainer tidak dapat diterbitkan sebelum BAST sah tersedia.');
            }
            $tariff = is_string($cv->tariff) ? json_decode($cv->tariff, true) : $cv->tariff;
            $feeIdr = is_array($tariff) && isset($tariff['fee_idr']) ? (int) $tariff['fee_idr'] : 0;
            if ($feeIdr <= 0) {
                throw ProblemException::conflict('TARIFF_FEE_UNSET', 'Tarif retainer pada versi kontrak belum ditetapkan.');
            }
            $total = $feeIdr;
            $lines[] = [
                'obligation_id' => null,
                'wo_id' => null,
                'source_key' => 'RET/'.$coverageId.'/'.$periodFrom,
                'amount' => $feeIdr,
            ];
        } else {
            foreach ($sourceIds as $woId) {
                $ob = DB::selectOne(
                    'SELECT o.id, o.wo_id, o.method, o.source_key
                     FROM fin.obligation o
                     WHERE (o.wo_id = ?::uuid OR o.id = ?::uuid) AND o.site_id = ?::uuid',
                    [$woId, $woId, $siteId]
                );
                if ($ob === null) {
                    throw ProblemException::notFound('Kewajiban tagihan tidak ditemukan.');
                }
                if ((string) $ob->method !== 'invoice') {
                    throw ProblemException::conflict(
                        'OBLIGATION_IS_DEPOSIT',
                        'Kewajiban ini berpendanaan deposit dan dilarang ditagih ulang lewat invoice.'
                    );
                }
                $q = DB::selectOne(
                    'SELECT amount FROM costs.quote WHERE wo_id = ?::uuid AND state = ? ORDER BY revision DESC LIMIT 1',
                    [(string) $ob->wo_id, 'cleared']
                );
                if ($q === null) {
                    throw ProblemException::conflict('QUOTE_NOT_RELEASED', 'WO belum memiliki RAB berstatus cleared.');
                }
                $amt = (int) $q->amount;
                $total += $amt;
                $lines[] = [
                    'obligation_id' => (string) $ob->id,
                    'wo_id' => (string) $ob->wo_id,
                    'source_key' => 'INVSRC/'.$ob->source_key,
                    'amount' => $amt,
                ];
            }
        }

        $number = 'INV-'.strtoupper(substr(str_replace('-', '', Str::uuid()->toString()), 0, 10));
        $inv = DB::selectOne(
            'INSERT INTO fin.invoice (client_id, site_id, number, coverage_id, kind, period_from, period_to, due_on, total, state, revision)
             VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?, ?::date, ?::date, ?::date, ?, ?, 1)
             RETURNING id, number, kind, due_on::text AS due_on, total, state',
            [$mandate->clientId, $siteId, $number, $coverageId, $kind, $periodFrom, $periodTo, $dueOn, $total, 'draft']
        );

        try {
            foreach ($lines as $line) {
                DB::insert(
                    'INSERT INTO fin.invoice_line (client_id, site_id, invoice_id, obligation_id, wo_id, method, source_key, amount)
                     VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?)',
                    [
                        $mandate->clientId,
                        $siteId,
                        (string) $inv->id,
                        $line['obligation_id'],
                        $line['wo_id'],
                        'invoice',
                        $line['source_key'],
                        $line['amount'],
                    ]
                );
            }
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), '23505')) {
                throw ProblemException::conflict('DUPLICATE_INVOICE_LINE', 'Sumber tagihan sudah pernah dimasukkan ke invoice lain.');
            }
            throw $e;
        }

        return $this->mapInvoiceRow($inv);
    }

    /**
     * @return array<string, mixed>
     */
    public function releaseInvoice(MandateContext $mandate, string $invoiceId, string $decision, string $proofId): array
    {
        $inv = DB::selectOne(
            'SELECT id, site_id, state, revision FROM fin.invoice WHERE id = ?::uuid FOR UPDATE',
            [$invoiceId]
        );
        if ($inv === null) {
            throw ProblemException::notFound('Invoice tidak ditemukan.');
        }
        if ((string) $inv->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Invoice berada di luar lokasi mandat.');
        }
        if ((string) $inv->state !== 'draft') {
            throw ProblemException::conflict('INVALID_STATE', 'Hanya invoice berstatus draft yang dapat dirilis.');
        }

        $nextState = $decision === 'approve' ? 'issued' : 'rejected';
        $row = DB::selectOne(
            'UPDATE fin.invoice
             SET state = ?, verified_by = ?::uuid, verified_proof_id = ?::uuid, verified_at = clock_timestamp(), revision = ?
             WHERE id = ?::uuid
             RETURNING id, number, kind, due_on::text AS due_on, total, state',
            [$nextState, $mandate->mandateId, $proofId, ((int) $inv->revision) + 1, $invoiceId]
        );

        return $this->mapInvoiceRow($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function getInvoice(string $invoiceId): array
    {
        $row = DB::selectOne(
            'SELECT id, number, kind, due_on::text AS due_on, total, state FROM fin.invoice WHERE id = ?::uuid',
            [$invoiceId]
        );
        if ($row === null) {
            throw ProblemException::notFound('Invoice tidak ditemukan dalam cakupan mandat Anda.');
        }

        return $this->mapInvoiceRow($row);
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function createAdvance(
        MandateContext $mandate,
        string $woId,
        int $amountIdr,
        string $dueOn,
        string $purpose,
    ): array {
        $wo = $this->fieldWork->find($woId);
        if ($wo === null) {
            throw ProblemException::notFound('Perintah kerja tidak ditemukan.');
        }
        if ($wo['site_id'] !== $mandate->siteId) {
            throw ProblemException::forbidden('Perintah kerja berada di luar lokasi mandat.');
        }

        $cb = DB::selectOne(
            'SELECT id FROM fin.cashbook WHERE branch_id = ?::uuid ORDER BY created_at ASC LIMIT 1',
            [$mandate->branchId]
        );
        if ($cb === null) {
            throw ProblemException::conflict('CASHBOOK_MISSING', 'Rekening kas cabang belum tersedia.');
        }

        $row = DB::selectOne(
            'INSERT INTO fin.advance_request (client_id, site_id, wo_id, cashbook_id, payee, amount, due_on, purpose, state, revision)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::date, ?, ?, 1)
             RETURNING id, state, revision',
            [$wo['client_id'], $wo['site_id'], $woId, (string) $cb->id, $mandate->personId, $amountIdr, $dueOn, $purpose, 'pending']
        );

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function approveAdvance(
        MandateContext $mandate,
        string $advanceRequestId,
        string $decision,
        string $proofId,
    ): array {
        $req = DB::selectOne(
            'SELECT id, client_id, site_id, wo_id, cashbook_id, payee, amount, due_on::text AS due_on, state, revision
             FROM fin.advance_request WHERE id = ?::uuid FOR UPDATE',
            [$advanceRequestId]
        );
        if ($req === null) {
            throw ProblemException::notFound('Pengajuan kasbon tidak ditemukan.');
        }
        if ((string) $req->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Pengajuan kasbon berada di luar lokasi mandat.');
        }
        if ((string) $req->state !== 'pending') {
            throw ProblemException::conflict('INVALID_STATE', 'Pengajuan kasbon sudah diputuskan.');
        }

        // U17: Otorisator OT dilarang menyetujui kasbon untuk dirinya sendiri
        TransactionalMandateRunner::assertNoSelfBeneficiaryConflict($mandate, (string) $req->payee);

        $newRev = ((int) $req->revision) + 1;
        if ($decision === 'reject') {
            $row = DB::selectOne(
                'UPDATE fin.advance_request
                 SET state = ?, decided_by = ?::uuid, decision_proof_id = ?::uuid, revision = ?
                 WHERE id = ?::uuid RETURNING id, state, revision',
                ['rejected', $mandate->mandateId, $proofId, $newRev, $advanceRequestId]
            );

            return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
        }

        if ($mandate->ceiling !== null && (int) $req->amount > $mandate->ceiling) {
            throw ProblemException::forbidden('Nilai kasbon melampaui plafon mandat OT.', 'CEILING_EXCEEDED');
        }

        $adv = DB::selectOne(
            'INSERT INTO fin.advance (client_id, site_id, wo_id, cashbook_id, payee, amount, due_on, proof_id)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::date, ?::uuid)
             RETURNING id',
            [(string) $req->client_id, (string) $req->site_id, (string) $req->wo_id, (string) $req->cashbook_id, (string) $req->payee, (int) $req->amount, (string) $req->due_on, $proofId]
        );

        $row = DB::selectOne(
            'UPDATE fin.advance_request
             SET state = ?, decided_by = ?::uuid, decision_proof_id = ?::uuid, advance_id = ?::uuid, revision = ?
             WHERE id = ?::uuid RETURNING id, state, revision',
            ['approved', $mandate->mandateId, $proofId, (string) $adv->id, $newRev, $advanceRequestId]
        );

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function createPayment(
        MandateContext $mandate,
        string $siteId,
        string $kind,
        string $cashbookId,
        ?string $destinationId,
        ?string $invoiceId,
        ?string $payableId,
        int $amountIdr,
        string $proofId,
    ): array {
        $cb = DB::selectOne('SELECT id FROM fin.cashbook WHERE id = ?::uuid AND branch_id = ?::uuid', [$cashbookId, $mandate->branchId]);
        if ($cb === null) {
            throw ProblemException::notFound('Rekening kas sumber tidak ditemukan pada cabang Anda.');
        }

        if ($kind === 'transfer') {
            if ($destinationId === null || $destinationId === $cashbookId) {
                throw ProblemException::validation('Transfer internal wajib menyebutkan destination_id yang berbeda dari rekening asal.');
            }
            $dest = DB::selectOne('SELECT id FROM fin.cashbook WHERE id = ?::uuid AND branch_id = ?::uuid', [$destinationId, $mandate->branchId]);
            if ($dest === null) {
                throw ProblemException::notFound('Rekening tujuan transfer tidak ditemukan pada cabang Anda.');
            }
        }

        $row = DB::selectOne(
            'INSERT INTO fin.payment_request (client_id, site_id, kind, cashbook_id, destination_id, invoice_id, payable_id, amount, proof_id, requested_by, state, revision)
             VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?::uuid, ?, 1)
             RETURNING id, state, revision',
            [$mandate->clientId, $siteId, $kind, $cashbookId, $destinationId, $invoiceId, $payableId, $amountIdr, $proofId, $mandate->personId, 'pending']
        );

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function decidePayment(
        MandateContext $mandate,
        string $paymentId,
        int $baseRevision,
        string $decision,
        string $proofId,
    ): array {
        $req = DB::selectOne(
            'SELECT id, client_id, site_id, kind, cashbook_id, destination_id, invoice_id, amount, requested_by, state, revision
             FROM fin.payment_request WHERE id = ?::uuid FOR UPDATE',
            [$paymentId]
        );
        if ($req === null) {
            throw ProblemException::notFound('Pengajuan pembayaran tidak ditemukan.');
        }
        if ((string) $req->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Pengajuan pembayaran berada di luar lokasi mandat.');
        }
        if ((int) $req->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi pengajuan pembayaran sudah berubah.', (int) $req->revision);
        }
        if ((string) $req->state !== 'pending') {
            throw ProblemException::conflict('INVALID_STATE', 'Pengajuan pembayaran sudah diputuskan.');
        }

        TransactionalMandateRunner::assertNoSelfBeneficiaryConflict($mandate, (string) $req->requested_by);

        $newRev = ((int) $req->revision) + 1;
        if ($decision === 'reject') {
            $row = DB::selectOne(
                'UPDATE fin.payment_request
                 SET state = ?, decided_by = ?::uuid, decision_proof_id = ?::uuid, revision = ?
                 WHERE id = ?::uuid RETURNING id, state, revision',
                ['rejected', $mandate->mandateId, $proofId, $newRev, $paymentId]
            );

            return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
        }

        $today = $this->siteLocalDate((string) $req->site_id);
        $this->assertCashbookPeriodOpen((string) $req->cashbook_id, $today);

        $amt = (int) $req->amount;
        $transferRef = null;
        if ((string) $req->kind === 'transfer') {
            $this->assertCashbookPeriodOpen((string) $req->destination_id, $today);
            $transferRef = Str::uuid()->toString();
            DB::insert(
                'INSERT INTO fin.cash_event (client_id, site_id, cashbook_id, invoice_id, kind, amount, transfer_ref, proof_id, authorized_by, booked_on)
                 VALUES (?::uuid, ?::uuid, ?::uuid, NULL, ?, ?, ?::uuid, ?::uuid, ?::uuid, ?::date)',
                [(string) $req->client_id, (string) $req->site_id, (string) $req->cashbook_id, 'transfer_out', -$amt, $transferRef, $proofId, $mandate->mandateId, $today]
            );
            DB::insert(
                'INSERT INTO fin.cash_event (client_id, site_id, cashbook_id, invoice_id, kind, amount, transfer_ref, proof_id, authorized_by, booked_on)
                 VALUES (?::uuid, ?::uuid, ?::uuid, NULL, ?, ?, ?::uuid, ?::uuid, ?::uuid, ?::date)',
                [(string) $req->client_id, (string) $req->site_id, (string) $req->destination_id, 'transfer_in', $amt, $transferRef, $proofId, $mandate->mandateId, $today]
            );
        } elseif ((string) $req->kind === 'incoming') {
            DB::insert(
                'INSERT INTO fin.cash_event (client_id, site_id, cashbook_id, invoice_id, kind, amount, transfer_ref, proof_id, authorized_by, booked_on)
                 VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, NULL, ?::uuid, ?::uuid, ?::date)',
                [(string) $req->client_id, (string) $req->site_id, (string) $req->cashbook_id, $req->invoice_id, 'incoming', $amt, $proofId, $mandate->mandateId, $today]
            );
        } else {
            DB::insert(
                'INSERT INTO fin.cash_event (client_id, site_id, cashbook_id, invoice_id, kind, amount, transfer_ref, proof_id, authorized_by, booked_on)
                 VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, NULL, ?::uuid, ?::uuid, ?::date)',
                [(string) $req->client_id, (string) $req->site_id, (string) $req->cashbook_id, $req->invoice_id, 'outgoing', -$amt, $proofId, $mandate->mandateId, $today]
            );
        }

        $row = DB::selectOne(
            'UPDATE fin.payment_request
             SET state = ?, decided_by = ?::uuid, decision_proof_id = ?::uuid, transfer_ref = ?::uuid, revision = ?
             WHERE id = ?::uuid RETURNING id, state, revision',
            ['approved', $mandate->mandateId, $proofId, $transferRef, $newRev, $paymentId]
        );

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function createCorrection(
        MandateContext $mandate,
        string $entryId,
        string $reason,
        string $proofId,
    ): array {
        $entry = DB::selectOne(
            'SELECT id, client_id, site_id, wallet_id, kind FROM fin.entry WHERE id = ?::uuid',
            [$entryId]
        );
        if ($entry === null) {
            throw ProblemException::notFound('Mutasi deposit tidak ditemukan.');
        }
        if ((string) $entry->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Mutasi deposit berada di luar lokasi mandat.');
        }
        if ((string) $entry->kind === 'reversal') {
            throw ProblemException::conflict('CANNOT_REVERSE_REVERSAL', 'Jurnal pembalik tidak dapat dibalik ulang.');
        }
        $existingRev = DB::selectOne('SELECT id FROM fin.entry WHERE reversal_of = ?::uuid LIMIT 1', [$entryId]);
        if ($existingRev !== null) {
            throw ProblemException::conflict('ALREADY_REVERSED', 'Mutasi deposit ini sudah memiliki jurnal pembalik.');
        }

        $row = DB::selectOne(
            'INSERT INTO fin.correction_request (client_id, site_id, target_entry_id, wallet_id, reason, proof_id, requested_by, state, revision)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?::uuid, ?, 1)
             RETURNING id, state, revision',
            [(string) $entry->client_id, (string) $entry->site_id, $entryId, (string) $entry->wallet_id, $reason, $proofId, $mandate->personId, 'pending']
        );

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function decideCorrection(
        MandateContext $mandate,
        string $correctionId,
        int $baseRevision,
        string $decision,
        string $proofId,
    ): array {
        $req = DB::selectOne(
            'SELECT id, client_id, site_id, target_entry_id, wallet_id, requested_by, state, revision
             FROM fin.correction_request WHERE id = ?::uuid FOR UPDATE',
            [$correctionId]
        );
        if ($req === null) {
            throw ProblemException::notFound('Pengajuan koreksi tidak ditemukan.');
        }
        if ((string) $req->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Pengajuan koreksi berada di luar lokasi mandat.');
        }
        if ((int) $req->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi pengajuan koreksi sudah berubah.', (int) $req->revision);
        }
        if ((string) $req->state !== 'pending') {
            throw ProblemException::conflict('INVALID_STATE', 'Pengajuan koreksi sudah diputuskan.');
        }

        TransactionalMandateRunner::assertNoSelfBeneficiaryConflict($mandate, (string) $req->requested_by);

        $newRev = ((int) $req->revision) + 1;
        if ($decision === 'reject') {
            $row = DB::selectOne(
                'UPDATE fin.correction_request
                 SET state = ?, decided_by = ?::uuid, decision_proof_id = ?::uuid, revision = ?
                 WHERE id = ?::uuid RETURNING id, state, revision',
                ['rejected', $mandate->mandateId, $proofId, $newRev, $correctionId]
            );

            return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
        }

        $today = $this->siteLocalDate((string) $req->site_id);
        $this->assertWalletPeriodOpen((string) $req->wallet_id, $today);

        $orig = DB::selectOne('SELECT id, amount FROM fin.entry WHERE id = ?::uuid', [(string) $req->target_entry_id]);
        if ($orig === null) {
            throw ProblemException::notFound('Mutasi asal tidak ditemukan.');
        }

        try {
            $revEntry = DB::selectOne(
                'INSERT INTO fin.entry (client_id, site_id, wallet_id, kind, amount, hold_id, proof_id, actor, ref, reversal_of, posted_on)
                 VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, NULL, ?::uuid, ?::uuid, ?, ?::uuid, ?::date)
                 RETURNING id',
                [
                    (string) $req->client_id,
                    (string) $req->site_id,
                    (string) $req->wallet_id,
                    'reversal',
                    -((int) $orig->amount),
                    $proofId,
                    $mandate->mandateId,
                    'REV/'.$orig->id,
                    (string) $orig->id,
                    $today,
                ]
            );
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), '23505')) {
                throw ProblemException::conflict('ALREADY_REVERSED', 'Mutasi deposit ini sudah memiliki jurnal pembalik.');
            }
            throw $e;
        }

        $row = DB::selectOne(
            'UPDATE fin.correction_request
             SET state = ?, decided_by = ?::uuid, decision_proof_id = ?::uuid, reversal_entry_id = ?::uuid, revision = ?
             WHERE id = ?::uuid RETURNING id, state, revision',
            ['approved', $mandate->mandateId, $proofId, (string) $revEntry->id, $newRev, $correctionId]
        );

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function createReconciliation(
        MandateContext $mandate,
        string $siteId,
        string $accountId,
        string $accountType,
        string $throughDate,
        int $observedIdr,
        string $proofId,
    ): array {
        if ($accountType === 'wallet') {
            $w = DB::selectOne('SELECT id FROM fin.wallet WHERE id = ?::uuid', [$accountId]);
            if ($w === null) {
                throw ProblemException::notFound('Rekening deposit tidak ditemukan.');
            }
            $bookRow = DB::selectOne(
                'SELECT COALESCE(SUM(amount), 0) AS book FROM fin.entry WHERE wallet_id = ?::uuid AND posted_on <= ?::date',
                [$accountId, $throughDate]
            );
            $walletId = $accountId;
            $cashbookId = null;
        } else {
            $cb = DB::selectOne('SELECT id FROM fin.cashbook WHERE id = ?::uuid AND branch_id = ?::uuid', [$accountId, $mandate->branchId]);
            if ($cb === null) {
                throw ProblemException::notFound('Rekening kas tidak ditemukan pada cabang Anda.');
            }
            $bookRow = DB::selectOne(
                'SELECT COALESCE(SUM(amount), 0) AS book FROM fin.cash_event WHERE cashbook_id = ?::uuid AND booked_on <= ?::date',
                [$accountId, $throughDate]
            );
            $walletId = null;
            $cashbookId = $accountId;
        }

        $book = (int) ($bookRow->book ?? 0);
        $state = $book === $observedIdr ? 'matched' : 'discrepancy';

        $row = DB::selectOne(
            'INSERT INTO fin.reconciliation (client_id, site_id, cashbook_id, wallet_id, through_date, book, observed, reviewer, note, state, revision, proof_id)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::date, ?, ?, ?::uuid, NULL, ?, 1, ?::uuid)
             RETURNING id, state, revision',
            [$mandate->clientId, $siteId, $cashbookId, $walletId, $throughDate, $book, $observedIdr, $mandate->mandateId, $state, $proofId]
        );

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function closePeriod(
        MandateContext $mandate,
        string $reconciliationId,
        int $baseRevision,
        string $proofId,
    ): array {
        $rec = DB::selectOne(
            'SELECT id, site_id, cashbook_id, wallet_id, through_date::text AS through_date, book, observed, state, revision
             FROM fin.reconciliation WHERE id = ?::uuid FOR UPDATE',
            [$reconciliationId]
        );
        if ($rec === null) {
            throw ProblemException::notFound('Catatan rekonsiliasi tidak ditemukan.');
        }
        if ((string) $rec->site_id !== $mandate->siteId) {
            throw ProblemException::forbidden('Catatan rekonsiliasi berada di luar lokasi mandat.');
        }
        if ((int) $rec->revision !== $baseRevision) {
            throw ProblemException::conflict('REVISION_CONFLICT', 'Revisi rekonsiliasi sudah berubah.', (int) $rec->revision);
        }
        if ((string) $rec->state !== 'matched' || (int) $rec->book !== (int) $rec->observed) {
            throw ProblemException::conflict(
                'RECONCILIATION_DISCREPANCY',
                'Periode hanya dapat ditutup apabila saldo buku sama persis dengan saldo observasi (T19).'
            );
        }

        if ($rec->wallet_id !== null) {
            DB::update(
                'UPDATE fin.wallet SET closed_through = GREATEST(COALESCE(closed_through, ?::date), ?::date) WHERE id = ?::uuid',
                [(string) $rec->through_date, (string) $rec->through_date, (string) $rec->wallet_id]
            );
        } elseif ($rec->cashbook_id !== null) {
            DB::update(
                'UPDATE fin.cashbook SET closed_through = GREATEST(COALESCE(closed_through, ?::date), ?::date) WHERE id = ?::uuid',
                [(string) $rec->through_date, (string) $rec->through_date, (string) $rec->cashbook_id]
            );
        }

        $newRev = ((int) $rec->revision) + 1;
        $row = DB::selectOne(
            'UPDATE fin.reconciliation
             SET state = ?, closed_by = ?::uuid, closed_proof_id = ?::uuid, closed_at = clock_timestamp(), revision = ?
             WHERE id = ?::uuid RETURNING id, state, revision',
            ['closed', $mandate->mandateId, $proofId, $newRev, $reconciliationId]
        );

        return ['id' => (string) $row->id, 'state' => (string) $row->state, 'revision' => (int) $row->revision];
    }

    private function siteLocalDate(string $siteId): string
    {
        $row = DB::selectOne(
            'SELECT (clock_timestamp() AT TIME ZONE timezone)::date::text AS today FROM nr.site WHERE id = ?::uuid',
            [$siteId]
        );

        return $row !== null ? (string) $row->today : gmdate('Y-m-d');
    }

    private function assertWalletPeriodOpen(string $walletId, string $date): void
    {
        $row = DB::selectOne(
            'SELECT closed_through::text AS closed_through FROM fin.wallet WHERE id = ?::uuid',
            [$walletId]
        );
        if ($row !== null && $row->closed_through !== null && (string) $row->closed_through >= $date) {
            throw ProblemException::conflict('PERIOD_CLOSED', 'Periode rekening deposit telah ditutup (T19).');
        }
    }

    private function assertCashbookPeriodOpen(string $cashbookId, string $date): void
    {
        $row = DB::selectOne(
            'SELECT closed_through::text AS closed_through FROM fin.cashbook WHERE id = ?::uuid',
            [$cashbookId]
        );
        if ($row !== null && $row->closed_through !== null && (string) $row->closed_through >= $date) {
            throw ProblemException::conflict('PERIOD_CLOSED', 'Periode rekening kas telah ditutup (T19).');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadActiveSetting(string $clientId, string $siteId, string $code): ?array
    {
        $row = DB::selectOne(
            'SELECT s.value_json
             FROM nr.setting s
             JOIN iam.parameter p ON p.id = s.parameter_id
             WHERE s.client_id = ?::uuid
               AND s.site_id = ?::uuid
               AND p.code = ?
               AND s.withdrawn_at IS NULL
               AND s.effective_from <= statement_timestamp()
             ORDER BY s.revision DESC
             LIMIT 1',
            [$clientId, $siteId, $code]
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
    private function mapInvoiceRow(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'number' => (string) $row->number,
            'kind' => (string) $row->kind,
            'due_on' => (string) $row->due_on,
            'total_idr' => (int) $row->total,
            'state' => (string) $row->state,
        ];
    }

    private function toRfc3339(string $pgTs): string
    {
        $dt = new \DateTimeImmutable($pgTs);

        return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
