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
 * Pembuktian Integrasi Nyata Tahap 1 / Sprint 1 (S1-T01 s.d. S1-T06):
 * Mencakup 39 operasi baru (KLI01–KLI03, AUD01–AUD05, AST01–AST04, TIK02–TIK05, SLA01–SLA05)
 * serta skenario U06, U08, T13, T16, T17, E01 (5/8 outlet), BP-04 Uji 04, dan BP-07 Uji 07
 * langsung di atas PostgreSQL 18 RLS dengan peran nr_runtime (NOBYPASSRLS).
 */
final class Sprint1OperationsIntegrationTest extends TestCase
{
    private const CLIENT_A = 'c0000000-1111-4222-8333-000000000001';

    private const CLIENT_B = 'c0000000-1111-4222-8333-000000000002';

    private const BRANCH_C1 = 'b0000000-1111-4222-8333-000000000001';

    private const CONTRACT_A = '40000000-1111-4222-8333-000000000001';

    private const SITE_A = 'a0000000-1111-4222-8333-000000000001';

    private const SITE_B = 'a0000000-1111-4222-8333-000000000002';

    private const SITE_C_FOREIGN = 'a0000000-1111-4222-8333-000000000003';

    private const PILOT_8_SITES = [
        'a0000000-1111-4222-8333-000000000001', // OUT-A
        'a0000000-1111-4222-8333-000000000002', // OUT-B
        'a0000000-1111-4222-8333-000000000004', // OUT-D
        'a0000000-1111-4222-8333-000000000005', // OUT-E
        'a0000000-1111-4222-8333-000000000006', // OUT-F
        'a0000000-1111-4222-8333-000000000007', // OUT-G
        'a0000000-1111-4222-8333-000000000008', // OUT-H
        'a0000000-1111-4222-8333-000000000009', // OUT-I
    ];

    private const TP_AUD05_MANDATES_BY_SITE = [
        'a0000000-1111-4222-8333-000000000001' => '31000000-1111-4222-8333-000000000027',
        'a0000000-1111-4222-8333-000000000002' => '31000000-1111-4222-8333-000000000072',
        'a0000000-1111-4222-8333-000000000004' => '31000000-1111-4222-8333-000000000074',
        'a0000000-1111-4222-8333-000000000005' => '31000000-1111-4222-8333-000000000075',
        'a0000000-1111-4222-8333-000000000006' => '31000000-1111-4222-8333-000000000076',
        'a0000000-1111-4222-8333-000000000007' => '31000000-1111-4222-8333-000000000077',
        'a0000000-1111-4222-8333-000000000008' => '31000000-1111-4222-8333-000000000078',
        'a0000000-1111-4222-8333-000000000009' => '31000000-1111-4222-8333-000000000079',
    ];

    private const SETTING_K05_GRADUAL = '60000000-1111-4222-8333-000000000001';

    private const SETTING_K05_SIMULTANEOUS = '60000000-1111-4222-8333-000000000002';

    private const SETTING_K03_SLA = '60000000-1111-4222-8333-000000000003';

    private const PERSON_OWTP = '10000000-1111-4222-8333-000000000001';

    private const PERSON_KOA = '10000000-1111-4222-8333-000000000011';

    private const MANDATE_OP_KLI01 = '31000000-1111-4222-8333-000000000001';

    private const MANDATE_OP_KLI02 = '31000000-1111-4222-8333-000000000002';

    private const MANDATE_OP_AUD04 = '31000000-1111-4222-8333-000000000004';

    private const MANDATE_OP_AST03 = '31000000-1111-4222-8333-000000000005';

    private const MANDATE_OP_TIK02 = '31000000-1111-4222-8333-000000000006';

    private const MANDATE_OP_TIK04 = '31000000-1111-4222-8333-000000000007';

    private const MANDATE_OP_INT01 = '31000000-1111-4222-8333-000000000010';

    private const MANDATE_OW_KLI02 = '31000000-1111-4222-8333-000000000021';

    private const MANDATE_OW_SLA01 = '31000000-1111-4222-8333-000000000022';

    private const MANDATE_TP_KLI01 = '31000000-1111-4222-8333-000000000023';

    private const MANDATE_TP_AUD02 = '31000000-1111-4222-8333-000000000024';

    private const MANDATE_TP_AUD03 = '31000000-1111-4222-8333-000000000025';

    private const MANDATE_TP_AUD04 = '31000000-1111-4222-8333-000000000026';

    private const MANDATE_TP_AUD05 = '31000000-1111-4222-8333-000000000027';

    private const MANDATE_TP_AST03 = '31000000-1111-4222-8333-000000000030';

    private const MANDATE_TP_AST04 = '31000000-1111-4222-8333-000000000031';

    private const MANDATE_TP_TIK03 = '31000000-1111-4222-8333-000000000033';

    private const MANDATE_TP_TIK05 = '30000000-1111-4222-8333-000000000002';

    private const MANDATE_TP_SLA02 = '31000000-1111-4222-8333-000000000034';

    private const MANDATE_TP_SLA03 = '31000000-1111-4222-8333-000000000035';

    private const MANDATE_TP_SLA04 = '31000000-1111-4222-8333-000000000036';

    private const MANDATE_TP_SLA05 = '31000000-1111-4222-8333-000000000037';

    private const MANDATE_TP_INT01 = '31000000-1111-4222-8333-000000000038';

    private const MANDATE_OWTP_AS_SP_AUD01 = '31000000-1111-4222-8333-000000000039';

    private const MANDATE_TP2_AUD02 = '31000000-1111-4222-8333-000000000040';

    private const MANDATE_TP2_SLA03 = '31000000-1111-4222-8333-000000000041';

    private const MANDATE_PK_KLI02 = '31000000-1111-4222-8333-000000000042';

    private const MANDATE_PK_KLI03 = '31000000-1111-4222-8333-000000000043';

    private const MANDATE_PK_AUD04 = '31000000-1111-4222-8333-000000000044';

    private const MANDATE_PK_SLA01 = '31000000-1111-4222-8333-000000000045';

    private const MANDATE_PK_INT01 = '31000000-1111-4222-8333-000000000046';

    private const MANDATE_SP_AUD01 = '31000000-1111-4222-8333-000000000051';

    private const MANDATE_SP_AUD03 = '31000000-1111-4222-8333-000000000052';

    private const MANDATE_SP_INT01 = '31000000-1111-4222-8333-000000000053';

    private const MANDATE_TK_AST01 = '31000000-1111-4222-8333-000000000054';

    private const MANDATE_TK_AST02 = '31000000-1111-4222-8333-000000000055';

    private const MANDATE_TK_AST04 = '31000000-1111-4222-8333-000000000056';

    private const MANDATE_TK_SLA03 = '31000000-1111-4222-8333-000000000058';

    private const MANDATE_TK_INT01 = '31000000-1111-4222-8333-000000000060';

    private const MANDATE_KOA_TIK01 = '30000000-1111-4222-8333-000000000011';

    private const MANDATE_KOA_INT01 = '30000000-1111-4222-8333-000000000013';

    private const MANDATE_KOA_KLI01 = '31000000-1111-4222-8333-000000000061';

    private const MANDATE_KOA_KLI03 = '31000000-1111-4222-8333-000000000062';

    private const MANDATE_KOA_AST02 = '31000000-1111-4222-8333-000000000063';

    private const MANDATE_KOA_AST04 = '31000000-1111-4222-8333-000000000064';

    private const MANDATE_KOA_SLA02 = '31000000-1111-4222-8333-000000000065';

    private const MANDATE_KOA_SLA05 = '31000000-1111-4222-8333-000000000066';

    private const MANDATE_MKA_KLI01 = '31000000-1111-4222-8333-000000000067';

