<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PDO;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/**
 * Pembuktian Integrasi Nyata Tahap 2 / Sprint 2 (S2-T01 s.d. S2-T07):
 * Mencakup seluruh 49 operasi OpenAPI v1.0.0 Tahap 2 (Field, Costs, Finance)
 * serta T04, T09 (2-koneksi paralel nyata), T10, T11, T14, T19, U10, U12, U13,
 * U16, U17, U22, U24, E03, R05, dan BP-09 Uji 09 pada PostgreSQL 18 RLS (nr_runtime).
 */
final class Sprint2OperationsIntegrationTest extends TestCase
{
    private const CLIENT_A = 'c0000000-1111-4222-8333-000000000001';

    private const BRANCH_C1 = 'b0000000-1111-4222-8333-000000000001';

    private const CONTRACT_A = '40000000-1111-4222-8333-000000000001';

    private const TERMS_S2 = '42000000-1111-4222-8333-000000000001';

    private const SITE_A = 'a0000000-1111-4222-8333-000000000001';

    private const COVERAGE_A = '43000000-1111-4222-8333-000000000001';

    private const WALLET_POOL = '70000000-1111-4222-8333-000000000001';

    private const CB_KAS = '73000000-1111-4222-8333-000000000001';

    private const CB_BANK = '73000000-1111-4222-8333-000000000002';

    // Personel
    private const P_OWTP = '10000000-1111-4222-8333-000000000001';

    private const P_TK = '10000000-1111-4222-8333-000000000008';

    private const P_FL = '10000000-1111-4222-8333-000000000009';

    private const P_FL2 = '10000000-1111-4222-8333-000000000019';

    private const P_OT = '10000000-1111-4222-8333-000000000003';

    // Mandat Tahap 1 yang dibutuhkan (TIK01, TIK05, INT01)
    private const M_KOA_TIK01 = '30000000-1111-4222-8333-000000000011';

    private const M_TP_TIK05 = '30000000-1111-4222-8333-000000000002';

    private const M_TP_INT01 = '31000000-1111-4222-8333-000000000038';

    private const M_PK_INT01 = '31000000-1111-4222-8333-000000000046';

    private const M_TK_INT01 = '31000000-1111-4222-8333-000000000060';

    private const M_KOA_INT01 = '30000000-1111-4222-8333-000000000013';

    // Mandat Tahap 2 (sprint2_field_costs_finance.sql)
    private const M_TP_WO01 = '32000000-1111-4222-8333-000000000001';

    private const M_TP_WO02 = '32000000-1111-4222-8333-000000000002';

    private const M_TP_WO03 = '32000000-1111-4222-8333-000000000003';

    private const M_TP_WO04 = '32000000-1111-4222-8333-000000000004';

    private const M_TP_WO05 = '32000000-1111-4222-8333-000000000005';

    private const M_TP_RAB01 = '32000000-1111-4222-8333-000000000006';

    private const M_TP_RAB02 = '32000000-1111-4222-8333-000000000007';

    private const M_TP_RAB04 = '32000000-1111-4222-8333-000000000008';

    private const M_TP_BEL01 = '32000000-1111-4222-8333-000000000009';

    private const M_OW_RAB02 = '32000000-1111-4222-8333-000000000010';

    private const M_OW_RAB05 = '32000000-1111-4222-8333-000000000011';

    private const M_OW_BEL02 = '32000000-1111-4222-8333-000000000012';

    private const M_TP2_WO04 = '32000000-1111-4222-8333-000000000014';

    private const M_TK_WO01 = '32000000-1111-4222-8333-000000000021';

    private const M_TK_WO03 = '32000000-1111-4222-8333-000000000022';

    private const M_TK_WO04 = '32000000-1111-4222-8333-000000000023';

    private const M_TK_POR02 = '32000000-1111-4222-8333-000000000024';

    private const M_TK_BEL01 = '32000000-1111-4222-8333-000000000025';

    private const M_TK_BEL02 = '32000000-1111-4222-8333-000000000026';

    private const M_TK_BEL03 = '32000000-1111-4222-8333-000000000027';

    private const M_TK_KEU01 = '32000000-1111-4222-8333-000000000028';

    private const M_TK_KEU02 = '32000000-1111-4222-8333-000000000029';

    private const M_FL_WO01 = '32000000-1111-4222-8333-000000000031';

    private const M_FL_WO02 = '32000000-1111-4222-8333-000000000032';

    private const M_FL_WO03 = '32000000-1111-4222-8333-000000000033';

    private const M_FL_INT01 = '32000000-1111-4222-8333-000000000034';

    private const M_FL2_WO02 = '32000000-1111-4222-8333-000000000036';

    private const M_ES_RAB02 = '32000000-1111-4222-8333-000000000041';

    private const M_ES_RAB05 = '32000000-1111-4222-8333-000000000042';

    private const M_GD_BEL01 = '32000000-1111-4222-8333-000000000043';

    private const M_GD_BEL03 = '32000000-1111-4222-8333-000000000044';

    private const M_GD_INT01 = '32000000-1111-4222-8333-000000000045';

    private const M_FK_RAB04 = '32000000-1111-4222-8333-000000000051';

    private const M_FK_DEP01 = '32000000-1111-4222-8333-000000000052';

    private const M_FK_DEP04 = '32000000-1111-4222-8333-000000000053';

    private const M_FK_DEP05 = '32000000-1111-4222-8333-000000000054';

    private const M_FK_KEU02 = '32000000-1111-4222-8333-000000000056';

    private const M_FK_KEU03 = '32000000-1111-4222-8333-000000000057';

    private const M_FK_KEU04 = '32000000-1111-4222-8333-000000000058';

    private const M_FK_INT01 = '32000000-1111-4222-8333-000000000059';

    private const M_OT_DEP01 = '32000000-1111-4222-8333-000000000061';

    private const M_OT_DEP02 = '32000000-1111-4222-8333-000000000062';

    private const M_OT_DEP03 = '32000000-1111-4222-8333-000000000063';

    private const M_OT_DEP04 = '32000000-1111-4222-8333-000000000064';

    private const M_OT_DEP05 = '32000000-1111-4222-8333-000000000065';

    private const M_OT_BEL02 = '32000000-1111-4222-8333-000000000066';

    private const M_OT_KEU01 = '32000000-1111-4222-8333-000000000067';

    private const M_OT_KEU02 = '32000000-1111-4222-8333-000000000068';

    private const M_OT_KEU03 = '32000000-1111-4222-8333-000000000069';

    private const M_OT_KEU04 = '32000000-1111-4222-8333-000000000070';

    private const M_OT_INT01 = '32000000-1111-4222-8333-000000000071';

    private const M_OT2_DEP02 = '32000000-1111-4222-8333-000000000072';

    private const M_KOA_WO05 = '32000000-1111-4222-8333-000000000081';

    private const M_PK_RAB02 = '32000000-1111-4222-8333-000000000082';

    private const M_PK_RAB03 = '32000000-1111-4222-8333-000000000083';

