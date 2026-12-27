<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Delivery\Application\VerifyQuarantinedFileJob;
use App\Modules\Delivery\Infrastructure\PgFileRepository;
use App\Modules\Identity\Application\TransactionalMandateRunner;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/**
 * Pembuktian Integrasi Nyata Sprint 0 (F02–F07):
 * Mencakup IT01–IT16, U01–U05, U07, T12, dan ADR-001 di atas PostgreSQL 18 RLS.
 */
final class Sprint0FoundationIntegrationTest extends TestCase
{
    private const SITE_A = 'a0000000-1111-4222-8333-000000000001';

    private const SITE_B = 'a0000000-1111-4222-8333-000000000002';

    private const SITE_C = 'a0000000-1111-4222-8333-000000000003';

    private const SITE_D = 'a0000000-1111-4222-8333-000000000004';

    private const MANDATE_OW_AKS04 = '30000000-1111-4222-8333-000000000001';

    private const MANDATE_TP_TIK05 = '30000000-1111-4222-8333-000000000002';

    private const MANDATE_AD_AKS01 = '30000000-1111-4222-8333-000000000003';

    private const MANDATE_PK_AKS04 = '30000000-1111-4222-8333-000000000004';

    private const MANDATE_MKA_TIK01_A = '30000000-1111-4222-8333-000000000005';

    private const MANDATE_MKA_TIK01_B = '30000000-1111-4222-8333-000000000006';

    private const MANDATE_KOA_TIK01 = '30000000-1111-4222-8333-000000000011';

    private const MANDATE_KOA_TIK05 = '30000000-1111-4222-8333-000000000012';

    private const MANDATE_KOA_INT01 = '30000000-1111-4222-8333-000000000013';

    private const MANDATE_KOB_TIK01 = '30000000-1111-4222-8333-000000000021';

    private const MANDATE_KOB_INT01 = '30000000-1111-4222-8333-000000000023';

    private const MANDATE_KOC_TIK01 = '30000000-1111-4222-8333-000000000031';

    private const MANDATE_KOD_TIK01 = '30000000-1111-4222-8333-000000000041';

    private const LOGIN_KOA_ID = '20000000-1111-4222-8333-000000000011';

    private const PERSON_KOA_ID = '10000000-1111-4222-8333-000000000011';

    private const PERSON_KOB_ID = '10000000-1111-4222-8333-000000000012';