    private const MANDATE_KOB_TIK01 = '30000000-1111-4222-8333-000000000021';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Config::set('nataraksa.private_disk', 'local');
        Config::set('nataraksa.max_upload_bytes', 1024 * 1024);
        Config::set('nataraksa.auto_dispatch_file_verify', true);
        Config::set('nataraksa.whatsapp_verify_token', 'nr_wa_verify_dev_token');
        Config::set('nataraksa.whatsapp_app_secret', 'nr_wa_hmac_dev_secret');
    }

    public function test_kli01_kli02_kli03_sites_versioned_contracts_dual_signature_and_incidental_orders(): void
    {
        $op = $this->loginDirect('op@example.invalid');
        $ow = $this->loginWithMfa('ow-tp@example.invalid');
        $pk = $this->loginWithMfa('pk-a@example.invalid');
        $koa = $this->loginDirect('ko-a@example.invalid');
        $mka = $this->loginDirect('mk-a@example.invalid');

        // KLI01: KO A hanya melihat OUT-A (1 item), MK A melihat OUT-A & OUT-B (2 item)
        $this->authGet($koa, '/api/v1/sites', self::MANDATE_KOA_KLI01)
            ->assertStatus(200)
            ->assertJsonCount(1, 'items');
        $this->authGet($mka, '/api/v1/sites', self::MANDATE_MKA_KLI01)
            ->assertStatus(200)
            ->assertJsonCount(2, 'items');

        // KLI01: OP ditolak mendaftarkan outlet pada klien asing K-B -> 403
        $this->authPost($op, '/api/v1/sites', self::MANDATE_OP_KLI01, (string) Str::uuid(), [
            'client_id' => self::CLIENT_B,
            'branch_id' => self::BRANCH_C1,
            'name' => 'Outlet Ilegal K-B',
            'code' => 'OUT-ILEGAL-'.Str::upper(Str::random(4)),
            'address' => 'Jl. Asing',
            'zone' => 'DPS-SEL',
            'timezone' => 'Asia/Makassar',
            'locale' => 'id_ID',
            'contact' => ['channel' => 'whatsapp', 'value' => '+628110000001'],
            'access_hours' => '08:00-22:00',
        ])->assertStatus(403);

        // KLI01: OP mendaftarkan outlet baru pada K-A / C-1 -> 201, lalu TP memverifikasi -> 200 verified
        $code = 'OUT-NEW-'.Str::upper(Str::random(5));
        $createdSite = $this->authPost($op, '/api/v1/sites', self::MANDATE_OP_KLI01, (string) Str::uuid(), [
            'client_id' => self::CLIENT_A,
            'branch_id' => self::BRANCH_C1,
            'name' => 'Outlet Baru Sintetis',
            'code' => $code,
            'address' => 'Jl. Sunset Road No. 10',
            'zone' => 'BDG-SEL',
            'timezone' => 'Asia/Makassar',
            'locale' => 'id_ID',
            'contact' => ['channel' => 'whatsapp', 'value' => '+628110000002'],
            'access_hours' => '09:00-21:00',
        ]);
        $createdSite->assertStatus(201)->assertJsonPath('locale', 'id_ID')->assertJsonPath('revision', 1);
        $newSiteId = (string) $createdSite->json('id');

        $tpProof = $this->uploadVerifiedFile($ow, self::MANDATE_TP_INT01, self::SITE_A, 'document');
        $this->authPost($ow, "/api/v1/sites/{$newSiteId}/verification", self::MANDATE_TP_KLI01, (string) Str::uuid(), [
            'proof_id' => $tpProof,
        ])->assertStatus(200)->assertJsonPath('state', 'verified')->assertJsonPath('revision', 2);

        // KLI02 & SLA01: OP membuat 2 versi kontrak berurutan tanpa menimpa versi 1; parameter disimpan sebagai data
        $docV1 = $this->uploadVerifiedFile($op, self::MANDATE_OP_INT01, self::SITE_A, 'document');
        $v1 = $this->authPost($op, '/api/v1/contracts/'.self::CONTRACT_A.'/versions', self::MANDATE_OP_KLI02, (string) Str::uuid(), [
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-06-30',
            'site_ids' => [self::SITE_A, self::SITE_B],
            'fee_idr' => 1750000,
            'document_id' => $docV1,
            'parameters' => [
                ['field' => 'management_fee_pct', 'value' => '20', 'unit' => 'percent'],
                ['field' => 'deposit_pool_idr', 'value' => '20000000', 'unit' => 'IDR'],
            ],
        ])->assertStatus(201)->assertJsonPath('state', 'draft');
        $v1Id = (string) $v1->json('id');

        $docV2 = $this->uploadVerifiedFile($op, self::MANDATE_OP_INT01, self::SITE_A, 'document');
        $v2 = $this->authPost($op, '/api/v1/contracts/'.self::CONTRACT_A.'/versions', self::MANDATE_OP_KLI02, (string) Str::uuid(), [
            'starts_on' => '2026-07-01',
            'site_ids' => [self::SITE_A, self::SITE_B],
            'fee_idr' => 1900000,
            'document_id' => $docV2,
            'parameters' => [
                ['field' => 'management_fee_pct', 'value' => '18', 'unit' => 'percent'],
            ],
        ])->assertStatus(201);
        $v2Id = (string) $v2->json('id');
        $this->assertNotSame($v1Id, $v2Id);

        // Daftar versi kontrak menampilkan kedua versi tanpa ada yang ditimpa
        $termsList = $this->authGet($op, '/api/v1/contracts/'.self::CONTRACT_A.'/versions', self::MANDATE_OP_KLI02);
        $termsList->assertStatus(200);
        $listedIds = array_column($termsList->json('items'), 'id');
        $this->assertContains($v1Id, $listedIds);
        $this->assertContains($v2Id, $listedIds);

        // Tanda tangan ganda OW -> partially_signed (rev 2), lalu PK -> active (rev 3)
        $owSignProof = $this->uploadVerifiedFile($ow, self::MANDATE_TP_INT01, self::SITE_A, 'document');
        $this->authPost($ow, "/api/v1/terms/{$v2Id}/signatures", self::MANDATE_OW_KLI02, (string) Str::uuid(), [
            'base_revision' => 1,
            'decision' => 'approve',
            'proof_id' => $owSignProof,
        ])->assertStatus(200)->assertJsonPath('state', 'partially_signed')->assertJsonPath('revision', 2);

        // Stale base_revision=1 wajib ditolak 409 STALE_REVISION
        $pkSignProof = $this->uploadVerifiedFile($pk, self::MANDATE_PK_INT01, self::SITE_A, 'document');
        $this->authPost($pk, "/api/v1/terms/{$v2Id}/signatures", self::MANDATE_PK_KLI02, (string) Str::uuid(), [
            'base_revision' => 1,
            'decision' => 'approve',
            'proof_id' => $pkSignProof,
        ])->assertStatus(409)->assertJsonPath('code', 'STALE_REVISION');

        $this->authPost($pk, "/api/v1/terms/{$v2Id}/signatures", self::MANDATE_PK_KLI02, (string) Str::uuid(), [
            'base_revision' => 2,
            'decision' => 'approve',
            'proof_id' => $pkSignProof,
        ])->assertStatus(200)->assertJsonPath('state', 'active')->assertJsonPath('revision', 3);

        // SLA01: Pengesahan K03 dua pihak (OW -> sla_partially_approved rev 4, PK -> sla_active rev 5)
        $this->authPost($ow, "/api/v1/terms/{$v2Id}/sla-decisions", self::MANDATE_OW_SLA01, (string) Str::uuid(), [
            'base_revision' => 3,
            'proof_id' => $owSignProof,
            'setting_id' => self::SETTING_K03_SLA,
        ])->assertStatus(200)->assertJsonPath('state', 'sla_partially_approved')->assertJsonPath('revision', 4);

        $this->authPost($pk, "/api/v1/terms/{$v2Id}/sla-decisions", self::MANDATE_PK_SLA01, (string) Str::uuid(), [
            'base_revision' => 4,
            'proof_id' => $pkSignProof,
            'setting_id' => self::SETTING_K03_SLA,
        ])->assertStatus(200)->assertJsonPath('state', 'sla_active')->assertJsonPath('revision', 5);

        // KLI03: Pesanan insidental non-kontrak oleh KO A -> diterima PK
        $order = $this->authPost($koa, '/api/v1/orders', self::MANDATE_KOA_KLI03, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'scope' => 'Pembersihan grease trap insidental pasca renovasi dapur',
            'accepted_offer_id' => (string) Str::uuid(),
            'payment_method' => 'invoice',
        ])->assertStatus(201)->assertJsonPath('state', 'pending_acceptance')->assertJsonPath('revision', 1);
        $orderId = (string) $order->json('id');

        $this->authPost($pk, "/api/v1/orders/{$orderId}/acceptance", self::MANDATE_PK_KLI03, (string) Str::uuid(), [
            'base_revision' => 1,
            'proof_id' => $pkSignProof,
        ])->assertStatus(200)->assertJsonPath('state', 'accepted')->assertJsonPath('revision', 2);
    }

    public function test_aud01_to_aud05_t16_e01_audit_retest_bast_and_8_outlets_gradual_vs_simultaneous_activation(): void
    {
        $op = $this->loginDirect('op@example.invalid');
        $sp = $this->loginDirect('sp@example.invalid');
        $owTp = $this->loginWithMfa('ow-tp@example.invalid');
        $tp2 = $this->loginDirect('tp2@example.invalid');
        $pk = $this->loginWithMfa('pk-a@example.invalid');

        // 1. Buat versi kontrak aktif untuk 8 outlet pilot K-A
        $contractDoc = $this->uploadVerifiedFile($op, self::MANDATE_OP_INT01, self::SITE_A, 'document');
        $termsId = (string) $this->authPost(
            $op,
            '/api/v1/contracts/'.self::CONTRACT_A.'/versions',
            self::MANDATE_OP_KLI02,
            (string) Str::uuid(),
            [
                'starts_on' => '2026-08-01',
                'site_ids' => self::PILOT_8_SITES,
                'fee_idr' => 1750000,
                'document_id' => $contractDoc,
                'parameters' => [
                    ['field' => 'cohort_size', 'value' => '8', 'unit' => 'outlets'],
                ],
            ]
        )->assertStatus(201)->json('id');

        $owDoc = $this->uploadVerifiedFile($owTp, self::MANDATE_TP_INT01, self::SITE_A, 'document');
        $pkDoc = $this->uploadVerifiedFile($pk, self::MANDATE_PK_INT01, self::SITE_A, 'document');
        $this->authPost($owTp, "/api/v1/terms/{$termsId}/signatures", self::MANDATE_OW_KLI02, (string) Str::uuid(), [
            'base_revision' => 1,
            'decision' => 'approve',
            'proof_id' => $owDoc,
        ])->assertStatus(200);
        $this->authPost($pk, "/api/v1/terms/{$termsId}/signatures", self::MANDATE_PK_KLI02, (string) Str::uuid(), [
            'base_revision' => 2,
            'decision' => 'approve',
            'proof_id' => $pkDoc,
        ])->assertStatus(200)->assertJsonPath('state', 'active');

        $coveragesBySite = $this->fetchCoveragesBySite($termsId);
        $this->assertCount(8, $coveragesBySite);
        $coverageA = $coveragesBySite[self::SITE_A];

        // 2. AUD02 Independensi: jika akun OW+TP menyurvei sendiri dengan peran SP, ia DITOLAK merilis survei sendiri sebagai TP
        $selfSurveyId = (string) $this->authPost($owTp, '/api/v1/surveys', self::MANDATE_OWTP_AS_SP_AUD01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'coverage_id' => $coverageA,
            'surveyed_at' => '2026-07-15T09:00:00Z',
        ])->assertStatus(201)->json('id');

        $selfFindingPhoto = $this->uploadVerifiedFile($owTp, self::MANDATE_TP_INT01, self::SITE_A, 'qc');
        $this->authPost($owTp, "/api/v1/surveys/{$selfSurveyId}/findings", self::MANDATE_OWTP_AS_SP_AUD01, (string) Str::uuid(), [
            'discipline' => 'electrical',
            'point' => 'Panel MCB utama',
            'severity' => 'green',
            'reading' => '221.4',
            'unit' => 'V',
            'photo_id' => $selfFindingPhoto,
            'remarks' => 'Tegangan stabil',
        ])->assertStatus(201);

        $this->authPost($owTp, "/api/v1/surveys/{$selfSurveyId}/release", self::MANDATE_TP_AUD02, (string) Str::uuid(), [
            'base_revision' => 1,
            'file_id' => $owDoc,
        ])->assertStatus(403)->assertJsonPath('code', 'CONFLICT_OF_INTEREST');

        // Sedangkan TP2 yang independen diizinkan merilis survei tersebut
        $this->authPost($tp2, "/api/v1/surveys/{$selfSurveyId}/release", self::MANDATE_TP2_AUD02, (string) Str::uuid(), [
            'base_revision' => 1,
            'file_id' => $owDoc,
        ])->assertStatus(200)->assertJsonPath('state', 'released');

        // 3. AUD01–AUD04 pada Outlet A dengan temuan merah: BAST wajib ditolak sampai lulus uji ulang tanpa menimpa foto pertama
        $surveyA = (string) $this->authPost($sp, '/api/v1/surveys', self::MANDATE_SP_AUD01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'coverage_id' => $coverageA,
            'surveyed_at' => '2026-07-16T09:00:00Z',
        ])->assertStatus(201)->json('id');

        $initialRedPhoto = $this->uploadVerifiedFile($sp, self::MANDATE_SP_INT01, self::SITE_A, 'qc');
        $redFindingId = (string) $this->authPost($sp, "/api/v1/surveys/{$surveyA}/findings", self::MANDATE_SP_AUD01, (string) Str::uuid(), [
            'discipline' => 'electrical',
            'point' => 'Grounding panel dapur',
            'severity' => 'red',
            'reading' => '18.5',
            'unit' => 'Ohm',
            'photo_id' => $initialRedPhoto,
            'remarks' => 'Resistansi pentanahan di atas ambang aman',
        ])->assertStatus(201)->assertJsonPath('state', 'open_red')->json('id');

        $releaseDocA = $this->uploadVerifiedFile($owTp, self::MANDATE_TP_INT01, self::SITE_A, 'document');
        $this->authPost($owTp, "/api/v1/surveys/{$surveyA}/release", self::MANDATE_TP_AUD02, (string) Str::uuid(), [
            'base_revision' => 1,
            'file_id' => $releaseDocA,
        ])->assertStatus(200);

        // Pembuatan BAST saat temuan merah belum selesai -> 409 RED_FINDINGS_UNRESOLVED
        $bastFileA = $this->uploadVerifiedFile($op, self::MANDATE_OP_INT01, self::SITE_A, 'document');
        $this->authPost($op, '/api/v1/handovers', self::MANDATE_OP_AUD04, (string) Str::uuid(), [
            'coverage_id' => $coverageA,
            'survey_id' => $surveyA,
            'file_id' => $bastFileA,
            'effective_date' => '2026-08-01',
        ])->assertStatus(409)->assertJsonPath('code', 'RED_FINDINGS_UNRESOLVED');

        // AUD03: Uji ulang mencoba memakai foto awal -> 409 INITIAL_PROOF_REUSE_FORBIDDEN
        $this->authPost($sp, "/api/v1/findings/{$redFindingId}/retests", self::MANDATE_SP_AUD03, (string) Str::uuid(), [
            'proof_id' => $initialRedPhoto,
            'result' => 'Coba pakai foto lama',
        ])->assertStatus(409)->assertJsonPath('code', 'INITIAL_PROOF_REUSE_FORBIDDEN');

        // Uji ulang 1 ditolak (passed=false) -> BAST tetap tertahan
        $retestPhoto1 = $this->uploadVerifiedFile($sp, self::MANDATE_SP_INT01, self::SITE_A, 'qc');
        $retest1Id = (string) $this->authPost($sp, "/api/v1/findings/{$redFindingId}/retests", self::MANDATE_SP_AUD03, (string) Str::uuid(), [
            'proof_id' => $retestPhoto1,
            'result' => 'Penambahan batang arde 1 meter (9.2 Ohm)',
        ])->assertStatus(201)->json('id');

        $this->authPost($owTp, "/api/v1/retests/{$retest1Id}/decision", self::MANDATE_TP_AUD03, (string) Str::uuid(), [
            'passed' => false,
            'reason' => 'Masih di atas batas maksimum 5 Ohm',
        ])->assertStatus(200)->assertJsonPath('state', 'failed');

        $this->authPost($op, '/api/v1/handovers', self::MANDATE_OP_AUD04, (string) Str::uuid(), [
            'coverage_id' => $coverageA,
            'survey_id' => $surveyA,
            'file_id' => $bastFileA,
            'effective_date' => '2026-08-01',
        ])->assertStatus(409)->assertJsonPath('code', 'RED_FINDINGS_UNRESOLVED');

        // Uji ulang 2 lulus (passed=true) -> foto uji pertama tetap utuh di assets.finding!
        $retestPhoto2 = $this->uploadVerifiedFile($sp, self::MANDATE_SP_INT01, self::SITE_A, 'qc');
        $retest2Id = (string) $this->authPost($sp, "/api/v1/findings/{$redFindingId}/retests", self::MANDATE_SP_AUD03, (string) Str::uuid(), [
            'proof_id' => $retestPhoto2,
            'result' => 'Penambahan arde tembaga dalam (1.8 Ohm)',
        ])->assertStatus(201)->json('id');

        $this->authPost($owTp, "/api/v1/retests/{$retest2Id}/decision", self::MANDATE_TP_AUD03, (string) Str::uuid(), [
            'passed' => true,
            'reason' => 'Resistansi 1.8 Ohm memenuhi standar keselamatan PUIL',
        ])->assertStatus(200)->assertJsonPath('state', 'passed');

        $preservedPhotoId = $this->ownerScalar(
            'SELECT photo_id::text FROM assets.finding WHERE id = :id::uuid',
            ['id' => $redFindingId]
        );
        $this->assertSame($initialRedPhoto, $preservedPhotoId);

        // Buat BAST Outlet A dan tandatangani oleh TP + PK -> signed
        $handoverA = (string) $this->authPost($op, '/api/v1/handovers', self::MANDATE_OP_AUD04, (string) Str::uuid(), [
            'coverage_id' => $coverageA,
            'survey_id' => $surveyA,
            'file_id' => $bastFileA,
            'effective_date' => '2026-08-01',
        ])->assertStatus(201)->json('id');

        // Sebelum BAST ditandatangani lengkap, aktivasi wajib ditolak -> 409 HANDOVER_NOT_SIGNED
        $this->authPost($owTp, "/api/v1/coverage/{$coverageA}/activation", self::MANDATE_TP_AUD05, (string) Str::uuid(), [
            'handover_id' => $handoverA,
            'setting_id' => self::SETTING_K05_GRADUAL,
        ])->assertStatus(409)->assertJsonPath('code', 'HANDOVER_NOT_SIGNED');

        $this->authPost($owTp, "/api/v1/handovers/{$handoverA}/signatures", self::MANDATE_TP_AUD04, (string) Str::uuid(), [
            'base_revision' => 1,
            'proof_id' => $owDoc,
        ])->assertStatus(200)->assertJsonPath('state', 'partially_signed');

        $this->authPost($pk, "/api/v1/handovers/{$handoverA}/signatures", self::MANDATE_PK_AUD04, (string) Str::uuid(), [
            'base_revision' => 2,
            'proof_id' => $pkDoc,
        ])->assertStatus(200)->assertJsonPath('state', 'signed');

        // 4. E01 & T16: Siapkan 4 outlet lagi (total 5 dari 8 outlet siap; 3 outlet lainnya belum BAST / masih temuan merah)
        $readySites = array_slice(self::PILOT_8_SITES, 0, 5);
        $handoversBySite = [self::SITE_A => $handoverA];
        foreach (array_slice($readySites, 1) as $readySiteId) {
            $handoversBySite[$readySiteId] = $this->seedReadyHandoverForPilotSite(
                $readySiteId,
                $coveragesBySite[$readySiteId]
            );
        }

        // Mode SERENTAK (K05 = simultaneous) saat baru 5 dari 8 siap -> wajib menolak (0 outlet aktif!)
        foreach ($readySites as $readySiteId) {
            $covId = $coveragesBySite[$readySiteId];
            $tpMandate = self::TP_AUD05_MANDATES_BY_SITE[$readySiteId];
            $this->authPost($owTp, "/api/v1/coverage/{$covId}/activation", $tpMandate, (string) Str::uuid(), [
                'handover_id' => $handoversBySite[$readySiteId],
                'setting_id' => self::SETTING_K05_SIMULTANEOUS,
            ])->assertStatus(409)->assertJsonPath('code', 'SIMULTANEOUS_COHORT_NOT_READY');
        }

        $activeUnderSimultaneous = (int) $this->ownerScalar(
            "SELECT count(*) FROM nr.coverage WHERE terms_id = :tid::uuid AND state = 'active'",
            ['tid' => $termsId]
        );
        $this->assertSame(0, $activeUnderSimultaneous);

        // Mode BERTAHAP (K05 = gradual) saat 5 dari 8 siap -> ke-5 outlet siap berhasil aktif (5 aktif, 3 pending!)
        foreach ($readySites as $readySiteId) {
            $covId = $coveragesBySite[$readySiteId];
            $tpMandate = self::TP_AUD05_MANDATES_BY_SITE[$readySiteId];
            $this->authPost($owTp, "/api/v1/coverage/{$covId}/activation", $tpMandate, (string) Str::uuid(), [
                'handover_id' => $handoversBySite[$readySiteId],
                'setting_id' => self::SETTING_K05_GRADUAL,
            ])->assertStatus(200)->assertJsonPath('state', 'active');
        }

        $activeUnderGradual = (int) $this->ownerScalar(
            "SELECT count(*) FROM nr.coverage WHERE terms_id = :tid::uuid AND state = 'active'",
            ['tid' => $termsId]
        );
        $pendingUnderGradual = (int) $this->ownerScalar(
            "SELECT count(*) FROM nr.coverage WHERE terms_id = :tid::uuid AND state = 'pending'",
            ['tid' => $termsId]
        );
        $this->assertSame(5, $activeUnderGradual);
        $this->assertSame(3, $pendingUnderGradual);
    }

    public function test_ast01_to_ast04_u06_bp04_bp07_asset_qr_isolation_replacement_and_preventive_defect_ticket(): void
    {
        $tk = $this->loginDirect('tk@example.invalid');
        $op = $this->loginDirect('op@example.invalid');
        $owTp = $this->loginWithMfa('ow-tp@example.invalid');
        $pk = $this->loginWithMfa('pk-a@example.invalid');
        $koa = $this->loginDirect('ko-a@example.invalid');

        // AST01: Teknisi mendaftarkan unit AC awal pada Outlet A
        $oldCode = 'AC-KASIR-'.Str::upper(Str::random(4));
        $oldAsset = $this->authPost($tk, '/api/v1/assets', self::MANDATE_TK_AST01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'code' => $oldCode,
            'kind' => 'hvac_split',
            'area' => 'Area Kasir Utama',
            'serial_number' => 'SN-OLD-001',
        ])->assertStatus(201)->assertJsonPath('state', 'active');
        $oldAssetId = (string) $oldAsset->json('id');

        // AST02: Pindai kode aset dalam cakupan sendiri -> 200
        $this->authGet($koa, '/api/v1/asset-lookup?site_id='.self::SITE_A.'&code='.urlencode($oldCode), self::MANDATE_KOA_AST02)
            ->assertStatus(200)
            ->assertJsonPath('id', $oldAssetId);

        // U06: Pindai QR/kode milik klien asing K-B (AC-FOREIGN-KB-01 / 50000000-9999-4999-8999-000000000099) wajib ditolak!
        $this->authGet($koa, '/api/v1/asset-lookup?site_id='.self::SITE_C_FOREIGN.'&code=AC-FOREIGN-KB-01', self::MANDATE_KOA_AST02)
            ->assertStatus(403);
        $this->authGet($koa, '/api/v1/asset-lookup?site_id='.self::SITE_A.'&code=AC-FOREIGN-KB-01', self::MANDATE_KOA_AST02)
            ->assertStatus(404);
        $this->authGet($tk, '/api/v1/asset-lookup?site_id='.self::SITE_A.'&code=50000000-9999-4999-8999-000000000099', self::MANDATE_TK_AST02)
            ->assertStatus(404);

        // BP-04 Uji 04: Penggantian unit lama membuat unit baru (replaces_id) dan menandai unit lama 'replaced'
        $newCode = $oldCode.'-NEW';
        $newAsset = $this->authPost($tk, '/api/v1/assets', self::MANDATE_TK_AST01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'code' => $newCode,
            'kind' => 'hvac_split',
            'area' => 'Area Kasir Utama',
            'serial_number' => 'SN-NEW-002',
            'replaces_id' => $oldAssetId,
        ])->assertStatus(201)->assertJsonPath('state', 'active');
        $newAssetId = (string) $newAsset->json('id');
        $this->assertNotSame($oldAssetId, $newAssetId);

        $listResp = $this->authGet($tk, '/api/v1/assets?site_id='.self::SITE_A, self::MANDATE_TK_AST01)->assertStatus(200);
        $statesById = [];
        foreach ($listResp->json('items') as $item) {
            $statesById[$item['id']] = $item['state'];
        }
        $this->assertSame('replaced', $statesById[$oldAssetId] ?? null);
        $this->assertSame('active', $statesById[$newAssetId] ?? null);

        // Siapkan coverage Outlet A untuk jadwal pemeliharaan berkala AST03–AST04
        $doc = $this->uploadVerifiedFile($op, self::MANDATE_OP_INT01, self::SITE_A, 'document');
        $termsId = (string) $this->authPost($op, '/api/v1/contracts/'.self::CONTRACT_A.'/versions', self::MANDATE_OP_KLI02, (string) Str::uuid(), [
            'starts_on' => '2026-09-01',
            'site_ids' => [self::SITE_A],
            'fee_idr' => 1750000,
            'document_id' => $doc,
            'parameters' => [['field' => 'ac_wash_cycle', 'value' => '90', 'unit' => 'days']],
        ])->assertStatus(201)->json('id');
        $coverageA = $this->fetchCoveragesBySite($termsId)[self::SITE_A];

        // AST03: OP menyusun jadwal -> duplikasi slot ditolak 409 -> TP mengesahkan jadwal
        $plannedAt = '2026-09-15T02:00:00Z';
        $sched = $this->authPost($op, '/api/v1/schedules', self::MANDATE_OP_AST03, (string) Str::uuid(), [
            'asset_id' => $newAssetId,
            'coverage_id' => $coverageA,
            'planned_at' => $plannedAt,
            'frequency' => 'quarterly',
        ])->assertStatus(201)->assertJsonPath('state', 'planned');
        $scheduleId = (string) $sched->json('id');

        $this->authPost($op, '/api/v1/schedules', self::MANDATE_OP_AST03, (string) Str::uuid(), [
            'asset_id' => $newAssetId,
            'coverage_id' => $coverageA,
            'planned_at' => $plannedAt,
            'frequency' => 'quarterly',
        ])->assertStatus(409)->assertJsonPath('code', 'SCHEDULE_SLOT_EXISTS');

        $this->authPost($owTp, "/api/v1/schedules/{$scheduleId}/approval", self::MANDATE_TP_AST03, (string) Str::uuid(), [
            'base_revision' => 1,
        ])->assertStatus(200)->assertJsonPath('state', 'approved')->assertJsonPath('revision', 2);

        // AST04: Butir wajib kosong ditolak 422
        $maintProof = $this->uploadVerifiedFile($tk, self::MANDATE_TK_INT01, self::SITE_A, 'visit');
        $this->authPost($tk, "/api/v1/schedules/{$scheduleId}/checks", self::MANDATE_TK_AST04, (string) Str::uuid(), [
            'checks' => [['item' => 'Cuci evaporator', 'result' => '   ']],
            'proof_ids' => [$maintProof],
        ])->assertStatus(422);

        // BP-07 Uji 07 & R19: Temuan kerusakan baru pada checklist berkala otomatis membuka tiket korektif terpisah!
        $ticketsBefore = (int) $this->ownerScalar(
            'SELECT count(*) FROM svc.ticket WHERE asset_id = :aid::uuid',
            ['aid' => $newAssetId]
        );
        $this->assertSame(0, $ticketsBefore);

        $this->authPost($tk, "/api/v1/schedules/{$scheduleId}/checks", self::MANDATE_TK_AST04, (string) Str::uuid(), [
            'checks' => [
                ['item' => 'Cuci filter & evaporator', 'result' => 'ok'],
                ['item' => 'Kapasitor kompresor outdoor', 'result' => 'rusak', 'note' => 'Menggelembung dan arus drop'],
            ],
            'proof_ids' => [$maintProof],
        ])->assertStatus(201)->assertJsonPath('state', 'checked')->assertJsonPath('revision', 3);

        $ticketsAfter = (int) $this->ownerScalar(
            'SELECT count(*) FROM svc.ticket WHERE asset_id = :aid::uuid',
            ['aid' => $newAssetId]
        );
        $this->assertSame(1, $ticketsAfter);

        // Konfirmasi ganda TP -> tp_approved (rev 4), lalu KO -> completed (rev 5)
        $tpProof = $this->uploadVerifiedFile($owTp, self::MANDATE_TP_INT01, self::SITE_A, 'qc');
        $koProof = $this->uploadVerifiedFile($koa, self::MANDATE_KOA_INT01, self::SITE_A, 'qc');
        $this->assertNotNull($pk);

        $this->authPost($owTp, "/api/v1/schedules/{$scheduleId}/decisions", self::MANDATE_TP_AST04, (string) Str::uuid(), [
            'base_revision' => 3,
            'decision' => 'approve',
            'proof_id' => $tpProof,
        ])->assertStatus(200)->assertJsonPath('state', 'tp_approved')->assertJsonPath('revision', 4);

        $this->authPost($koa, "/api/v1/schedules/{$scheduleId}/decisions", self::MANDATE_KOA_AST04, (string) Str::uuid(), [
            'base_revision' => 4,
            'decision' => 'approve',
            'proof_id' => $koProof,
        ])->assertStatus(200)->assertJsonPath('state', 'completed')->assertJsonPath('revision', 5);
    }

    public function test_tik02_to_tik05_sla02_to_sla05_u08_t13_t17_whatsapp_merge_overlapping_pauses_and_warranty(): void
    {
        $op = $this->loginDirect('op@example.invalid');
        $owTp = $this->loginWithMfa('ow-tp@example.invalid');
        $tp2 = $this->loginDirect('tp2@example.invalid');
        $tk = $this->loginDirect('tk@example.invalid');
        $koa = $this->loginDirect('ko-a@example.invalid');
        $kob = $this->loginDirect('ko-b@example.invalid');

        // 1. TIK02: Verifikasi GET /webhooks/whatsapp & penolakan tanda tangan HMAC palsu
        $verifyChallenge = $this->get(
            '/webhooks/whatsapp?hub.mode=subscribe&hub.challenge=CHALLENGE_98765&hub.verify_token=nr_wa_verify_dev_token'
        );
        $verifyChallenge->assertStatus(200);
        $this->assertSame('CHALLENGE_98765', $verifyChallenge->getContent());

        $waMsgId = 'wamid.'.Str::random(16);
        $unknownPhone = '62899'.random_int(10000000, 99999999);
        $waSentUnix = strtotime('2026-07-10T07:50:00Z');
        $waPayload = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'WABA-NR-01',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['display_phone_number' => '6281199988877'],
                        'messages' => [[
                            'id' => $waMsgId,
                            'from' => $unknownPhone,
                            'timestamp' => (string) $waSentUnix,
                            'text' => ['body' => 'Chiller daging mati mendadak di dapur'],
                        ]],
                        'statuses' => [[
                            'id' => $waMsgId,
                            'status' => 'delivered',
                            'timestamp' => (string) $waSentUnix,
                        ]],
                    ],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);

        // HMAC salah -> 403 INVALID_WEBHOOK_SIGNATURE
        $badHmac = $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=deadbeef',
        ], $waPayload);
        $this->assertSame(403, $badHmac->getStatusCode());

        // U08: Pengirim WA belum dikenal -> ditahan di karantina (0 tiket dibuat, tidak membocorkan data outlet)
        $ticketsBeforeWa = (int) $this->ownerScalar('SELECT count(*) FROM svc.ticket');
        $validSig = 'sha256='.hash_hmac('sha256', $waPayload, 'nr_wa_hmac_dev_secret');
        $okWa = $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $validSig,
        ], $waPayload);
        $this->assertSame(200, $okWa->getStatusCode());
        $this->assertSame($ticketsBeforeWa, (int) $this->ownerScalar('SELECT count(*) FROM svc.ticket'));

        // Kirim ulang webhook duplikat (business_no, message_id) -> tetap idempoten 1 baris di bridge.inbox
        $dupWa = $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $validSig,
        ], $waPayload);
        $this->assertSame(200, $dupWa->getStatusCode());
        $inboxCount = (int) $this->ownerScalar(
            'SELECT count(*) FROM bridge.inbox WHERE message_id = :mid',
            ['mid' => $waMsgId]
        );
        $this->assertSame(1, $inboxCount);

        // OP memeriksa daftar karantina (hanya id, state, sent_at tanpa bocor nomor/payload) lalu memverifikasi pengirim
        $inboxPage = $this->authGet($op, '/api/v1/inbox', self::MANDATE_OP_TIK02)->assertStatus(200);
        $inboxId = (string) $this->ownerScalar(
            'SELECT id::text FROM bridge.inbox WHERE message_id = :mid',
            ['mid' => $waMsgId]
        );
        $inboxIds = array_column($inboxPage->json('items'), 'id');
        $this->assertContains($inboxId, $inboxIds);

        $senderProof = $this->uploadVerifiedFile($op, self::MANDATE_OP_INT01, self::SITE_A, 'document');
        $this->authPost($op, "/api/v1/inbox/{$inboxId}/verification", self::MANDATE_OP_TIK02, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'contact_id' => self::PERSON_KOA,
            'evidence_id' => $senderProof,
        ])->assertStatus(200)->assertJsonPath('state', 'verified');

        $waTicketId = (string) $this->ownerScalar(
            'SELECT ticket_id::text FROM svc.report WHERE inbox_id = :iid::uuid',
            ['iid' => $inboxId]
        );
        $this->assertNotEmpty($waTicketId);

        // 2. T13 (TIK03): KO A juga melapor lewat PWA pada jam 08:00:00Z; TP menggabungkan keduanya
        $pwaTicket = $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Chiller daging dapur utama mati tidak dingin',
            'impact' => 'Stok bahan baku berisiko rusak',
            'observed_at' => '2026-07-10T08:00:00Z',
        ])->assertStatus(201);
        $pwaTicketId = (string) $pwaTicket->json('id');

        // Coba gabung tiket lintas outlet (Outlet B ke Outlet A) -> wajib ditolak 404 tanpa bocor!
        $foreignTicketB = (string) $this->authPost($kob, '/api/v1/tickets', self::MANDATE_KOB_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_B,
            'symptom' => 'Keluhan Outlet B terpisah',
            'impact' => 'Dampak B',
        ])->assertStatus(201)->json('id');

        $this->authPost($owTp, "/api/v1/tickets/{$pwaTicketId}/merges", self::MANDATE_TP_TIK03, (string) Str::uuid(), [
            'base_revision' => 1,
            'duplicate_id' => $foreignTicketB,
            'duplicate_revision' => 1,
            'reason' => 'Coba gabung lintas lokasi',
        ])->assertStatus(404);

        // Gabung tiket WA (07:50:00Z) ke tiket PWA (08:00:00Z) -> first_report_at mengambil yang paling awal (07:50:00Z) & ke-2 report utuh!
        $merged = $this->authPost($owTp, "/api/v1/tickets/{$pwaTicketId}/merges", self::MANDATE_TP_TIK03, (string) Str::uuid(), [
            'base_revision' => 1,
            'duplicate_id' => $waTicketId,
            'duplicate_revision' => 1,
            'reason' => 'Keluhan chiller sama dari Kepala Outlet A via WA dan PWA',
        ])->assertStatus(200)->assertJsonPath('revision', 2);

        $this->assertSame('2026-07-10T07:50:00+00:00', $merged->json('first_report_at'));
        $reportCount = (int) $this->ownerScalar(
            'SELECT count(*) FROM svc.report WHERE ticket_id = :tid::uuid',
            ['tid' => $pwaTicketId]
        );
        $this->assertSame(2, $reportCount);

        // 3. TIK05 & SLA02: Triase P1 + pencatatan waktu respons, tiba, pulih + daftar linimasa
        $triaged = $this->authPost($owTp, "/api/v1/tickets/{$pwaTicketId}/triage", self::MANDATE_TP_TIK05, (string) Str::uuid(), [
            'base_revision' => 2,
            'priority' => 'P1',
            'pic_id' => self::PERSON_OWTP,
            'reason' => 'Pendingin bahan baku utama berhenti beroperasi',
            'inspection_needed' => true,
        ])->assertStatus(200)->assertJsonPath('state', 'triaged')->assertJsonPath('priority', 'P1');
        $revAfterTriage = (int) $triaged->json('revision');

        $this->authPost($owTp, "/api/v1/tickets/{$pwaTicketId}/timeline", self::MANDATE_TP_SLA02, (string) Str::uuid(), [
            'event' => 'response',
            'occurred_at' => '2026-07-10T08:05:00Z',
            'note' => 'PIC menghubungi kepala outlet dan mengirim teknisi siaga',
        ])->assertStatus(201)->assertJsonPath('event', 'response');

        $this->authPost($owTp, "/api/v1/tickets/{$pwaTicketId}/timeline", self::MANDATE_TP_SLA02, (string) Str::uuid(), [
            'event' => 'restoration',
            'occurred_at' => '2026-07-10T16:00:00Z',
            'note' => 'Suhu ruang chiller kembali mencapai 2 derajat Celcius',
        ])->assertStatus(201)->assertJsonPath('event', 'restoration');

        $tlPage = $this->authGet($koa, "/api/v1/tickets/{$pwaTicketId}/timeline", self::MANDATE_KOA_SLA02)->assertStatus(200);
        $this->assertGreaterThanOrEqual(4, count($tlPage->json('items')));

        // 4. T17 (SLA03): Dua jeda tumpang-tindih (10:00–12:00 & 11:30–13:00) pada tiket berawal 08:00:00Z s.d. 16:00:00Z
        $slaTicket = $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Uji perhitungan jeda SLA tumpang-tindih T17',
            'impact' => 'Pengujian T17',
            'observed_at' => '2026-07-10T08:00:00Z',
        ])->assertStatus(201);
        $slaTicketId = (string) $slaTicket->json('id');

        // Jika TP1 mengajukan jeda sendiri, TP1 ditolak menyetujuinya sendiri (CONFLICT_OF_INTEREST)
        $tpPauseProof = $this->uploadVerifiedFile($owTp, self::MANDATE_TP_INT01, self::SITE_A, 'visit');
        $selfPauseId = (string) $this->authPost($owTp, "/api/v1/tickets/{$slaTicketId}/pauses", self::MANDATE_TP_SLA03, (string) Str::uuid(), [
            'clock' => 'completion',
            'started_at' => '2026-07-10T10:00:00Z',
            'ended_at' => '2026-07-10T12:00:00Z',
            'reason' => 'Outlet menunda akses area dapur saat jam ramai makan siang',
            'proof_id' => $tpPauseProof,
        ])->assertStatus(201)->json('id');

        $this->authPost($owTp, "/api/v1/pauses/{$selfPauseId}/decision", self::MANDATE_TP_SLA03, (string) Str::uuid(), [
            'decision' => 'approve',
            'ended_at' => '2026-07-10T12:00:00Z',
            'reason' => 'Coba setujui sendiri',
        ])->assertStatus(403)->assertJsonPath('code', 'CONFLICT_OF_INTEREST');

        // TP2 independen menyetujui jeda pertama (10:00–12:00)
        $this->authPost($tp2, "/api/v1/pauses/{$selfPauseId}/decision", self::MANDATE_TP2_SLA03, (string) Str::uuid(), [
            'decision' => 'approve',
            'ended_at' => '2026-07-10T12:00:00Z',
            'reason' => 'Disetujui berdasarkan bukti chat penundaan akses outlet',
        ])->assertStatus(200)->assertJsonPath('state', 'approved');

        // TK mengajukan jeda kedua yang tumpang-tindih (11:30–13:00), lalu disetujui pada titik evaluasi 16:00:00Z?
        // Catatan: ended_at jeda 2 adalah 13:00:00Z; kita periksa union_paused_seconds = 10.800 dtk (3 jam, BUKAN 3,5 jam!)
        $tkPauseProof = $this->uploadVerifiedFile($tk, self::MANDATE_TK_INT01, self::SITE_A, 'visit');
        $pause2Id = (string) $this->authPost($tk, "/api/v1/tickets/{$slaTicketId}/pauses", self::MANDATE_TK_SLA03, (string) Str::uuid(), [
            'clock' => 'completion',
            'started_at' => '2026-07-10T11:30:00Z',
            'reason' => 'Menunggu persetujuan penutupan panel listrik oleh kepala outlet',
            'proof_id' => $tkPauseProof,
        ])->assertStatus(201)->json('id');

        $this->authPost($owTp, "/api/v1/pauses/{$pause2Id}/decision", self::MANDATE_TP_SLA03, (string) Str::uuid(), [
            'decision' => 'approve',
            'ended_at' => '2026-07-10T13:00:00Z',
            'reason' => 'Jeda tumpang-tindih disahkan sampai pukul 13:00 UTC',
        ])->assertStatus(200)->assertJsonPath('state', 'approved');

        $auditUnionSeconds = (int) $this->ownerScalar(
            "SELECT (new_value->>'union_paused_seconds')::int
             FROM iam.audit
             WHERE object_type = 'pause' AND object_id = :pid::uuid
             ORDER BY created_at DESC LIMIT 1",
            ['pid' => $pause2Id]
        );
        $this->assertSame(10800, $auditUnionSeconds); // 3 jam tepat (10:00–13:00), tidak dihitung ganda!

        // 5. SLA04 & TIK04: Eskalasi SLA mengantrekan outbox (202 Task) tanpa memperluas kewenangan biaya, lalu OP retry outbox
        $escTask = $this->authPost($owTp, "/api/v1/tickets/{$pwaTicketId}/escalations", self::MANDATE_TP_SLA04, (string) Str::uuid(), [
            'reason' => 'Mendekati ambang SLA P1',
        ])->assertStatus(202)->assertJsonPath('state', 'queued');
        $outboxJobId = (string) $escTask->json('job_id');

        $this->authPost($op, "/api/v1/outbox/{$outboxJobId}/retries", self::MANDATE_OP_TIK04, (string) Str::uuid(), [
            'reason' => 'Uji pengiriman ulang notifikasi eskalasi',
        ])->assertStatus(202)->assertJsonPath('job_id', $outboxJobId)->assertJsonPath('state', 'queued');

        // 6. SLA05 & BP-04: Klaim garansi 30 hari pada unit & titik kerja yang sama (covered) vs unit pengganti (WARRANTY_NOT_ELIGIBLE)
        [$origAssetId, $replacementAssetId, $origWoId] = $this->seedCompletedWoWith30DayWarranty();

        $koClaimProof = $this->uploadVerifiedFile($koa, self::MANDATE_KOA_INT01, self::SITE_A, 'ticket');
        $validClaim = $this->authPost($koa, "/api/v1/tickets/{$pwaTicketId}/warranty-claims", self::MANDATE_KOA_SLA05, (string) Str::uuid(), [
            'original_wo_id' => $origWoId,
            'asset_id' => $origAssetId,
            'point' => 'Sambungan flare kompresor',
            'proof_id' => $koClaimProof,
        ])->assertStatus(201)->assertJsonPath('state', 'pending_review');
        $validClaimId = (string) $validClaim->json('id');

        $tpWarrantyProof = $this->uploadVerifiedFile($owTp, self::MANDATE_TP_INT01, self::SITE_A, 'qc');
        $this->authPost($owTp, "/api/v1/warranty-claims/{$validClaimId}/decision", self::MANDATE_TP_SLA05, (string) Str::uuid(), [
            'decision' => 'covered',
            'reason' => 'Masih dalam masa garansi 30 hari pada titik kerja yang sama',
            'proof_id' => $tpWarrantyProof,
        ])->assertStatus(200)->assertJsonPath('state', 'covered');

        // Klaim garansi WO lama yang diajukan terhadap unit BARU pengganti tidak boleh otomatis mewarisi garansi unit lama!
        $wrongUnitClaim = $this->authPost($koa, "/api/v1/tickets/{$pwaTicketId}/warranty-claims", self::MANDATE_KOA_SLA05, (string) Str::uuid(), [
            'original_wo_id' => $origWoId,
            'asset_id' => $replacementAssetId,
            'point' => 'Sambungan flare kompresor',
            'proof_id' => $koClaimProof,
        ])->assertStatus(201);
        $wrongUnitClaimId = (string) $wrongUnitClaim->json('id');

        $this->authPost($owTp, "/api/v1/warranty-claims/{$wrongUnitClaimId}/decision", self::MANDATE_TP_SLA05, (string) Str::uuid(), [
            'decision' => 'covered',
            'reason' => 'Coba terapkan garansi unit lama ke unit baru',
            'proof_id' => $tpWarrantyProof,
        ])->assertStatus(409)->assertJsonPath('code', 'WARRANTY_NOT_ELIGIBLE');

        // 7. TIK05: Penutupan tiket resmi setelah pemulihan selesai
        $currentTicket = $this->authGet($owTp, "/api/v1/tickets/{$pwaTicketId}", self::MANDATE_TP_TIK05)->assertStatus(200);
        $latestRev = (int) $currentTicket->json('revision');
        $this->assertGreaterThanOrEqual($revAfterTriage, $latestRev);

        $this->authPost($owTp, "/api/v1/tickets/{$pwaTicketId}/closure", self::MANDATE_TP_TIK05, (string) Str::uuid(), [
            'base_revision' => $latestRev,
            'reason' => 'Chiller telah pulih normal dan klaim garansi telah diputuskan',
        ])->assertStatus(200)->assertJsonPath('state', 'closed');
    }

    /**
     * @return array<string, string>
     */
    private function fetchCoveragesBySite(string $termsId): array
    {
        $pdo = $this->ownerPdo();
        $stmt = $pdo->prepare('SELECT site_id::text AS site_id, id::text AS id FROM nr.coverage WHERE terms_id = :tid::uuid');
        $stmt->execute(['tid' => $termsId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['site_id']] = (string) $row['id'];
        }

        return $out;
    }

    private function seedReadyHandoverForPilotSite(string $siteId, string $coverageId): string
    {
        $pdo = $this->ownerPdo();
        $surveyId = (string) Str::uuid();
        $findingId = (string) Str::uuid();
        $fileId = (string) Str::uuid();
        $handoverId = (string) Str::uuid();
        $mandateId = self::TP_AUD05_MANDATES_BY_SITE[$siteId];

        $pdo->prepare(
            "INSERT INTO docs.file (
                id, client_id, site_id, object_key, logical_id, revision, sha256, mime, bytes, state, purpose, uploader
            ) VALUES (
                :fid::uuid, :cid::uuid, :sid::uuid, :okey, :fid::uuid, 1, :sha, 'application/pdf', 128, 'verified', 'document', :up::uuid
            )"
        )->execute([
            'fid' => $fileId,
            'cid' => self::CLIENT_A,
            'sid' => $siteId,
            'okey' => 'seed/bast-'.$handoverId.'.pdf',
            'sha' => hash('sha256', $handoverId),
            'up' => self::PERSON_OWTP,
        ]);

        $pdo->prepare(
            "INSERT INTO assets.survey (
                id, client_id, site_id, coverage_id, surveyor, surveyed_at, state, revision, released_by, release_file_id, released_at
            ) VALUES (
                :suid::uuid, :cid::uuid, :sid::uuid, :covid::uuid, :surv::uuid, '2026-07-20T08:00:00Z', 'released', 2, :mid::uuid, :fid::uuid, clock_timestamp()
            )"
        )->execute([
            'suid' => $surveyId,
            'cid' => self::CLIENT_A,
            'sid' => $siteId,
            'covid' => $coverageId,
            'surv' => '10000000-1111-4222-8333-000000000007',
            'mid' => $mandateId,
            'fid' => $fileId,
        ]);

        $pdo->prepare(
            "INSERT INTO assets.finding (
                id, client_id, site_id, survey_id, discipline, point, severity, photo_id, remarks, qc_by, resolved_at, revision
            ) VALUES (
                :fnid::uuid, :cid::uuid, :sid::uuid, :suid::uuid, 'hvac', 'Unit AC Ruang Makan', 'green', :fid::uuid, 'Kondisi normal siap retainer', :mid::uuid, clock_timestamp(), 1
            )"
        )->execute([
            'fnid' => $findingId,
            'cid' => self::CLIENT_A,
            'sid' => $siteId,
            'suid' => $surveyId,
            'fid' => $fileId,
            'mid' => $mandateId,
        ]);

        $pdo->prepare(
            "INSERT INTO assets.handover (
                id, client_id, site_id, coverage_id, survey_id, signed_by, file_id, effective_date,
                state, revision, tp_signed_by, tp_proof_id, tp_signed_at, pk_signed_by, pk_proof_id, pk_signed_at
            ) VALUES (
                :hid::uuid, :cid::uuid, :sid::uuid, :covid::uuid, :suid::uuid, :mid::uuid, :fid::uuid, '2026-08-01',
                'signed', 3, :tp::uuid, :fid::uuid, clock_timestamp(), :pk::uuid, :fid::uuid, clock_timestamp()
            )"
        )->execute([
            'hid' => $handoverId,
            'cid' => self::CLIENT_A,
            'sid' => $siteId,
            'covid' => $coverageId,
            'suid' => $surveyId,
            'mid' => $mandateId,
            'fid' => $fileId,
            'tp' => self::PERSON_OWTP,
            'pk' => '10000000-1111-4222-8333-000000000004',
        ]);

        return $handoverId;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function seedCompletedWoWith30DayWarranty(): array
    {
        $pdo = $this->ownerPdo();
        $origAssetId = (string) Str::uuid();
        $replacementAssetId = (string) Str::uuid();
        $seedTicketId = (string) Str::uuid();
        $woId = (string) Str::uuid();
        $warrantyId = (string) Str::uuid();

        $pdo->prepare(
            "INSERT INTO assets.asset (id, client_id, site_id, code, kind, state, revision)
             VALUES (:id::uuid, :cid::uuid, :sid::uuid, :code, 'chiller', 'replaced', 2)"
        )->execute([
            'id' => $origAssetId,
            'cid' => self::CLIENT_A,
            'sid' => self::SITE_A,
            'code' => 'CHILL-ORIG-'.Str::upper(Str::random(4)),
        ]);

        $pdo->prepare(
            "INSERT INTO assets.asset (id, client_id, site_id, code, kind, state, replaces, revision)
             VALUES (:id::uuid, :cid::uuid, :sid::uuid, :code, 'chiller', 'active', :rep::uuid, 1)"
        )->execute([
            'id' => $replacementAssetId,
            'cid' => self::CLIENT_A,
            'sid' => self::SITE_A,
            'code' => 'CHILL-REPL-'.Str::upper(Str::random(4)),
            'rep' => $origAssetId,
        ]);

        $pdo->prepare(
            "INSERT INTO svc.ticket (id, client_id, site_id, number, asset_id, first_report_at, symptom, impact, state, revision)
             VALUES (:id::uuid, :cid::uuid, :sid::uuid, :num, :aid::uuid, '2026-06-20T08:00:00Z', 'Perbaikan awal flare', 'Selesai Juni', 'closed', 2)"
        )->execute([
            'id' => $seedTicketId,
            'cid' => self::CLIENT_A,
            'sid' => self::SITE_A,
            'num' => 'NR-TKT-SEED-'.Str::upper(Str::random(6)),
            'aid' => $origAssetId,
        ]);

        $pdo->prepare(
            "INSERT INTO field.wo (id, client_id, site_id, number, ticket_id, scope, criteria, state, revision)
             VALUES (:id::uuid, :cid::uuid, :sid::uuid, :num, :tid::uuid, 'Las ulang sambungan flare kompresor', 'Tekanan vakum stabil', 'completed', 1)"
        )->execute([
            'id' => $woId,
            'cid' => self::CLIENT_A,
            'sid' => self::SITE_A,
            'num' => 'NR-WO-SEED-'.Str::upper(Str::random(6)),
            'tid' => $seedTicketId,
        ]);

        // Garansi 30 hari: 2026-06-25 s.d. 2026-07-25 (mencakup tanggal tiket 2026-07-10!)
        $pdo->prepare(
            "INSERT INTO svc.warranty (id, client_id, site_id, wo_id, asset_id, point, starts_on, ends_on, scope)
             VALUES (:id::uuid, :cid::uuid, :sid::uuid, :wid::uuid, :aid::uuid, 'Sambungan flare kompresor', '2026-06-25', '2026-07-25', 'minor_repair_30d')"
        )->execute([
            'id' => $warrantyId,
            'cid' => self::CLIENT_A,
            'sid' => self::SITE_A,
            'wid' => $woId,
            'aid' => $origAssetId,
        ]);

        return [$origAssetId, $replacementAssetId, $woId];
    }

    private function ownerPdo(): PDO
    {
        $host = (string) env('DB_HOST', 'db');
        $port = (string) env('DB_PORT', '5432');
        $db = (string) env('DB_DATABASE', 'nata_raksa');
        $ownerUser = (string) env('NR_TEST_OWNER_USER', 'nr_owner');
        $ownerPass = (string) env('NR_TEST_OWNER_PASSWORD', 'nr_owner_dev_secret');

        return new PDO(
            "pgsql:host={$host};port={$port};dbname={$db}",
            $ownerUser,
            $ownerPass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function ownerScalar(string $sql, array $params = []): mixed
    {
        $stmt = $this->ownerPdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }

    /**
     * @param  array{session: string, xsrf: string}  $auth
     */
    private function uploadVerifiedFile(array $auth, string $mandateId, string $siteId, string $purpose): string
    {
        $pngBytes = (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true
        );
        $resp = $this->withUnencryptedCookies(['nr_session' => $auth['session'], 'XSRF-TOKEN' => $auth['xsrf']])
            ->withHeaders([
                'X-XSRF-TOKEN' => $auth['xsrf'],
                'X-Mandate-Id' => $mandateId,
                'Idempotency-Key' => (string) Str::uuid(),
                'Accept' => 'application/json, application/problem+json',
            ])
            ->post('/api/v1/files', [
                'site_id' => $siteId,
                'purpose' => $purpose,
                'sha256' => hash('sha256', $pngBytes),
                'file' => UploadedFile::fake()->createWithContent('bukti.png', $pngBytes),
            ]);
        $resp->assertStatus(201);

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