    private const M_PK_RAB05 = '32000000-1111-4222-8333-000000000084';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Config::set('nataraksa.private_disk', 'local');
        Config::set('nataraksa.max_upload_bytes', 1024 * 1024);
        Config::set('nataraksa.auto_dispatch_file_verify', true);
    }

    public function test_field_wo_lifecycle_offers_offline_sync_conflict_qc_and_ticket_closure_lock(): void
    {
        $koa = $this->loginDirect('ko-a@example.invalid');
        $owtp = $this->loginWithMfa('ow-tp@example.invalid');
        $tp2 = $this->loginDirect('tp2@example.invalid');
        $tk = $this->loginDirect('tk@example.invalid');
        $fl = $this->loginDirect('fl@example.invalid');
        $fl2 = $this->loginDirect('fl2@example.invalid');

        // Buat tiket terlebih dahulu
        $ticket = $this->authPost($koa, '/api/v1/tickets', self::M_KOA_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Pompa air utama bising '.Str::random(5),
            'impact' => 'Tekanan air dapur menurun',
        ])->assertStatus(201);
        $ticketId = (string) $ticket->json('id');

        // WO01: createWork, workQueue, getWork, issueWork
        $wo = $this->authPost($owtp, '/api/v1/work-orders', self::M_TP_WO01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'source' => ['kind' => 'ticket', 'id' => $ticketId],
            'scope' => 'Perbaiki bearing pompa utama',
            'criteria' => 'Suara normal & uji aliran lulus',
            'coverage_id' => self::COVERAGE_A,
        ])->assertStatus(201)->assertJsonPath('state', 'draft')->assertJsonPath('revision', 1);
        $woId = (string) $wo->json('id');

        $this->authGet($owtp, '/api/v1/work-orders?site_id='.self::SITE_A, self::M_TP_WO01)
            ->assertStatus(200);
        $this->authGet($owtp, "/api/v1/work-orders/{$woId}", self::M_TP_WO01)
            ->assertStatus(200)
            ->assertJsonPath('ticket_id', $ticketId);

        $this->authPost($owtp, "/api/v1/work-orders/{$woId}/issue", self::M_TP_WO01, (string) Str::uuid(), [
            'base_revision' => 1,
        ])->assertStatus(200)->assertJsonPath('state', 'issued')->assertJsonPath('revision', 2);

        // WO02: Assign ke TK (slot lead) dan FL (slot helper), lalu FL2 (slot cadangan)
        $assignTk = $this->authPost($owtp, "/api/v1/work-orders/{$woId}/assignments", self::M_TP_WO02, (string) Str::uuid(), [
            'base_revision' => 2,
            'person_id' => self::P_TK,
            'slot' => 'lead',
            'leader' => true,
            'fee_idr' => 250000,
        ])->assertStatus(201);
        $assignTkId = (string) $assignTk->json('id');

        $assignFl = $this->authPost($owtp, "/api/v1/work-orders/{$woId}/assignments", self::M_TP_WO02, (string) Str::uuid(), [
            'base_revision' => 3,
            'person_id' => self::P_FL,
            'slot' => 'helper',
            'leader' => false,
            'fee_idr' => 150000,
        ])->assertStatus(201);
        $offerFlId = (string) $assignFl->json('id');

        $assignFl2 = $this->authPost($owtp, "/api/v1/work-orders/{$woId}/assignments", self::M_TP_WO02, (string) Str::uuid(), [
            'base_revision' => 4,
            'person_id' => self::P_FL2,
            'slot' => 'backup',
            'leader' => false,
            'fee_idr' => 120000,
        ])->assertStatus(201);
        $offerFl2Id = (string) $assignFl2->json('id');

        // U09 / isolasi tawaran: FL hanya melihat tawaran sendiri dan belum bisa membuka WO penuh sebelum diterima
        $this->authGet($fl, "/api/v1/work-orders/{$woId}", self::M_FL_WO01)->assertStatus(404);
        $flOffers = $this->authGet($fl, '/api/v1/offers', self::M_FL_WO02)->assertStatus(200);
        $flOfferIds = array_column((array) $flOffers->json('items'), 'id');
        $this->assertContains($offerFlId, $flOfferIds);
        $this->assertNotContains($offerFl2Id, $flOfferIds);

        // FL2 menolak -> masuk daftar revoked_ids pada syncPull; FL menerima tawaran
        $this->authPost($fl2, "/api/v1/offers/{$offerFl2Id}/answer", self::M_FL2_WO02, (string) Str::uuid(), [
            'base_revision' => 1,
            'decision' => 'decline',
            'reason' => 'Bentrok jadwal',
        ])->assertStatus(200)->assertJsonPath('state', 'declined');

        $this->authPost($fl, "/api/v1/offers/{$offerFlId}/answer", self::M_FL_WO02, (string) Str::uuid(), [
            'base_revision' => 1,
            'decision' => 'accept',
        ])->assertStatus(200)->assertJsonPath('state', 'accepted');

        // Kini FL bisa melihat WO penuh
        $this->authGet($fl, "/api/v1/work-orders/{$woId}", self::M_FL_WO01)->assertStatus(200);

        // POR02: syncPull TK memuat WO yang ditugaskan
        $syncRes = $this->authGet($tk, '/api/v1/field/sync', self::M_TK_POR02)->assertStatus(200);
        $this->assertIsArray($syncRes->json('tasks'));
        $this->assertIsArray($syncRes->json('revoked_ids'));

        // Ambil revisi terbaru WO
        $woCur = $this->authGet($owtp, "/api/v1/work-orders/{$woId}", self::M_TP_WO01);
        $revNow = (int) $woCur->json('revision');

        // WO03: saveVisit idempoten (E03) dan konflik revisi (U22)
        $visitProof = $this->uploadUniqueFile($tk, self::M_TK_INT01, 'visit');
        $deviceOp = (string) Str::uuid();
        $visitPayload = [
            'base_revision' => $revNow,
            'assignment_id' => $assignTkId,
            'device_op' => $deviceOp,
            'arrived_at' => '2026-12-27T09:00:00+08:00',
            'worklog' => 'Pembongkaran pompa dimulai',
            'proof_ids' => [$visitProof],
        ];
        $visitKey = (string) Str::uuid();
        $visit1 = $this->authPost($tk, "/api/v1/work-orders/{$woId}/visits", self::M_TK_WO03, $visitKey, $visitPayload)
            ->assertStatus(201)->assertJsonPath('state', 'recorded');
        $visitId = (string) $visit1->json('id');
        $revAfterVisit = (int) $visit1->json('revision');

        // Replay device_op yang sama dengan Idempotency-Key baru tidak menggandakan kunjungan (E03)
        $this->authPost($tk, "/api/v1/work-orders/{$woId}/visits", self::M_TK_WO03, (string) Str::uuid(), $visitPayload)
            ->assertStatus(201)
            ->assertJsonPath('id', $visitId);

        // Stale base_revision -> pending_review (U22)
        $this->authPost($tk, "/api/v1/work-orders/{$woId}/visits", self::M_TK_WO03, (string) Str::uuid(), [
            'base_revision' => 1,
            'assignment_id' => $assignTkId,
            'device_op' => (string) Str::uuid(),
            'arrived_at' => '2026-12-27T10:00:00+08:00',
            'worklog' => 'Draf luring usang',
        ])->assertStatus(201)->assertJsonPath('state', 'pending_review');

        // reschedule
        $reschedProof = $this->uploadUniqueFile($owtp, self::M_TP_INT01, 'resched');
        $resched = $this->authPost($owtp, "/api/v1/work-orders/{$woId}/reschedule", self::M_TP_WO03, (string) Str::uuid(), [
            'base_revision' => $revAfterVisit,
            'reason' => 'Menunggu bearing baru',
            'next_at' => '2026-12-28T09:00:00+08:00',
            'proof_id' => $reschedProof,
        ])->assertStatus(200);
        $revResched = (int) $resched->json('revision');

        // T14: Tiket DILARANG ditutup selama WO belum accepted/cancelled
        $this->authPost($owtp, "/api/v1/tickets/{$ticketId}/closure", self::M_TP_TIK05, (string) Str::uuid(), [
            'base_revision' => 1,
            'reason' => 'Coba tutup lebih awal',
        ])->assertStatus(409)->assertJsonPath('code', 'INCOMPLETE_WORK_ORDERS');

        // WO04: submitQc
        $beforeId = $this->uploadUniqueFile($tk, self::M_TK_INT01, 'before');
        $afterId = $this->uploadUniqueFile($tk, self::M_TK_INT01, 'after');
        $qcSub = $this->authPost($tk, "/api/v1/work-orders/{$woId}/qc-submissions", self::M_TK_WO04, (string) Str::uuid(), [
            'base_revision' => $revResched,
            'visit_ids' => [$visitId],
            'before_ids' => [$beforeId],
            'after_ids' => [$afterId],
            'test_result' => 'Uji aliran 12 L/menit normal',
        ])->assertStatus(201)->assertJsonPath('state', 'qc_pending');
        $revQc = (int) $qcSub->json('revision');

        // Fail-safe I03: QC remote tanpa kebijakan disahkan -> 409 I03_REMOTE_QC_UNSET
        $qcProof = $this->uploadUniqueFile($owtp, self::M_TP_INT01, 'qc-pass');
        $this->authPost($tp2, "/api/v1/work-orders/{$woId}/quality-checks", self::M_TP2_WO04, (string) Str::uuid(), [
            'base_revision' => $revQc,
            'decision' => 'pass',
            'reason' => 'Coba QC remote',
            'proof_id' => $qcProof,
            'mode' => 'remote',
        ])->assertStatus(409)->assertJsonPath('code', 'I03_REMOTE_QC_UNSET');

        // TP2 independen meloloskan QC onsite (mempertahankan revision === $revQc untuk fin.process)
        $this->authPost($tp2, "/api/v1/work-orders/{$woId}/quality-checks", self::M_TP2_WO04, (string) Str::uuid(), [
            'base_revision' => $revQc,
            'decision' => 'pass',
            'reason' => 'Uji onsite sesuai kriteria',
            'proof_id' => $qcProof,
            'mode' => 'onsite',
        ])->assertStatus(200)->assertJsonPath('state', 'awaiting_acceptance')->assertJsonPath('revision', $revQc);

        // WO05: latestQc & receiveWork
        $latestQc = $this->authGet($koa, "/api/v1/work-orders/{$woId}/latest-qc", self::M_KOA_WO05)->assertStatus(200);
        $qcId = (string) $latestQc->json('id');
        $acceptProof = $this->uploadUniqueFile($koa, self::M_KOA_INT01, 'bast-wo');

        $this->authPost($koa, "/api/v1/work-orders/{$woId}/acceptances", self::M_KOA_WO05, (string) Str::uuid(), [
            'base_revision' => $revQc,
            'qc_id' => $qcId,
            'decision' => 'accept',
            'proof_id' => $acceptProof,
        ])->assertStatus(200)->assertJsonPath('state', 'accepted')->assertJsonPath('revision', $revQc);

        // T14: Sekarang WO sudah accepted, tiket boleh ditutup!
        $this->authPost($owtp, "/api/v1/tickets/{$ticketId}/closure", self::M_TP_TIK05, (string) Str::uuid(), [
            'base_revision' => 1,
            'reason' => 'WO telah diserahterimakan dan diterima KO',
        ])->assertStatus(200)->assertJsonPath('state', 'closed');
    }

    public function test_costs_classification_quote_rap_isolation_revision_stock_and_purchases(): void
    {
        $koa = $this->loginDirect('ko-a@example.invalid');
        $owtp = $this->loginWithMfa('ow-tp@example.invalid');
        $es = $this->loginDirect('es@example.invalid');
        $pk = $this->loginWithMfa('pk-a@example.invalid');
        $fk = $this->loginDirect('fk@example.invalid');
        $gd = $this->loginDirect('gd@example.invalid');
        $tk = $this->loginDirect('tk@example.invalid');
        $ot = $this->loginWithMfa('ot@example.invalid');

        // Buat tiket + WO
        $ticketId = (string) $this->authPost($koa, '/api/v1/tickets', self::M_KOA_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Panel listrik trip berulang '.Str::random(5),
            'impact' => 'Area kasir padam',
        ])->assertStatus(201)->json('id');

        $wo = $this->authPost($owtp, '/api/v1/work-orders', self::M_TP_WO01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'source' => ['kind' => 'ticket', 'id' => $ticketId],
            'scope' => 'Ganti MCCB panel utama',
            'criteria' => 'Beban uji stabil',
            'coverage_id' => self::COVERAGE_A,
        ])->assertStatus(201);
        $woId = (string) $wo->json('id');

        // RAB01 (T04): durasi tepat 180 menit tanpa keputusan K01 -> 409 K01_BOUNDARY_DECISION_REQUIRED
        $classProof = $this->uploadUniqueFile($owtp, self::M_TP_INT01, 'classify');
        $this->authPost($owtp, "/api/v1/work-orders/{$woId}/cost-classification", self::M_TP_RAB01, (string) Str::uuid(), [
            'base_revision' => 1,
            'duration_minutes' => 180,
            'uses_parts' => false,
            'reason' => 'Uji batas 180 menit',
            'proof_id' => $classProof,
        ])->assertStatus(409)->assertJsonPath('code', 'K01_BOUNDARY_DECISION_REQUIRED');

        // Durasi 240 menit dengan suku cadang -> billable_corrective (revision naik jadi 2)
        $cls = $this->authPost($owtp, "/api/v1/work-orders/{$woId}/cost-classification", self::M_TP_RAB01, (string) Str::uuid(), [
            'base_revision' => 1,
            'duration_minutes' => 240,
            'uses_parts' => true,
            'reason' => 'Penggantian komponen utama',
            'proof_id' => $classProof,
        ])->assertStatus(200)->assertJsonPath('state', 'billable_corrective');
        $woRev = (int) $cls->json('revision');

        // RAB02: ES menyusun RAB (1.700.000 + fee 20% = 2.040.000)
        $q1 = $this->authPost($es, "/api/v1/work-orders/{$woId}/quotes", self::M_ES_RAB02, (string) Str::uuid(), [
            'base_revision' => $woRev,
            'lines' => [
                ['description' => 'Perbaikan pompa', 'unit' => 'paket', 'quantity' => '1', 'unit_price' => '1700000'],
            ],
            'currency' => 'IDR',
            'scope' => 'MCCB dan instalasi',
        ])->assertStatus(201)
            ->assertJsonPath('basis_idr', 1700000)
            ->assertJsonPath('fee_idr', 340000)
            ->assertJsonPath('amount_idr', 2040000);
        $q1Id = (string) $q1->json('id');

        // T11 / U12: Sisipkan biaya internal (costs.rap) via owner PDO; PK tidak boleh melihatnya di getQuote
        $pdo = $this->ownerPdo();
        $pdo->prepare('INSERT INTO costs.rap (client_id, site_id, quote_id, description, amount) VALUES (?, ?, ?, ?, ?)')
            ->execute([self::CLIENT_A, self::SITE_A, $q1Id, 'Modal internal rahasia', 900000]);

        $pkView = $this->authGet($pk, "/api/v1/quotes/{$q1Id}", self::M_PK_RAB02)->assertStatus(200);
        $this->assertArrayNotHasKey('rap', $pkView->json());
        $this->assertStringNotContainsString('900000', $pkView->getContent());
        $this->assertStringNotContainsString('rahasia', $pkView->getContent());

        // OW release RAB ke klien
        $relProof = $this->uploadUniqueFile($owtp, self::M_TP_INT01, 'rel-quote');
        $this->authPost($owtp, "/api/v1/quotes/{$q1Id}/release", self::M_OW_RAB02, (string) Str::uuid(), [
            'base_revision' => 1,
            'proof_id' => $relProof,
        ])->assertStatus(200)->assertJsonPath('state', 'awaiting_client');

        // RAB03: PK menyetujui (dalam plafon 3.000.000)
        $pkProof = $this->uploadUniqueFile($pk, self::M_PK_INT01, 'pk-approve');
        $ap = $this->authPost($pk, "/api/v1/quotes/{$q1Id}/client-decisions", self::M_PK_RAB03, (string) Str::uuid(), [
            'base_revision' => 1,
            'decision' => 'approved',
            'amount_idr' => 2040000,
            'proof_id' => $pkProof,
            'channel' => 'portal',
            'decided_at' => '2026-12-27T10:00:00+08:00',
            'reason' => 'Setuju sesuai penawaran',
        ])->assertStatus(200)->assertJsonPath('decision', 'approved');
        $apId = (string) $ap->json('id');

        // RAB04: Bukti eksternal (TP) + verifyDecision (FK) -> cleared + fin.obligation deposit
        $extProof = $this->uploadUniqueFile($owtp, self::M_TP_INT01, 'ext-proof');
        $this->authPost($owtp, "/api/v1/quotes/{$q1Id}/approval-evidence", self::M_TP_RAB04, (string) Str::uuid(), [
            'base_revision' => 1,
            'sender_id' => self::P_OWTP,
            'channel' => 'whatsapp',
            'amount_idr' => 2040000,
            'decided_at' => '2026-12-27T10:05:00+08:00',
            'proof_id' => $extProof,
            'decision' => 'approved',
        ])->assertStatus(201);

        $this->authPost($fk, "/api/v1/quotes/{$q1Id}/verification", self::M_FK_RAB04, (string) Str::uuid(), [
            'base_revision' => 1,
            'evidence_id' => $apId,
            'matched' => true,
            'reason' => 'Cocok dengan dokumen portal klien',
        ])->assertStatus(200)->assertJsonPath('state', 'cleared');

        // RAB05 (T10): Revisi RAB menggantikan v1 menjadi superseded; v2 tidak mewarisi persetujuan dan uji U13 plafon PK
        $q2 = $this->authPost($es, "/api/v1/quotes/{$q1Id}/revisions", self::M_ES_RAB05, (string) Str::uuid(), [
            'base_revision' => 1,
            'lines' => [
                ['description' => 'Upgrade panel penuh', 'unit' => 'paket', 'quantity' => '1', 'unit_price' => '3000000'],
            ],
            'scope' => 'Revisi tambah kapasitas panel',
            'reason' => 'Permintaan tambahan daya',
        ])->assertStatus(201)->assertJsonPath('revision', 2)->assertJsonPath('state', 'review')->assertJsonPath('amount_idr', 3600000);
        $q2Id = (string) $q2->json('id');

        $this->authGet($pk, "/api/v1/quotes/{$q1Id}", self::M_PK_RAB02)->assertJsonPath('state', 'superseded');

        // U13: PK plafon 5.000.000 pada RAB05? U13 teruji saat nilai melampaui plafon 3.000.000 pada RAB03 setelah OW melepas v2
        $revProof = $this->uploadUniqueFile($owtp, self::M_TP_INT01, 'rev-review');
        $this->authPost($owtp, "/api/v1/quotes/{$q2Id}/revision-reviews", self::M_OW_RAB05, (string) Str::uuid(), [
            'base_revision' => 2,
            'decision' => 'approve',
            'proof_id' => $revProof,
            'reason' => 'Layak dikirim ke klien',
        ])->assertStatus(200)->assertJsonPath('state', 'awaiting_client');

        // U13: Nominal 3.600.000 > plafon PK RAB03 (3.000.000) -> 403 CEILING_EXCEEDED
        $this->authPost($pk, "/api/v1/quotes/{$q2Id}/client-decisions", self::M_PK_RAB03, (string) Str::uuid(), [
            'base_revision' => 2,
            'decision' => 'approved',
            'amount_idr' => 3600000,
            'proof_id' => $pkProof,
            'channel' => 'portal',
            'decided_at' => '2026-12-27T11:00:00+08:00',
            'reason' => 'Coba melampaui plafon',
        ])->assertStatus(403)->assertJsonPath('code', 'CEILING_EXCEEDED');

        // BEL03 (BP-09 Uji 09): received 5, used 3, damaged 1, returned 1 -> stok bebas = 2
        $sku = 'SKU-MCCB-'.Str::upper(Str::random(5));
        $gdProof = $this->uploadUniqueFile($gd, self::M_GD_INT01, 'stock-move');
        foreach ([['received', '5'], ['used', '3'], ['damaged', '1'], ['returned', '1']] as [$mov, $qty]) {
            $this->authPost($gd, "/api/v1/work-orders/{$woId}/stock-events", self::M_GD_BEL03, (string) Str::uuid(), [
                'movement' => $mov,
                'sku' => $sku,
                'quantity' => $qty,
                'unit' => 'pcs',
                'occurred_at' => '2026-12-27T12:00:00+08:00',
                'proof_id' => $gdProof,
            ])->assertStatus(201);
        }

        // BEL01: Permintaan 2 pcs -> allocated; permintaan 1 pcs berikutnya -> insufficient_stock
        $m1 = $this->authPost($tk, "/api/v1/work-orders/{$woId}/materials", self::M_TK_BEL01, (string) Str::uuid(), [
            'sku' => $sku, 'quantity' => '2', 'unit' => 'pcs',
        ])->assertStatus(201);
        $this->authPost($gd, "/api/v1/materials/{$m1->json('id')}/stock-check", self::M_GD_BEL01, (string) Str::uuid(), [
            'base_revision' => 1,
        ])->assertStatus(200)->assertJsonPath('state', 'allocated');

        $m2 = $this->authPost($tk, "/api/v1/work-orders/{$woId}/materials", self::M_TK_BEL01, (string) Str::uuid(), [
            'sku' => $sku, 'quantity' => '1', 'unit' => 'pcs',
        ])->assertStatus(201);
        $this->authPost($gd, "/api/v1/materials/{$m2->json('id')}/stock-check", self::M_GD_BEL01, (string) Str::uuid(), [
            'base_revision' => 1,
        ])->assertStatus(200)->assertJsonPath('state', 'insufficient_stock');

        // BEL02: TK mengajukan pembelian (I01 unset -> awaiting_authorization), OT menyetujui
        $pur = $this->authPost($tk, "/api/v1/work-orders/{$woId}/purchases", self::M_TK_BEL02, (string) Str::uuid(), [
            'quote_id' => $q2Id,
            'amount_idr' => 450000,
            'description' => 'Kabel NYM 3x2.5',
            'fund_source' => 'kas_kecil',
        ])->assertStatus(201)->assertJsonPath('state', 'awaiting_authorization');
        $purId = (string) $pur->json('id');

        $otProof = $this->uploadUniqueFile($ot, self::M_OT_INT01, 'pur-approve');
        $this->authPost($ot, "/api/v1/purchases/{$purId}/decision", self::M_OT_BEL02, (string) Str::uuid(), [
            'base_revision' => 1,
            'decision' => 'approve',
            'reason' => 'Sesuai kebutuhan lapangan',
            'proof_id' => $otProof,
        ])->assertStatus(200)->assertJsonPath('state', 'approved');
    }

    public function test_finance_deposit_process_invoices_advances_payments_reversals_and_period_close(): void
    {
        $koa = $this->loginDirect('ko-a@example.invalid');
        $owtp = $this->loginWithMfa('ow-tp@example.invalid');
        $tp2 = $this->loginDirect('tp2@example.invalid');
        $es = $this->loginDirect('es@example.invalid');
        $pk = $this->loginWithMfa('pk-a@example.invalid');
        $tk = $this->loginDirect('tk@example.invalid');
        $fk = $this->loginDirect('fk@example.invalid');
        $ot = $this->loginWithMfa('ot@example.invalid');

        // Siapkan WO -> issue -> assign TK -> visit -> submitQc -> QC pass -> accept
        $ticketId = (string) $this->authPost($koa, '/api/v1/tickets', self::M_KOA_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Chiller tidak dingin '.Str::random(5),
            'impact' => 'Penyimpanan bahan baku berisiko',
        ])->assertStatus(201)->json('id');

        $woId = (string) $this->authPost($owtp, '/api/v1/work-orders', self::M_TP_WO01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'source' => ['kind' => 'ticket', 'id' => $ticketId],
            'scope' => 'Servis kompresor chiller',
            'criteria' => 'Suhu 2-4 derajat C stabil',
            'coverage_id' => self::COVERAGE_A,
        ])->assertStatus(201)->json('id');

        $this->authPost($owtp, "/api/v1/work-orders/{$woId}/issue", self::M_TP_WO01, (string) Str::uuid(), ['base_revision' => 1])->assertStatus(200);
        $assignTkId = (string) $this->authPost($owtp, "/api/v1/work-orders/{$woId}/assignments", self::M_TP_WO02, (string) Str::uuid(), [
            'base_revision' => 2, 'person_id' => self::P_TK, 'slot' => 'lead', 'leader' => true,
        ])->assertStatus(201)->json('id');

        $vProof = $this->uploadUniqueFile($tk, self::M_TK_INT01, 'fin-visit');
        $visit = $this->authPost($tk, "/api/v1/work-orders/{$woId}/visits", self::M_TK_WO03, (string) Str::uuid(), [
            'base_revision' => 3, 'assignment_id' => $assignTkId, 'device_op' => (string) Str::uuid(),
            'arrived_at' => '2026-12-27T08:00:00+08:00', 'worklog' => 'Pengisian freon & uji suhu', 'proof_ids' => [$vProof],
        ])->assertStatus(201);
        $visitId = (string) $visit->json('id');
        $woRev = (int) $visit->json('revision');

        // RAB -> release -> PK approve -> FK verifyDecision (obligation = deposit)
        $q = $this->authPost($es, "/api/v1/work-orders/{$woId}/quotes", self::M_ES_RAB02, (string) Str::uuid(), [
            'base_revision' => $woRev,
            'lines' => [['description' => 'Kompresor chiller', 'unit' => 'paket', 'quantity' => '1', 'unit_price' => '1000000']],
            'currency' => 'IDR',
            'scope' => 'Perbaikan chiller',
        ])->assertStatus(201)->assertJsonPath('amount_idr', 1200000);
        $qId = (string) $q->json('id');

        $relProof = $this->uploadUniqueFile($owtp, self::M_TP_INT01, 'fin-rel');
        $this->authPost($owtp, "/api/v1/quotes/{$qId}/release", self::M_OW_RAB02, (string) Str::uuid(), [
            'base_revision' => 1, 'proof_id' => $relProof,
        ])->assertStatus(200);

        $pkProof = $this->uploadUniqueFile($pk, self::M_PK_INT01, 'fin-pk');
        $apId = (string) $this->authPost($pk, "/api/v1/quotes/{$qId}/client-decisions", self::M_PK_RAB03, (string) Str::uuid(), [
            'base_revision' => 1, 'decision' => 'approved', 'amount_idr' => 1200000,
            'proof_id' => $pkProof, 'channel' => 'portal', 'decided_at' => '2026-12-27T08:30:00+08:00', 'reason' => 'OK',
        ])->assertStatus(200)->json('id');

        $this->authPost($fk, "/api/v1/quotes/{$qId}/verification", self::M_FK_RAB04, (string) Str::uuid(), [
            'base_revision' => 1, 'evidence_id' => $apId, 'matched' => true, 'reason' => 'Terverifikasi',
        ])->assertStatus(200)->assertJsonPath('state', 'cleared');

        // DEP01: topup 5.000.000 & confirmTopup oleh OT independen
        $topProof = $this->uploadUniqueFile($fk, self::M_FK_INT01, 'topup-slip');
        $bankRef = 'TRF-'.Str::upper(Str::random(10));
        $credit = $this->authPost($fk, '/api/v1/wallets/'.self::WALLET_POOL.'/credits', self::M_FK_DEP01, (string) Str::uuid(), [
            'site_id' => self::SITE_A, 'amount_idr' => 5000000, 'bank_ref' => $bankRef, 'proof_id' => $topProof,
        ])->assertStatus(201)->assertJsonPath('state', 'pending');
        $creditId = (string) $credit->json('id');

        $otTopProof = $this->uploadUniqueFile($ot, self::M_OT_INT01, 'topup-ok');
        $this->authPost($ot, "/api/v1/credits/{$creditId}/verification", self::M_OT_DEP01, (string) Str::uuid(), [
            'base_revision' => 1, 'decision' => 'approve', 'proof_id' => $otTopProof,
        ])->assertStatus(200)->assertJsonPath('state', 'confirmed');

        $summaryBefore = $this->authGet($fk, '/api/v1/wallets/'.self::WALLET_POOL, self::M_FK_DEP01)->assertStatus(200);
        $bookBefore = (int) $summaryBefore->json('book_idr');
        $this->assertGreaterThanOrEqual(5000000, $bookBefore);

        // DEP02: fin.process('reserve') atomik
        $this->authPost($ot, '/api/v1/wallets/'.self::WALLET_POOL.'/reservations', self::M_OT_DEP02, (string) Str::uuid(), [
            'quote_id' => $qId, 'amount_idr' => 1200000,
        ])->assertStatus(200)->assertJsonPath('operation', 'reserve')->assertJsonPath('amount_idr', 1200000);

        // DEP03: Ubah metode pendanaan saat hold aktif wajib ditolak 409 HOLD_ACTIVE
        $cfProof = $this->uploadUniqueFile($ot, self::M_OT_INT01, 'cf');
        $this->authPost($ot, "/api/v1/work-orders/{$woId}/funding-decisions", self::M_OT_DEP03, (string) Str::uuid(), [
            'base_revision' => 1, 'method' => 'invoice', 'proof_id' => $cfProof, 'decision' => 'approve',
        ])->assertStatus(409)->assertJsonPath('code', 'HOLD_ACTIVE');

        // DEP05: Dilarang menerbitkan invoice atas WO berpendanaan deposit
        $this->authPost($fk, '/api/v1/invoices', self::M_FK_DEP05, (string) Str::uuid(), [
            'site_id' => self::SITE_A, 'kind' => 'repair', 'period_from' => '2026-12-01',
            'period_to' => '2026-12-31', 'due_on' => '2027-01-15', 'source_ids' => [$woId],
        ])->assertStatus(409)->assertJsonPath('code', 'OBLIGATION_IS_DEPOSIT');

        // KEU02: Nota hilang -> exception_pending; I02 belum diset -> 409 I02_EXCEPTION_POLICY_UNSET
        $excSub = $this->authPost($tk, "/api/v1/quotes/{$qId}/receipts", self::M_TK_KEU02, (string) Str::uuid(), [
            'amount_idr' => 1200000, 'exception_reason' => 'Struk kertas basah',
        ])->assertStatus(201)->assertJsonPath('state', 'exception_pending');
        $altFile = $this->uploadUniqueFile($ot, self::M_OT_INT01, 'alt-receipt');
        $this->authPost($ot, "/api/v1/receipts/{$excSub->json('id')}/exception-review", self::M_OT_KEU02, (string) Str::uuid(), [
            'base_revision' => 1, 'decision' => 'approve', 'alternative_file_id' => $altFile, 'reason' => 'Coba tanpa I02',
        ])->assertStatus(409)->assertJsonPath('code', 'I02_EXCEPTION_POLICY_UNSET');

        // KEU02: Nota normal -> duplikat SHA-256 ditolak 409
        $rcProof = $this->uploadUniqueFile($tk, self::M_TK_INT01, 'nota-sah');
        $rcSub = $this->authPost($tk, "/api/v1/quotes/{$qId}/receipts", self::M_TK_KEU02, (string) Str::uuid(), [
            'amount_idr' => 1200000, 'proof_id' => $rcProof,
        ])->assertStatus(201)->assertJsonPath('state', 'pending_verification');
        $this->authPost($tk, "/api/v1/quotes/{$qId}/receipts", self::M_TK_KEU02, (string) Str::uuid(), [
            'amount_idr' => 1200000, 'proof_id' => $rcProof,
        ])->assertStatus(409)->assertJsonPath('code', 'DUPLICATE_RECEIPT');

        // DEP04: verifyReceipt oleh FK
        $this->authPost($fk, "/api/v1/receipts/{$rcSub->json('id')}/verification", self::M_FK_DEP04, (string) Str::uuid(), [
            'base_revision' => 1, 'proof_id' => $rcProof, 'amount_idr' => 1200000,
        ])->assertStatus(201)->assertJsonPath('state', 'verified');

        // Selesaikan QC & acceptance terlebih dahulu agar fin.process('settle') lolos!
        $bId = $this->uploadUniqueFile($tk, self::M_TK_INT01, 'fin-b');
        $aId = $this->uploadUniqueFile($tk, self::M_TK_INT01, 'fin-a');
        $qcSub = $this->authPost($tk, "/api/v1/work-orders/{$woId}/qc-submissions", self::M_TK_WO04, (string) Str::uuid(), [
            'base_revision' => $woRev, 'visit_ids' => [$visitId], 'before_ids' => [$bId], 'after_ids' => [$aId], 'test_result' => 'Suhu 3C stabil',
        ])->assertStatus(201);
        $qcRev = (int) $qcSub->json('revision');

        $qcProof = $this->uploadUniqueFile($owtp, self::M_TP_INT01, 'fin-qc');
        $this->authPost($tp2, "/api/v1/work-orders/{$woId}/quality-checks", self::M_TP2_WO04, (string) Str::uuid(), [
            'base_revision' => $qcRev, 'decision' => 'pass', 'reason' => 'Lulus', 'proof_id' => $qcProof, 'mode' => 'onsite',
        ])->assertStatus(200);
        $qcId = (string) $this->authGet($koa, "/api/v1/work-orders/{$woId}/latest-qc", self::M_KOA_WO05)->json('id');
        $accProof = $this->uploadUniqueFile($koa, self::M_KOA_INT01, 'fin-acc');
        $this->authPost($koa, "/api/v1/work-orders/{$woId}/acceptances", self::M_KOA_WO05, (string) Str::uuid(), [
            'base_revision' => $qcRev, 'qc_id' => $qcId, 'decision' => 'accept', 'proof_id' => $accProof,
        ])->assertStatus(200)->assertJsonPath('state', 'accepted');

        // DEP04: fin.process('settle') atomik
        $this->authPost($ot, '/api/v1/wallets/'.self::WALLET_POOL.'/settlements', self::M_OT_DEP04, (string) Str::uuid(), [
            'quote_id' => $qId, 'amount_idr' => 1200000,
        ])->assertStatus(200)->assertJsonPath('operation', 'settle')->assertJsonPath('amount_idr', 1200000);

        // KEU01: kasbon TK -> disetujui OT
        $adv = $this->authPost($tk, '/api/v1/advances', self::M_TK_KEU01, (string) Str::uuid(), [
            'wo_id' => $woId, 'amount_idr' => 200000, 'due_on' => '2027-01-05', 'purpose' => 'Uang jalan darurat',
        ])->assertStatus(201)->assertJsonPath('state', 'pending');
        $advProof = $this->uploadUniqueFile($ot, self::M_OT_INT01, 'adv-ok');
        $this->authPost($ot, "/api/v1/advances/{$adv->json('id')}/decision", self::M_OT_KEU01, (string) Str::uuid(), [
            'decision' => 'approve', 'proof_id' => $advProof,
        ])->assertStatus(200)->assertJsonPath('state', 'approved');

        // KEU03: Transfer antar rekening berpasangan (-amount/+amount, transfer_ref sama)
        $payProof = $this->uploadUniqueFile($fk, self::M_FK_INT01, 'transfer');
        $pay = $this->authPost($fk, '/api/v1/payments', self::M_FK_KEU03, (string) Str::uuid(), [
            'site_id' => self::SITE_A, 'kind' => 'transfer', 'cashbook_id' => self::CB_BANK,
            'destination_id' => self::CB_KAS, 'amount_idr' => 500000, 'proof_id' => $payProof,
        ])->assertStatus(201)->assertJsonPath('state', 'pending');
        $payDecProof = $this->uploadUniqueFile($ot, self::M_OT_INT01, 'transfer-ok');
        $this->authPost($ot, "/api/v1/payments/{$pay->json('id')}/decision", self::M_OT_KEU03, (string) Str::uuid(), [
            'base_revision' => 1, 'decision' => 'approve', 'proof_id' => $payDecProof,
        ])->assertStatus(200)->assertJsonPath('state', 'approved');

        $pdo = $this->ownerPdo();
        $prRow = $pdo->prepare('SELECT transfer_ref FROM fin.payment_request WHERE id = ?');
        $prRow->execute([(string) $pay->json('id')]);
        $tRef = (string) $prRow->fetchColumn();
        $pairStmt = $pdo->prepare('SELECT SUM(amount) AS net, COUNT(*) AS cnt FROM fin.cash_event WHERE transfer_ref = ?');
        $pairStmt->execute([$tRef]);
        $pair = $pairStmt->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(2, (int) $pair['cnt']);
        $this->assertSame(0, (int) $pair['net']);

        // DEP01 entries + KEU04 correction (jurnal pembalik atas credit entry yang baru dibuat)
        $entries = $this->authGet(
            $fk,
            '/api/v1/wallets/'.self::WALLET_POOL.'/entries?from=2026-01-01&to=2028-12-31',
            self::M_FK_DEP01
        )->assertStatus(200);
        $creditEntryId = (string) $pdo->query("SELECT entry_id FROM fin.credit_request WHERE id = '{$creditId}'")->fetchColumn();
        $this->assertNotEmpty($creditEntryId);
        $this->assertNotEmpty($entries->json('items'));

        $corrProof = $this->uploadUniqueFile($fk, self::M_FK_INT01, 'corr');
        $corr = $this->authPost($fk, "/api/v1/entries/{$creditEntryId}/corrections", self::M_FK_KEU04, (string) Str::uuid(), [
            'reason' => 'Koreksi uji reversal', 'proof_id' => $corrProof,
        ])->assertStatus(201);
        $corrOkProof = $this->uploadUniqueFile($ot, self::M_OT_INT01, 'corr-ok');
        $this->authPost($ot, "/api/v1/corrections/{$corr->json('id')}/decision", self::M_OT_KEU04, (string) Str::uuid(), [
            'base_revision' => 1, 'decision' => 'approve', 'proof_id' => $corrOkProof,
        ])->assertStatus(200)->assertJsonPath('state', 'approved');

        // KEU04 (T19): Rekonsiliasi selisih menolak penutupan; rekonsiliasi cocok berhasil menutup periode
        $recProof = $this->uploadUniqueFile($fk, self::M_FK_INT01, 'rec-bank');
        $recMismatch = $this->authPost($fk, '/api/v1/reconciliations', self::M_FK_KEU04, (string) Str::uuid(), [
            'site_id' => self::SITE_A, 'account_id' => self::CB_BANK, 'account_type' => 'cashbook',
            'through_date' => '2026-12-31', 'observed_idr' => 999999999, 'proof_id' => $recProof,
        ])->assertStatus(201)->assertJsonPath('state', 'discrepancy');

        $closeProof = $this->uploadUniqueFile($ot, self::M_OT_INT01, 'close-cb');
        $this->authPost($ot, "/api/v1/reconciliations/{$recMismatch->json('id')}/close", self::M_OT_KEU04, (string) Str::uuid(), [
            'base_revision' => 1, 'proof_id' => $closeProof,
        ])->assertStatus(409)->assertJsonPath('code', 'RECONCILIATION_DISCREPANCY');

        // Catat saldo kasbook sementara terisolasi agar CB_BANK tetap terbuka untuk pengujian ulang
        $tempCb = (string) Str::uuid();
        $pdo->prepare('INSERT INTO fin.cashbook (id, branch_id, name, kind) VALUES (?, ?, ?, ?)')
            ->execute([$tempCb, self::BRANCH_C1, 'Kas Close '.Str::random(6), 'cash']);
        $recOk = $this->authPost($fk, '/api/v1/reconciliations', self::M_FK_KEU04, (string) Str::uuid(), [
            'site_id' => self::SITE_A, 'account_id' => $tempCb, 'account_type' => 'cashbook',
            'through_date' => '2026-12-31', 'observed_idr' => 0, 'proof_id' => $recProof,
        ])->assertStatus(201)->assertJsonPath('state', 'matched');
        $this->authPost($ot, "/api/v1/reconciliations/{$recOk->json('id')}/close", self::M_OT_KEU04, (string) Str::uuid(), [
            'base_revision' => 1, 'proof_id' => $closeProof,
        ])->assertStatus(200)->assertJsonPath('state', 'closed');

        // T19: Pembayaran ke buku kas yang sudah ditutup ditolak 409 PERIOD_CLOSED
        $closedPay = $this->authPost($fk, '/api/v1/payments', self::M_FK_KEU03, (string) Str::uuid(), [
            'site_id' => self::SITE_A, 'kind' => 'incoming', 'cashbook_id' => $tempCb,
            'amount_idr' => 100000, 'proof_id' => $payProof,
        ])->assertStatus(201);
        $this->authPost($ot, "/api/v1/payments/{$closedPay->json('id')}/decision", self::M_OT_KEU03, (string) Str::uuid(), [
            'base_revision' => 1, 'decision' => 'approve', 'proof_id' => $payDecProof,
        ])->assertStatus(409)->assertJsonPath('code', 'PERIOD_CLOSED');
    }

    public function test_t09_parallel_deposit_reservations_cannot_overdraw_wallet(): void
    {
        $pdo = $this->ownerPdo();

        // Buat dompet & dua WO/quote terisolasi bernilai 700.000 dengan saldo 1.000.000 (total diminta 1.400.000 > 1.000.000)
        $walletId = (string) Str::uuid();
        $contractId = (string) Str::uuid();
        $termsId = (string) Str::uuid();
        $coverageId = (string) Str::uuid();
        $wo1 = (string) Str::uuid();
        $wo2 = (string) Str::uuid();
        $q1 = (string) Str::uuid();
        $q2 = (string) Str::uuid();
        $ob1 = (string) Str::uuid();
        $ob2 = (string) Str::uuid();
        $proofId = (string) Str::uuid();

        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO nr.contract (id, client_id, number) VALUES (?, ?, ?)')->execute([$contractId, self::CLIENT_A, 'K-T09-'.Str::random(6)]);
        $pdo->prepare('INSERT INTO nr.terms (id, client_id, contract_id, revision, row_revision, effective_from, signed_ref, tariff, state) VALUES (?, ?, ?, 1, 1, ?, ?, ?, ?)')->execute([$termsId, self::CLIENT_A, $contractId, '2026-01-01', 'T09-SIGN', '{"management_fee_pct":20}', 'active']);
        $pdo->prepare('INSERT INTO nr.coverage (id, client_id, site_id, terms_id, contract_id, state, revision, activated_at) VALUES (?, ?, ?, ?, ?, ?, 1, clock_timestamp())')->execute([$coverageId, self::CLIENT_A, self::SITE_A, $termsId, $contractId, 'active']);
        $pdo->prepare('INSERT INTO fin.wallet (id, client_id, contract_id, site_id, currency, active) VALUES (?, ?, ?, ?, ?, true)')->execute([$walletId, self::CLIENT_A, $contractId, self::SITE_A, 'IDR']);
        $pdo->prepare('INSERT INTO fin.wallet_site (client_id, site_id, contract_id, terms_id, wallet_id, k05_ref) VALUES (?, ?, ?, ?, ?, ?)')->execute([self::CLIENT_A, self::SITE_A, $contractId, $termsId, $walletId, 'T09-K05']);
        $pdo->prepare('INSERT INTO fin.authority (client_id, site_id, wallet_id, mandate_id) VALUES (?, ?, ?, ?)')->execute([self::CLIENT_A, self::SITE_A, $walletId, self::M_OT_DEP02]);
        $pdo->prepare('INSERT INTO docs.file (id, client_id, site_id, object_key, logical_id, revision, sha256, mime, bytes, state, uploader) VALUES (?, ?, ?, ?, ?, 1, ?, ?, 128, ?, ?)')->execute([
            $proofId, self::CLIENT_A, self::SITE_A, 't09/'.Str::uuid().'.bin', (string) Str::uuid(), hash('sha256', Str::random(32)), 'application/octet-stream', 'verified', self::P_OT,
        ]);
        $pdo->prepare('INSERT INTO fin.entry (client_id, site_id, wallet_id, kind, amount, hold_id, proof_id, actor, ref, posted_on) VALUES (?, ?, ?, ?, 1000000, NULL, ?, ?, ?, ?)')->execute([
            self::CLIENT_A, self::SITE_A, $walletId, 'credit', $proofId, self::M_OT_DEP02, 'T09-INIT-'.$walletId, gmdate('Y-m-d'),
        ]);
        $t09TicketId = (string) Str::uuid();
        $pdo->prepare('INSERT INTO svc.ticket (id, client_id, site_id, number, first_report_at, symptom, impact, state, revision) VALUES (?, ?, ?, ?, clock_timestamp(), ?, ?, ?, 1)')->execute([
            $t09TicketId, self::CLIENT_A, self::SITE_A, 'TIK-T09-'.Str::random(5), 'Uji T09', 'Tinggi', 'triaged',
        ]);
        foreach ([[$wo1, $q1, $ob1, 'WO-T09-A'], [$wo2, $q2, $ob2, 'WO-T09-B']] as [$w, $q, $ob, $num]) {
            $pdo->prepare('INSERT INTO field.wo (id, client_id, site_id, number, coverage_id, ticket_id, scope, criteria, state, revision) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)')->execute([$w, self::CLIENT_A, self::SITE_A, $num.'-'.Str::random(4), $coverageId, $t09TicketId, 'T09', 'OK', 'assigned']);
            $pdo->prepare('INSERT INTO costs.quote (id, client_id, site_id, wo_id, revision, amount, basis, fee, state, decision_ref) VALUES (?, ?, ?, ?, 1, 700000, 583333, 116667, ?, ?)')->execute([$q, self::CLIENT_A, self::SITE_A, $w, 'cleared', 'T09-DEC']);
            $pdo->prepare('INSERT INTO fin.obligation (id, client_id, site_id, wo_id, source_key, method) VALUES (?, ?, ?, ?, ?, ?)')->execute([$ob, self::CLIENT_A, self::SITE_A, $w, 'T09-'.$w, 'deposit']);
        }
        $pdo->commit();

        $host = (string) config('database.connections.pgsql.host');
        $port = (string) config('database.connections.pgsql.port');
        $db = (string) config('database.connections.pgsql.database');
        $user = (string) config('database.connections.pgsql.username');
        $pass = (string) config('database.connections.pgsql.password');

        $workerCode = <<<'PHP'
$cfg = json_decode($argv[1], true);
$pdo = new PDO(
    "pgsql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['db']}",
    $cfg['user'],
    $cfg['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
try {
    $pdo->beginTransaction();
    $pdo->exec("SELECT set_config('nr.person', '{$cfg['person']}', true), set_config('nr.mandate', '{$cfg['mandate']}', true)");
    $stmt = $pdo->prepare("SELECT fin.process('reserve', ?::uuid, ?::uuid, ?::uuid, 700000) AS id");
    $stmt->execute([$cfg['req'], $cfg['wallet'], $cfg['quote']]);
    $res = $stmt->fetchColumn();
    $pdo->commit();
    echo json_encode(['ok' => true, 'id' => $res]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    echo json_encode(['ok' => false, 'err' => $e->getMessage()]);
}
PHP;

        $procs = [];
        $pipes = [];
        foreach ([$q1, $q2] as $i => $quoteId) {
            $arg = json_encode([
                'host' => $host, 'port' => $port, 'db' => $db, 'user' => $user, 'pass' => $pass,
                'person' => self::P_OT, 'mandate' => self::M_OT_DEP02,
                'req' => (string) Str::uuid(), 'wallet' => $walletId, 'quote' => $quoteId,
            ]);
            $cmd = [PHP_BINARY, '-r', $workerCode, (string) $arg];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $childPipes);
            $this->assertIsResource($p);
            $procs[$i] = $p;
            $pipes[$i] = $childPipes;
        }

        $results = [];
        foreach ($procs as $i => $p) {
            $stdout = stream_get_contents($pipes[$i][1]);
            fclose($pipes[$i][1]);
            fclose($pipes[$i][2]);
            proc_close($p);
            $results[] = json_decode(trim((string) $stdout), true);
        }

        $okCount = count(array_filter($results, static fn ($r): bool => ($r['ok'] ?? false) === true));
        $failInsufficient = count(array_filter($results, static fn ($r): bool => ($r['ok'] ?? false) === false && str_contains((string) ($r['err'] ?? ''), 'insufficient_balance')));

        $this->assertSame(1, $okCount, 'T09: Tepat 1 reservasi paralel harus berhasil. Output: '.json_encode($results));
        $this->assertSame(1, $failInsufficient, 'T09: Tepat 1 reservasi paralel harus gagal insufficient_balance. Output: '.json_encode($results));

        $bal = $pdo->query("SELECT book, reserved, available FROM fin.balance WHERE id = '{$walletId}'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(1000000, (int) $bal['book']);
        $this->assertSame(700000, (int) $bal['reserved']);
        $this->assertSame(300000, (int) $bal['available']);
    }

    private function ownerPdo(): PDO
    {
        $host = (string) config('database.connections.pgsql.host');
        $port = (string) config('database.connections.pgsql.port');
        $db = (string) config('database.connections.pgsql.database');
        $user = (string) getenv('PGOWNER_USER') ?: 'nr_owner';
        $pass = (string) getenv('PGOWNER_PASSWORD') ?: 'nr_owner_dev_pass';

        return new PDO(
            "pgsql:host={$host};port={$port};dbname={$db}",
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    /**
     * @param  array{session: string, xsrf: string}  $auth
     */
    private function uploadUniqueFile(array $auth, string $mandateId, string $purpose): string
    {
        $pngBytes = (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true
        );
        $file = UploadedFile::fake()->createWithContent("{$purpose}-".Str::random(6).'.png', $pngBytes);
        $resp = $this->withCredentials()
            ->withUnencryptedCookies(['nr_session' => $auth['session'], 'XSRF-TOKEN' => $auth['xsrf']])
            ->withHeaders([
                'X-XSRF-TOKEN' => $auth['xsrf'],
                'X-Mandate-Id' => $mandateId,
                'Idempotency-Key' => (string) Str::uuid(),
            ])
            ->post('/api/v1/files', [
                'site_id' => self::SITE_A,
                'file' => $file,
                'purpose' => 'document',
            ]);
        if ($resp->getStatusCode() !== 201) {
            $this->fail('Upload failed: '.json_encode($resp->json(), JSON_UNESCAPED_SLASHES));
        }

        return (string) $resp->json('id');
    }

    private function fetchXsrfToken(): string
    {
        $resp = $this->get('/sanctum/csrf-cookie');
        $resp->assertStatus(204);

        return $this->extractCookieValue($resp->headers->getCookies(), 'XSRF-TOKEN');
    }

    /**
     * @return array{session: string, xsrf: string}
     */
    private function loginDirect(string $loginKey, string $password = 'password'): array
    {
        $xsrf = $this->fetchXsrfToken();
        $resp = $this->withCredentials()
            ->withUnencryptedCookie('XSRF-TOKEN', $xsrf)
            ->withHeader('X-XSRF-TOKEN', $xsrf)
            ->postJson('/api/v1/auth/login', ['login' => $loginKey, 'password' => $password]);
        $resp->assertStatus(200)->assertJsonPath('state', 'authenticated');

        return [
            'session' => $this->extractCookieValue($resp->headers->getCookies(), 'nr_session'),
            'xsrf' => $this->extractCookieValue($resp->headers->getCookies(), 'XSRF-TOKEN'),
        ];
    }

    /**
     * @return array{session: string, xsrf: string}
     */
    private function loginWithMfa(string $loginKey, string $code = '654321', string $password = 'password'): array
    {
        $xsrf = $this->fetchXsrfToken();
        $loginResp = $this->withCredentials()
            ->withUnencryptedCookie('XSRF-TOKEN', $xsrf)
            ->withHeader('X-XSRF-TOKEN', $xsrf)
            ->postJson('/api/v1/auth/login', ['login' => $loginKey, 'password' => $password]);
        $loginResp->assertStatus(200)->assertJsonPath('state', 'mfa_required');

        $preSession = $this->extractCookieValue($loginResp->headers->getCookies(), 'nr_session');
        $xsrf2 = $this->extractCookieValue($loginResp->headers->getCookies(), 'XSRF-TOKEN');
        $challengeId = (string) $loginResp->json('challenge_id');

        $mfaResp = $this->withCredentials()
            ->withUnencryptedCookies(['nr_session' => $preSession, 'XSRF-TOKEN' => $xsrf2])
            ->withHeader('X-XSRF-TOKEN', $xsrf2)
            ->postJson('/api/v1/auth/mfa', ['challenge_id' => $challengeId, 'code' => $code]);
        $mfaResp->assertStatus(200);

        return [
            'session' => $this->extractCookieValue($mfaResp->headers->getCookies(), 'nr_session'),
            'xsrf' => $this->extractCookieValue($mfaResp->headers->getCookies(), 'XSRF-TOKEN'),
        ];
    }

    /**
     * @param  array{session: string, xsrf: string}  $auth
     * @param  array<string, mixed>  $body
     */
    private function authPost(
        array $auth,
        string $uri,
        string $mandateId,
        string $idempotencyKey,
        array $body,
    ): TestResponse {
        return $this->withCredentials()
            ->withUnencryptedCookies(['nr_session' => $auth['session'], 'XSRF-TOKEN' => $auth['xsrf']])
            ->withHeaders([
                'X-XSRF-TOKEN' => $auth['xsrf'],
                'X-Mandate-Id' => $mandateId,
                'Idempotency-Key' => $idempotencyKey,
            ])
            ->postJson($uri, $body);
    }

    /**
     * @param  array{session: string, xsrf: string}  $auth
     */
    private function authGet(array $auth, string $uri, string $mandateId): TestResponse
    {
        return $this->withUnencryptedCookie('nr_session', $auth['session'])
            ->withHeader('X-Mandate-Id', $mandateId)
            ->get($uri, ['Accept' => 'application/json, application/problem+json, application/octet-stream']);
    }

    /**
     * @param  list<Cookie>  $cookies
     */
    private function extractCookieValue(array $cookies, string $name): string
    {
        foreach ($cookies as $cookie) {
            if ($cookie->getName() === $name) {
                return (string) $cookie->getValue();
            }
        }

        return '';
    }
}