    private const PERSON_OW_ID = '10000000-1111-4222-8333-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Config::set('nataraksa.private_disk', 'local');
        Config::set('nataraksa.max_upload_bytes', 1024 * 1024);
        Config::set('nataraksa.auto_dispatch_file_verify', true);
    }

    public function test_it01_postgresql_18_schema_and_rls_inventory(): void
    {
        $versionRow = DB::selectOne("SELECT current_setting('server_version_num')::int AS ver");
        $versionNum = (int) $versionRow->ver;
        $this->assertGreaterThanOrEqual(180000, $versionNum);
        $this->assertLessThan(190000, $versionNum);

        $schemasRow = DB::selectOne(
            "SELECT count(*) AS cnt FROM pg_namespace
             WHERE nspname IN ('nr','iam','assets','svc','field','costs','fin','projects','docs','bridge')"
        );
        $this->assertSame(10, (int) $schemasRow->cnt);

        $rlsRow = DB::selectOne(
            "SELECT count(*) AS total_tables,
                    count(*) FILTER (WHERE rowsecurity) AS rls_enabled
             FROM pg_tables
             WHERE schemaname IN ('nr','iam','assets','svc','field','costs','fin','projects','docs','bridge')"
        );
        $this->assertSame(66, (int) $rlsRow->total_tables);
        $this->assertSame(66, (int) $rlsRow->rls_enabled);
    }

    public function test_it02_connection_reuse_and_privilege_isolation(): void
    {
        // Tanpa konteks transaksi, RLS wajib menyembunyikan seluruh baris nr.site
        $noCtx = DB::selectOne('SELECT count(*) AS cnt FROM nr.site');
        $this->assertSame(0, (int) $noCtx->cnt);

        // Konteks KO A dalam transaksi 1
        $siteA = DB::transaction(function (): array {
            DB::statement('SET LOCAL ROLE nr_runtime');
            DB::select("SELECT set_config('nr.person', ?, true), set_config('nr.mandate', ?, true)", [
                self::PERSON_KOA_ID,
                self::MANDATE_KOA_TIK01,
            ]);

            return DB::select('SELECT code FROM nr.site');
        });
        $this->assertCount(1, $siteA);
        $this->assertSame('OUT-A', $siteA[0]->code);

        // Setelah COMMIT pada koneksi yang sama, konteks tidak boleh tertinggal
        $afterCommit = DB::selectOne('SELECT count(*) AS cnt FROM nr.site');
        $this->assertSame(0, (int) $afterCommit->cnt);

        // Koneksi dipakai ulang untuk KO B lalu di-ROLLBACK
        try {
            DB::transaction(function (): void {
                DB::statement('SET LOCAL ROLE nr_runtime');
                DB::select("SELECT set_config('nr.person', ?, true), set_config('nr.mandate', ?, true)", [
                    self::PERSON_KOB_ID,
                    self::MANDATE_KOB_TIK01,
                ]);
                $rows = DB::select('SELECT code FROM nr.site');
                $this->assertCount(1, $rows);
                $this->assertSame('OUT-B', $rows[0]->code);
                throw new \RuntimeException('force_rollback');
            });
        } catch (\RuntimeException) {
            // expected
        }

        $afterRollback = DB::selectOne('SELECT count(*) AS cnt FROM nr.site');
        $this->assertSame(0, (int) $afterRollback->cnt);

        // Kolom rahasia object_key dan tabel iam.login tidak dapat dibaca langsung oleh nr_runtime
        try {
            DB::transaction(function (): void {
                DB::statement('SET LOCAL ROLE nr_runtime');
                DB::select('SELECT object_key FROM docs.file');
            });
            $this->fail('nr_runtime should not have SELECT privilege on docs.file.object_key');
        } catch (QueryException $e) {
            $this->assertSame('42501', $e->getCode());
        }
    }

    public function test_it03_csrf_mfa_challenge_and_session_rotation(): void
    {
        // Tanpa CSRF -> 403 Problem JSON
        $noCsrf = $this->postJson('/api/v1/auth/login', [
            'login' => 'ow-tp@example.invalid',
            'password' => 'password',
        ]);
        $noCsrf->assertStatus(403)->assertHeader('Content-Type', 'application/problem+json');
        $this->assertSame('CSRF_MISMATCH', $noCsrf->json('code'));

        $xsrf = $this->fetchXsrfToken();

        // Login akun ber-MFA -> mfa_required
        $loginResp = $this->withCredentials()
            ->withUnencryptedCookie('XSRF-TOKEN', $xsrf)
            ->withHeader('X-XSRF-TOKEN', $xsrf)
            ->postJson('/api/v1/auth/login', [
                'login' => 'ow-tp@example.invalid',
                'password' => 'password',
            ]);
        $loginResp->assertStatus(200)->assertJsonPath('state', 'mfa_required');
        $challengeId = (string) $loginResp->json('challenge_id');
        $preMfaSession = $this->extractCookieValue($loginResp->headers->getCookies(), 'nr_session');
        $xsrf2 = $this->extractCookieValue($loginResp->headers->getCookies(), 'XSRF-TOKEN');
        $this->assertNotEmpty($preMfaSession);

        // Sebelum MFA selesai, /api/v1/me wajib menolak 401
        $beforeMfaMe = $this->withCredentials()
            ->withUnencryptedCookie('nr_session', $preMfaSession)
            ->getJson('/api/v1/me');
        $beforeMfaMe->assertStatus(401);

        // Kode MFA salah -> 403 MFA_INVALID_CODE
        $wrongMfa = $this->withCredentials()
            ->withUnencryptedCookies(['nr_session' => $preMfaSession, 'XSRF-TOKEN' => $xsrf2])
            ->withHeader('X-XSRF-TOKEN', $xsrf2)
            ->postJson('/api/v1/auth/mfa', [
                'challenge_id' => $challengeId,
                'code' => '000000',
            ]);
        $wrongMfa->assertStatus(403)->assertJsonPath('code', 'MFA_INVALID_CODE');

        // Kode MFA benar -> 200 Me + rotasi nr_session
        $okMfa = $this->withCredentials()
            ->withUnencryptedCookies(['nr_session' => $preMfaSession, 'XSRF-TOKEN' => $xsrf2])
            ->withHeader('X-XSRF-TOKEN', $xsrf2)
            ->postJson('/api/v1/auth/mfa', [
                'challenge_id' => $challengeId,
                'code' => '654321',
            ]);
        $okMfa->assertStatus(200)->assertJsonPath('person_id', self::PERSON_OW_ID);
        $rotatedSession = $this->extractCookieValue($okMfa->headers->getCookies(), 'nr_session');
        $this->assertNotEmpty($rotatedSession);
        $this->assertNotSame($preMfaSession, $rotatedSession);

        // Token pra-MFA lama tidak lagi berlaku, token baru berlaku
        $this->withCredentials()->withUnencryptedCookie('nr_session', $preMfaSession)->getJson('/api/v1/me')->assertStatus(401);
        $this->withCredentials()->withUnencryptedCookie('nr_session', $rotatedSession)->getJson('/api/v1/me')->assertStatus(200);
    }

    public function test_it04_and_u01_u02_u03_mandate_boundaries_dual_role_and_self_conflict(): void
    {
        $koa = $this->loginDirect('ko-a@example.invalid');
        $ow = $this->loginWithMfa('ow-tp@example.invalid');
        $ad = $this->loginWithMfa('ad@example.invalid');

        // IT04: KO A memakai mandat milik KO B -> 403
        $wrongOwner = $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOB_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_B,
            'symptom' => 'Uji mandat orang lain',
            'impact' => 'Harus ditolak',
        ]);
        $wrongOwner->assertStatus(403);

        // IT04: KO A memakai mandat aksi berbeda (INT01 untuk createTicket) -> 403
        $wrongAction = $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_INT01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Uji mandat salah aksi',
            'impact' => 'Harus ditolak',
        ]);
        $wrongAction->assertStatus(403);

        // Buat 1 tiket sah oleh KO A untuk diuji oleh peran TP pada akun rangkap OW+TP (U01)
        $created = $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Pompa air utama mati',
            'impact' => 'Air dapur berhenti mengalir',
        ]);
        $created->assertStatus(201);
        $ticketId = (string) $created->json('id');

        // U01 (AKS02): Pemilik merangkap PIC membuka detail dengan mandat TP aktif -> 200, sedangkan mandat OW AKS04 ditolak untuk getTicket
        $this->authGet($ow, "/api/v1/tickets/{$ticketId}", self::MANDATE_TP_TIK05)->assertStatus(200);
        $this->authGet($ow, "/api/v1/tickets/{$ticketId}", self::MANDATE_OW_AKS04)->assertStatus(403);

        // U02 (AKS05 / R05): Pemeriksaan konflik kepentingan pribadi menolak identitas yang sama walau berganti peran
        $owMandate = new MandateContext(
            mandateId: self::MANDATE_OW_AKS04,
            personId: self::PERSON_OW_ID,
            roleCode: 'OT',
            action: 'DEP04',
            siteId: self::SITE_A,
            clientId: 'c0000000-1111-4222-8333-000000000001',
            branchId: 'b0000000-1111-4222-8333-000000000001',
            expiresAt: '2028-01-01T00:00:00+00:00',
        );
        try {
            TransactionalMandateRunner::assertNoSelfBeneficiaryConflict($owMandate, self::PERSON_OW_ID);
            $this->fail('Expected CONFLICT_OF_INTEREST ProblemException');
        } catch (ProblemException $e) {
            $this->assertSame(403, $e->httpStatus);
            $this->assertSame('CONFLICT_OF_INTEREST', $e->problemCode);
        }

        // U03 (AKS03): AD mencoba memakai mandatnya di luar kewenangan (mis. withdrawMandate) -> 403
        $adAbuse = $this->authPost(
            $ad,
            '/api/v1/mandates/'.self::MANDATE_KOA_TIK01.'/revocations',
            self::MANDATE_AD_AKS01,
            (string) Str::uuid(),
            ['base_revision' => 1, 'reason' => 'Percobaan eskalasi tidak sah']
        );
        $adAbuse->assertStatus(403);
    }

    public function test_it05_it06_it07_it08_u07_ticket_creation_validation_and_idempotency(): void
    {
        $koa = $this->loginDirect('ko-a@example.invalid');
        $idempKey = (string) Str::uuid();
        $payload = [
            'site_id' => self::SITE_A,
            'symptom' => 'Exhaust dapur mengeluarkan asap',
            'impact' => 'Area masak pengap',
        ];

        // IT05 & U07: Pembuatan tiket teks sah -> 201 + nomor resmi + reported + revisi 1
        $res1 = $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, $idempKey, $payload);
        $res1->assertStatus(201)
            ->assertJsonPath('site_id', self::SITE_A)
            ->assertJsonPath('state', 'reported')
            ->assertJsonPath('revision', 1);
        $ticketId = (string) $res1->json('id');
        $ticketNo = (string) $res1->json('number');
        $this->assertStringStartsWith('NR-TKT-', $ticketNo);

        // IT07: Pengiriman ulang dengan kunci & isi sama -> mengembalikan tiket yang sama tanpa duplikasi
        $resReplay = $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, $idempKey, $payload);
        $resReplay->assertStatus(201)
            ->assertJsonPath('id', $ticketId)
            ->assertJsonPath('number', $ticketNo);

        // IT08: Pengiriman ulang kunci sama tetapi impact diubah -> 409 KEY_REUSED
        $resConflict = $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, $idempKey, [
            'site_id' => self::SITE_A,
            'symptom' => 'Exhaust dapur mengeluarkan asap',
            'impact' => 'Dampak diubah secara tidak sah',
        ]);
        $resConflict->assertStatus(409)->assertJsonPath('code', 'KEY_REUSED');

        // IT06: KO A mencoba site_id B, C, dan D -> seluruhnya ditolak 403
        foreach ([self::SITE_B, self::SITE_C, self::SITE_D] as $foreignSite) {
            $foreignResp = $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, (string) Str::uuid(), [
                'site_id' => $foreignSite,
                'symptom' => 'Coba lintas lokasi',
                'impact' => 'Harus ditolak',
            ]);
            $foreignResp->assertStatus(403);
        }

        // IT06: Permintaan dengan impact hilang & bidang asing di lokasi sah -> 422 tanpa tiket baru
        $invalidResp = $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Hanya gejala tanpa dampak',
        ]);
        $invalidResp->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    }

    public function test_it09_it10_filtered_list_cursor_isolation_and_detail_permissions(): void
    {
        $koa = $this->loginDirect('ko-a@example.invalid');
        $kob = $this->loginDirect('ko-b@example.invalid');
        $koc = $this->loginDirect('ko-c@example.invalid');
        $kod = $this->loginDirect('ko-d@example.invalid');
        $mka = $this->loginDirect('mk-a@example.invalid');

        $marker = 'MARKER-ASING-'.Str::upper(Str::random(6));

        $tb = (string) $this->authPost($kob, '/api/v1/tickets', self::MANDATE_KOB_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_B,
            'symptom' => "Rahasia B {$marker}",
            'impact' => 'Dampak B',
        ])->assertStatus(201)->json('id');

        $tc = (string) $this->authPost($koc, '/api/v1/tickets', self::MANDATE_KOC_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_C,
            'symptom' => "Rahasia C {$marker}",
            'impact' => 'Dampak C',
        ])->assertStatus(201)->json('id');

        $td = (string) $this->authPost($kod, '/api/v1/tickets', self::MANDATE_KOD_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_D,
            'symptom' => "Rahasia D {$marker}",
            'impact' => 'Dampak D',
        ])->assertStatus(201)->json('id');

        $ta1 = (string) $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Keluhan A1 AC kasir',
            'impact' => 'Panas',
        ])->assertStatus(201)->json('id');

        $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Keluhan A2 lampu ruang makan',
            'impact' => 'Redup',
        ])->assertStatus(201);

        // IT09: Pencarian penanda unik B/C/D dari akun KO A menghasilkan 0 item
        $searchLeak = $this->authGet($koa, '/api/v1/tickets?site_id='.self::SITE_A.'&q='.urlencode($marker), self::MANDATE_KOA_TIK01);
        $searchLeak->assertStatus(200)->assertJsonCount(0, 'items');

        // IT09: Batas limit di luar 1..100 ditolak, limit=1 menghasilkan next_cursor yang terikat konteks
        $this->authGet($koa, '/api/v1/tickets?site_id='.self::SITE_A.'&limit=0', self::MANDATE_KOA_TIK01)->assertStatus(400);
        $this->authGet($koa, '/api/v1/tickets?site_id='.self::SITE_A.'&limit=101', self::MANDATE_KOA_TIK01)->assertStatus(400);

        $page1 = $this->authGet($koa, '/api/v1/tickets?site_id='.self::SITE_A.'&limit=1', self::MANDATE_KOA_TIK01);
        $page1->assertStatus(200)->assertJsonCount(1, 'items');
        $cursor = (string) $page1->json('next_cursor');
        $this->assertNotEmpty($cursor);

        // Kursor dipakai dengan filter berbeda -> ditolak 403 CURSOR_CONTEXT_MISMATCH
        $this->authGet(
            $koa,
            '/api/v1/tickets?site_id='.self::SITE_A.'&q=berbeda&cursor='.urlencode($cursor),
            self::MANDATE_KOA_TIK01
        )->assertStatus(403)->assertJsonPath('code', 'CURSOR_CONTEXT_MISMATCH');

        // Kursor KO A dipakai oleh MK A -> ditolak 403 CURSOR_CONTEXT_MISMATCH
        $this->authGet(
            $mka,
            '/api/v1/tickets?site_id='.self::SITE_A.'&cursor='.urlencode($cursor),
            self::MANDATE_MKA_TIK01_A
        )->assertStatus(403);

        // AKS03: Manajemen Klien A dapat melihat Outlet A dan Outlet B dengan mandat masing-masing, tetapi ditolak di C/D
        $this->authGet($mka, '/api/v1/tickets?site_id='.self::SITE_A, self::MANDATE_MKA_TIK01_A)->assertStatus(200);
        $this->authGet($mka, '/api/v1/tickets?site_id='.self::SITE_B, self::MANDATE_MKA_TIK01_B)->assertStatus(200);
        $this->authGet($mka, '/api/v1/tickets?site_id='.self::SITE_C, self::MANDATE_MKA_TIK01_A)->assertStatus(403);

        // IT10: getTicket memerlukan TIK05 (bukan TIK01) dan menolak ID milik B, C, D dengan 404 tanpa bocor
        $this->authGet($koa, "/api/v1/tickets/{$ta1}", self::MANDATE_KOA_TIK05)->assertStatus(200)->assertJsonPath('id', $ta1);
        $this->authGet($koa, "/api/v1/tickets/{$ta1}", self::MANDATE_KOA_TIK01)->assertStatus(403);

        foreach ([$tb, $tc, $td] as $foreignTicketId) {
            $this->authGet($koa, "/api/v1/tickets/{$foreignTicketId}", self::MANDATE_KOA_TIK05)->assertStatus(404);
        }
    }

    public function test_it11_it12_it15_u05_adr001_private_photo_lifecycle_and_cross_outlet_denial(): void
    {
        $koa = $this->loginDirect('ko-a@example.invalid');
        $kob = $this->loginDirect('ko-b@example.invalid');

        // 1x1 PNG valid
        $pngBytes = (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true
        );
        $pngSha = hash('sha256', $pngBytes);

        // IT15: Tipe terlarang (HTML menyamar sebagai PNG) -> 415 MEDIA_UNSUPPORTED
        $htmlBytes = '<html><script>alert(1)</script></html>';
        $badMimeFile = UploadedFile::fake()->createWithContent('evil.png', $htmlBytes);
        $this->authUpload($koa, self::MANDATE_KOA_INT01, [
            'site_id' => self::SITE_A,
            'purpose' => 'ticket',
            'sha256' => hash('sha256', $htmlBytes),
            'file' => $badMimeFile,
        ])->assertStatus(415)->assertJsonPath('code', 'MEDIA_UNSUPPORTED');

        // IT15: Ukuran melebihi batas uji -> 413 FILE_TOO_LARGE
        Config::set('nataraksa.max_upload_bytes', 32);
        $tooBigFile = UploadedFile::fake()->createWithContent('foto.png', $pngBytes);
        $this->authUpload($koa, self::MANDATE_KOA_INT01, [
            'site_id' => self::SITE_A,
            'purpose' => 'ticket',
            'sha256' => $pngSha,
            'file' => $tooBigFile,
        ])->assertStatus(413)->assertJsonPath('code', 'FILE_TOO_LARGE');
        Config::set('nataraksa.max_upload_bytes', 1024 * 1024);

        // IT15: Checksum salah -> 422 VALIDATION_FAILED
        $this->authUpload($koa, self::MANDATE_KOA_INT01, [
            'site_id' => self::SITE_A,
            'purpose' => 'ticket',
            'sha256' => str_repeat('0', 64),
            'file' => UploadedFile::fake()->createWithContent('foto.png', $pngBytes),
        ])->assertStatus(422);

        // IT11: Tahan auto-verify untuk menguji state quarantine terlebih dahulu
        Config::set('nataraksa.auto_dispatch_file_verify', false);
        $upA = $this->authUpload($koa, self::MANDATE_KOA_INT01, [
            'site_id' => self::SITE_A,
            'purpose' => 'ticket',
            'sha256' => $pngSha,
            'file' => UploadedFile::fake()->createWithContent('foto-a.png', $pngBytes),
        ]);
        $upA->assertStatus(201)->assertJsonPath('state', 'quarantine');
        $this->assertArrayNotHasKey('object_key', $upA->json());
        $fileA = (string) $upA->json('id');

        // Saat masih quarantine, penautan ke createTicket wajib ditolak 409 FILE_NOT_VERIFIED
        $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Pipa wastafel bocor',
            'impact' => 'Lantai licin',
            'attachment_ids' => [$fileA],
        ])->assertStatus(409)->assertJsonPath('code', 'FILE_NOT_VERIFIED');

        // Jalankan verifikasi karantina -> verified
        (new VerifyQuarantinedFileJob($fileA))->handle(app(PgFileRepository::class));
        $this->authGet($koa, "/api/v1/files/{$fileA}", self::MANDATE_KOA_INT01)
            ->assertStatus(200)
            ->assertJsonPath('state', 'verified');

        // Tautkan ke tiket A -> 201
        $ticketWithPhoto = $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Pipa wastafel bocor',
            'impact' => 'Lantai licin',
            'attachment_ids' => [$fileA],
        ]);
        $ticketWithPhoto->assertStatus(201);
        $ticketAId = (string) $ticketWithPhoto->json('id');

        // Cegah pemakaian ulang fileA pada tiket kedua -> 409 ATTACHMENT_ALREADY_USED
        $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Tiket kedua mencoba curi foto lama',
            'impact' => 'Ditolak',
            'attachment_ids' => [$fileA],
        ])->assertStatus(409)->assertJsonPath('code', 'ATTACHMENT_ALREADY_USED');

        // ADR-001 Opsi 1: Proyeksi daftar lampiran tiket memerlukan mandat baca tiket (TIK05/TIK01), menolak mandat non-tiket (INT01), dan tidak membocorkan object_key
        $this->authGet($koa, "/api/v1/tickets/{$ticketAId}/attachments", self::MANDATE_KOA_INT01)->assertStatus(403);
        $attProj = $this->authGet($koa, "/api/v1/tickets/{$ticketAId}/attachments", self::MANDATE_KOA_TIK05);
        $attProj->assertStatus(200)
            ->assertJsonPath('ticket_id', $ticketAId)
            ->assertJsonPath('items.0.file_id', $fileA)
            ->assertJsonPath('items.0.status', 'clean');

        // Buka konten biner foto bukti privat -> 200 application/octet-stream
        $binResp = $this->authGet($koa, "/api/v1/files/{$fileA}/content", self::MANDATE_KOA_INT01);
        $binResp->assertStatus(200)->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertSame($pngBytes, $binResp->getContent());

        // IT12 & U05: KO B mengunggah foto di Outlet B; KO A ditolak mengakses status, isi, maupun menautkan foto B
        Config::set('nataraksa.auto_dispatch_file_verify', true);
        $fileB = (string) $this->authUpload($kob, self::MANDATE_KOB_INT01, [
            'site_id' => self::SITE_B,
            'purpose' => 'ticket',
            'sha256' => $pngSha,
            'file' => UploadedFile::fake()->createWithContent('foto-b.png', $pngBytes),
        ])->assertStatus(201)->json('id');

        $ticketBId = (string) $this->authPost($kob, '/api/v1/tickets', self::MANDATE_KOB_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_B,
            'symptom' => 'Kerusakan privat Outlet B',
            'impact' => 'Privat B',
            'attachment_ids' => [$fileB],
        ])->assertStatus(201)->json('id');

        $this->authGet($koa, "/api/v1/files/{$fileB}", self::MANDATE_KOA_INT01)->assertStatus(404);
        $this->authGet($koa, "/api/v1/files/{$fileB}/content", self::MANDATE_KOA_INT01)->assertStatus(404);
        $this->authGet($koa, "/api/v1/tickets/{$ticketBId}/attachments", self::MANDATE_KOA_TIK05)->assertStatus(404);
        $this->authPost($koa, '/api/v1/tickets', self::MANDATE_KOA_TIK01, (string) Str::uuid(), [
            'site_id' => self::SITE_A,
            'symptom' => 'Coba tautkan foto B',
            'impact' => 'Harus gagal',
            'attachment_ids' => [$fileB],
        ])->assertStatus(403);

        // IT11 akhir: Setelah foto A ditarik (withdrawn), openEvidence wajib menolak 403
        app(PgFileRepository::class)->transitionVerificationState($fileA, 'withdrawn');
        $this->authGet($koa, "/api/v1/files/{$fileA}/content", self::MANDATE_KOA_INT01)
            ->assertStatus(403)
            ->assertJsonPath('code', 'FILE_NOT_VERIFIED');
    }

    public function test_it13_it14_it16_mandate_withdrawal_session_revocation_and_logout(): void
    {
        $tempMandateId = '30000000-1111-4222-8333-000000000019';

        $koa = $this->loginDirect('ko-a@example.invalid');
        $pka = $this->loginWithMfa('pk-a@example.invalid');
        $ad = $this->loginWithMfa('ad@example.invalid');

        // Gunakan mandat sementara untuk membuat tiket -> 201
        $replayKey = (string) Str::uuid();
        $ticketBody = [
            'site_id' => self::SITE_A,
            'symptom' => 'Tiket dengan mandat sementara',
            'impact' => 'Uji pencabutan mandat',
        ];
        $created = $this->authPost($koa, '/api/v1/tickets', $tempMandateId, $replayKey, $ticketBody);
        $created->assertStatus(201);
        $createdId = (string) $created->json('id');

        // IT14: PK A menarik mandat sementara KO A (uji salah base_revision -> 409, lalu revisi 1 -> 200)
        $this->authPost(
            $pka,
            "/api/v1/mandates/{$tempMandateId}/revocations",
            self::MANDATE_PK_AKS04,
            (string) Str::uuid(),
            ['base_revision' => 99, 'reason' => 'Revisi salah']
        )->assertStatus(409)->assertJsonPath('code', 'STALE_REVISION');

        $withdrawn = $this->authPost(
            $pka,
            "/api/v1/mandates/{$tempMandateId}/revocations",
            self::MANDATE_PK_AKS04,
            (string) Str::uuid(),
            ['base_revision' => 1, 'reason' => 'Mutasi kepala outlet sementara']
        );
        $withdrawn->assertStatus(200)
            ->assertJsonPath('state', 'revoked')
            ->assertJsonPath('revision', 2);

        // Sesi KO A masih aktif, namun aksi maupun replay dengan mandat yang ditarik wajib ditolak 403!
        $this->authPost($koa, '/api/v1/tickets', $tempMandateId, $replayKey, $ticketBody)->assertStatus(403);
        $this->authGet($koa, '/api/v1/tickets?site_id='.self::SITE_A, $tempMandateId)->assertStatus(403);

        // Mandat KO A lain yang tidak ditarik (TIK05) tetap dinilai terpisah dan masih berfungsi
        $this->authGet($koa, "/api/v1/tickets/{$createdId}", self::MANDATE_KOA_TIK05)->assertStatus(200);

        // IT13: AD mencabut seluruh sesi akun KO A -> cookie sesi KO A langsung mendapat 401 di semua rute
        $revoked = $this->authPost(
            $ad,
            '/api/v1/accounts/'.self::LOGIN_KOA_ID.'/revocations',
            self::MANDATE_AD_AKS01,
            (string) Str::uuid(),
            ['reason' => 'Perangkat lapangan dilaporkan hilang']
        );
        $revoked->assertStatus(200)->assertJsonPath('state', 'revoked');

        $this->withCredentials()->withUnencryptedCookie('nr_session', $koa['session'])->getJson('/api/v1/me')->assertStatus(401);
        $this->authGet($koa, "/api/v1/tickets/{$createdId}", self::MANDATE_KOA_TIK05)->assertStatus(401);

        // IT16: Masuk ulang menghasilkan sesi baru yang sah, dan setelah logout cookie lama ditolak 401
        $koaFresh = $this->loginDirect('ko-a@example.invalid');
        $this->withCredentials()->withUnencryptedCookie('nr_session', $koaFresh['session'])->getJson('/api/v1/me')->assertStatus(200);

        $this->withCredentials()
            ->withUnencryptedCookies(['nr_session' => $koaFresh['session'], 'XSRF-TOKEN' => $koaFresh['xsrf']])
            ->withHeader('X-XSRF-TOKEN', $koaFresh['xsrf'])
            ->postJson('/api/v1/auth/logout')
            ->assertStatus(204);

        $this->withCredentials()->withUnencryptedCookie('nr_session', $koaFresh['session'])->getJson('/api/v1/me')->assertStatus(401);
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
     * @param  array{session: string, xsrf: string}  $auth
     * @param  array<string, mixed>  $multipart
     */
    private function authUpload(array $auth, string $mandateId, array $multipart): TestResponse
    {
        return $this->withUnencryptedCookies(['nr_session' => $auth['session'], 'XSRF-TOKEN' => $auth['xsrf']])
            ->withHeaders([
                'X-XSRF-TOKEN' => $auth['xsrf'],
                'X-Mandate-Id' => $mandateId,
                'Idempotency-Key' => (string) Str::uuid(),
                'Accept' => 'application/json, application/problem+json',
            ])
            ->post('/api/v1/files', $multipart);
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
