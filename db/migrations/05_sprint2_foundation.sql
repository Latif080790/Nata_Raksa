-- NR-DOC-011 / NR-DOC-012 Sprint 2 Forward Migration (S2-T01 s.d. S2-T07)
-- Mencakup WO01–WO05, POR02 (syncPull), RAB01–RAB05, BEL01–BEL03, DEP01–DEP05, dan KEU01–KEU04.
-- Dijalankan setelah 04_sprint1_foundation.sql tanpa mengubah 01_schema.sql atau 02_controls.sql.

BEGIN;

-- ============================================================================
-- 1. Perluasan Kolom Kompatibel pada Tabel Baseline Tahap 2
-- ============================================================================

-- WO01 & RAB01: Klasifikasi biaya dan hasil uji fungsi pada field.wo
ALTER TABLE field.wo
  ADD COLUMN IF NOT EXISTS classification text
    CHECK (classification IN ('warranty', 'retainer_covered', 'billable_corrective', 'held_k01')),
  ADD COLUMN IF NOT EXISTS classified_by uuid,
  ADD COLUMN IF NOT EXISTS classification_proof_id uuid,
  ADD COLUMN IF NOT EXISTS test_result text;

-- WO02: Revisi penawaran, alasan penolakan, dan waktu jawaban pada field.assignment
ALTER TABLE field.assignment
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  ADD COLUMN IF NOT EXISTS decline_reason text,
  ADD COLUMN IF NOT EXISTS answered_at timestamptz;

-- WO04: Mode pemeriksaan QC (onsite atau remote dengan fail-safe I03) pada field.qc
ALTER TABLE field.qc
  ADD COLUMN IF NOT EXISTS mode text NOT NULL DEFAULT 'onsite'
    CHECK (mode IN ('onsite', 'remote'));

-- RAB02 & RAB05: Lingkup, mata uang, dan tautan revisi pengganti pada costs.quote
ALTER TABLE costs.quote
  ADD COLUMN IF NOT EXISTS scope text,
  ADD COLUMN IF NOT EXISTS currency text NOT NULL DEFAULT 'IDR',
  ADD COLUMN IF NOT EXISTS superseded_by uuid;

-- BEL02: Revisi, deskripsi belanja, dan keputusan otorisasi pada costs.purchase
ALTER TABLE costs.purchase
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  ADD COLUMN IF NOT EXISTS description text,
  ADD COLUMN IF NOT EXISTS decision_reason text,
  ADD COLUMN IF NOT EXISTS decision_proof_id uuid;

-- BEL03: Bukti mutasi stok pada costs.stock_move
ALTER TABLE costs.stock_move
  ADD COLUMN IF NOT EXISTS proof_id uuid;

-- DEP05 & KEU03: Revisi dan verifikasi invoice pada fin.invoice
ALTER TABLE fin.invoice
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  ADD COLUMN IF NOT EXISTS verified_by uuid,
  ADD COLUMN IF NOT EXISTS verified_proof_id uuid,
  ADD COLUMN IF NOT EXISTS verified_at timestamptz;

-- KEU04: Status, revisi, dan penutupan periode pada fin.reconciliation
ALTER TABLE fin.reconciliation
  ADD COLUMN IF NOT EXISTS state text NOT NULL DEFAULT 'matched'
    CHECK (state IN ('matched', 'discrepancy', 'closed')),
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  ADD COLUMN IF NOT EXISTS proof_id uuid,
  ADD COLUMN IF NOT EXISTS closed_by uuid,
  ADD COLUMN IF NOT EXISTS closed_proof_id uuid,
  ADD COLUMN IF NOT EXISTS closed_at timestamptz;

-- ============================================================================
-- 2. Enam Tabel Staging Tahap 2 (Total Tabel RLS 10 Skema: 69 -> 75)
-- ============================================================================

-- BEL01: Permintaan material per WO dan pengecekan stok bebas oleh gudang (GD)
CREATE TABLE IF NOT EXISTS costs.material_request (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wo_id uuid NOT NULL,
  requester_id uuid NOT NULL REFERENCES iam.person(id),
  sku text NOT NULL,
  qty numeric(18,4) NOT NULL CHECK (qty > 0),
  unit text NOT NULL,
  allocated_qty numeric(18,4) NOT NULL DEFAULT 0 CHECK (allocated_qty >= 0),
  state text NOT NULL DEFAULT 'requested'
    CHECK (state IN ('requested', 'allocated', 'insufficient_stock')),
  revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  checked_by uuid,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id, site_id) REFERENCES nr.site(client_id, id),
  UNIQUE (client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, wo_id) REFERENCES field.wo(client_id, site_id, id)
);
COMMENT ON TABLE costs.material_request IS 'Permintaan material WO dan hasil cek stok bebas gudang';
CREATE INDEX IF NOT EXISTS material_request_wo_idx ON costs.material_request (client_id, site_id, wo_id);
CREATE INDEX IF NOT EXISTS material_request_sku_idx ON costs.material_request (client_id, sku);

-- DEP01: Pengajuan isi saldo (top-up) deposit oleh FK menunggu verifikasi OT
CREATE TABLE IF NOT EXISTS fin.credit_request (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wallet_id uuid NOT NULL,
  amount bigint NOT NULL CHECK (amount > 0),
  bank_ref text NOT NULL,
  proof_id uuid NOT NULL,
  requested_by uuid NOT NULL REFERENCES iam.person(id),
  state text NOT NULL DEFAULT 'pending'
    CHECK (state IN ('pending', 'confirmed', 'rejected')),
  revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  decided_by uuid,
  decision_proof_id uuid,
  entry_id uuid,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id, site_id) REFERENCES nr.site(client_id, id),
  FOREIGN KEY (client_id, wallet_id) REFERENCES fin.wallet(client_id, id),
  FOREIGN KEY (client_id, site_id, proof_id) REFERENCES docs.file(client_id, site_id, id),
  UNIQUE (wallet_id, bank_ref)
);
COMMENT ON TABLE fin.credit_request IS 'Pengajuan isi saldo deposit menunggu konfirmasi independen OT';
CREATE INDEX IF NOT EXISTS credit_request_wallet_idx ON fin.credit_request (client_id, wallet_id);

-- KEU01: Pengajuan kasbon terkait pekerjaan menunggu keputusan OT (OT <> payee)
CREATE TABLE IF NOT EXISTS fin.advance_request (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wo_id uuid NOT NULL,
  cashbook_id uuid NOT NULL REFERENCES fin.cashbook(id),
  payee uuid NOT NULL REFERENCES iam.person(id),
  amount bigint NOT NULL CHECK (amount > 0),
  due_on date NOT NULL,
  purpose text NOT NULL,
  state text NOT NULL DEFAULT 'pending'
    CHECK (state IN ('pending', 'approved', 'rejected')),
  revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  decided_by uuid,
  decision_proof_id uuid,
  advance_id uuid,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id, site_id) REFERENCES nr.site(client_id, id),
  FOREIGN KEY (client_id, site_id, wo_id) REFERENCES field.wo(client_id, site_id, id)
);
COMMENT ON TABLE fin.advance_request IS 'Pengajuan kasbon operasional menunggu otorisasi independen OT';
CREATE INDEX IF NOT EXISTS advance_request_wo_idx ON fin.advance_request (client_id, site_id, wo_id);

-- KEU02 & DEP04: Pengajuan nota / pengecualian nota hilang sebelum masuk fin.receipt
CREATE TABLE IF NOT EXISTS fin.receipt_submission (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  quote_id uuid NOT NULL,
  amount bigint NOT NULL CHECK (amount > 0),
  proof_id uuid,
  proof_sha256 text,
  exception_reason text,
  submitted_by uuid NOT NULL REFERENCES iam.person(id),
  state text NOT NULL DEFAULT 'pending_verification'
    CHECK (state IN ('pending_verification', 'exception_pending', 'verified', 'rejected')),
  revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  exception_reviewed_by uuid,
  exception_reason_decision text,
  verified_receipt_id uuid,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id, site_id) REFERENCES nr.site(client_id, id),
  FOREIGN KEY (client_id, site_id, quote_id) REFERENCES costs.quote(client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, proof_id) REFERENCES docs.file(client_id, site_id, id),
  CHECK (proof_id IS NOT NULL OR exception_reason IS NOT NULL)
);
COMMENT ON TABLE fin.receipt_submission IS 'Antrean pengajuan nota dan pengecualian bukti sebelum diverifikasi menjadi fin.receipt';
CREATE INDEX IF NOT EXISTS receipt_submission_quote_idx ON fin.receipt_submission (client_id, site_id, quote_id);
CREATE UNIQUE INDEX IF NOT EXISTS receipt_submission_unique_hash_idx
  ON fin.receipt_submission (client_id, proof_sha256)
  WHERE proof_sha256 IS NOT NULL AND state <> 'rejected';

-- KEU03: Pengajuan pembayaran masuk, keluar, dan transfer antar-rekening berpasangan
CREATE TABLE IF NOT EXISTS fin.payment_request (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  kind text NOT NULL CHECK (kind IN ('incoming', 'outgoing', 'transfer')),
  cashbook_id uuid NOT NULL REFERENCES fin.cashbook(id),
  destination_id uuid REFERENCES fin.cashbook(id),
  invoice_id uuid,
  payable_id uuid,
  amount bigint NOT NULL CHECK (amount > 0),
  proof_id uuid NOT NULL,
  requested_by uuid NOT NULL REFERENCES iam.person(id),
  state text NOT NULL DEFAULT 'pending'
    CHECK (state IN ('pending', 'approved', 'rejected')),
  revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  decided_by uuid,
  decision_proof_id uuid,
  transfer_ref uuid,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id, site_id) REFERENCES nr.site(client_id, id),
  FOREIGN KEY (client_id, site_id, proof_id) REFERENCES docs.file(client_id, site_id, id),
  CHECK (kind <> 'transfer' OR (destination_id IS NOT NULL AND destination_id <> cashbook_id))
);
COMMENT ON TABLE fin.payment_request IS 'Pengajuan pembayaran dan transfer internal menunggu otorisasi OT';
CREATE INDEX IF NOT EXISTS payment_request_site_idx ON fin.payment_request (client_id, site_id);

-- KEU04: Pengajuan jurnal pembalik atas mutasi deposit tanpa mengubah baris historis
CREATE TABLE IF NOT EXISTS fin.correction_request (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  target_entry_id uuid NOT NULL,
  wallet_id uuid NOT NULL,
  reason text NOT NULL,
  proof_id uuid NOT NULL,
  requested_by uuid NOT NULL REFERENCES iam.person(id),
  state text NOT NULL DEFAULT 'pending'
    CHECK (state IN ('pending', 'approved', 'rejected')),
  revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  decided_by uuid,
  decision_proof_id uuid,
  reversal_entry_id uuid,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id, site_id) REFERENCES nr.site(client_id, id),
  FOREIGN KEY (client_id, wallet_id) REFERENCES fin.wallet(client_id, id),
  FOREIGN KEY (client_id, site_id, target_entry_id) REFERENCES fin.entry(client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, proof_id) REFERENCES docs.file(client_id, site_id, id)
);
COMMENT ON TABLE fin.correction_request IS 'Pengajuan koreksi mutasi deposit melalui jurnal pembalik terotorisasi';
CREATE INDEX IF NOT EXISTS correction_request_entry_idx ON fin.correction_request (client_id, target_entry_id);

-- Aktifkan & paksa RLS serta cabut akses PUBLIC pada seluruh tabel Tahap 2
DO $rls_s2$
DECLARE
  tbl text;
BEGIN
  FOREACH tbl IN ARRAY ARRAY[
    'field.wo',
    'field.assignment',
    'field.visit',
    'field.evidence',
    'field.qc',
    'field.acceptance',
    'field.sync_review',
    'costs.quote',
    'costs.line',
    'costs.rap',
    'costs.approval',
    'costs.purchase',
    'costs.stock_move',
    'costs.material_request',
    'fin.wallet',
    'fin.wallet_site',
    'fin.authority',
    'fin.obligation',
    'fin.hold',
    'fin.receipt',
    'fin.entry',
    'fin.request',
    'fin.invoice',
    'fin.invoice_line',
    'fin.cashbook',
    'fin.advance',
    'fin.cash_event',
    'fin.payable',
    'fin.reconciliation',
    'fin.credit_request',
    'fin.advance_request',
    'fin.receipt_submission',
    'fin.payment_request',
    'fin.correction_request'
  ]
  LOOP
    EXECUTE format('ALTER TABLE %s ENABLE ROW LEVEL SECURITY', tbl);
    EXECUTE format('ALTER TABLE %s FORCE ROW LEVEL SECURITY', tbl);
    EXECUTE format('REVOKE ALL ON TABLE %s FROM PUBLIC', tbl);
  END LOOP;
END
$rls_s2$;

-- ============================================================================
-- 3. Fungsi SECURITY DEFINER Tahap 2 (Anti-Rekursi RLS & Akses Dompet Gabungan)
-- ============================================================================

-- Periksa akses dompet deposit kontrak (pool multi-outlet) atau khusus 1 outlet tanpa membocorkan klien asing
CREATE OR REPLACE FUNCTION iam.can_access_wallet(
  p_client uuid,
  p_wallet uuid
) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
  SELECT EXISTS (
    SELECT 1
    FROM fin.wallet w
    JOIN iam.mandate m ON m.client_id = w.client_id
    JOIN iam.person p ON p.id = m.person_id
    JOIN iam.role r ON r.id = m.role_id
    WHERE w.id = p_wallet
      AND w.client_id = p_client
      AND m.id::text = pg_catalog.current_setting('nr.mandate', true)
      AND p.id::text = pg_catalog.current_setting('nr.person', true)
      AND p.disabled_at IS NULL
      AND m.revoked_at IS NULL
      AND pg_catalog.statement_timestamp() >= m.valid_from
      AND pg_catalog.statement_timestamp() < m.valid_to
      AND r.code IN ('FK', 'OT', 'OW', 'KK')
      AND m.action IN ('DEP01', 'DEP02', 'DEP03', 'DEP04', 'DEP05', 'KEU03', 'KEU04')
      AND (
        w.site_id IS NULL
        OR w.site_id = m.site_id
        OR EXISTS (
          SELECT 1 FROM fin.wallet_site ws
          WHERE ws.wallet_id = w.id
            AND ws.client_id = w.client_id
            AND ws.site_id = m.site_id
        )
      )
  );
$$;

-- Helper anti-rekursi RLS untuk memverifikasi apakah personel memegang penugasan aktif (accepted) pada WO
CREATE OR REPLACE FUNCTION field.person_has_accepted_assignment(
  p_client uuid,
  p_site uuid,
  p_wo uuid
) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
  SELECT EXISTS (
    SELECT 1
    FROM field.assignment a
    WHERE a.client_id = p_client
      AND a.site_id = p_site
      AND a.wo_id = p_wo
      AND a.person_id::text = pg_catalog.current_setting('nr.person', true)
      AND a.state = 'accepted'
      AND a.revoked_at IS NULL
  );
$$;

-- WO02: Daftar tawaran yang terlihat bagi FL (hanya miliknya sendiri, tanpa membuka detail penuh WO sebelum diterima) atau TP di lokasi
CREATE OR REPLACE FUNCTION field.list_visible_offers(
  p_after_ts timestamptz DEFAULT NULL,
  p_after_id uuid DEFAULT NULL,
  p_limit integer DEFAULT 25
) RETURNS TABLE (
  id uuid,
  wo_id uuid,
  scope text,
  own_fee_idr bigint,
  expires_at timestamptz,
  revision integer,
  state text,
  created_at timestamptz
)
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
  v_mandate iam.mandate%ROWTYPE;
  v_role text;
BEGIN
  SELECT m.id, m.client_id, m.site_id, m.branch_id, m.person_id, m.role_id,
    m.action, m.ceiling, m.valid_from, m.valid_to, m.revoked_at, m.issued_by,
    m.parent_id, m.evidence_ref, m.created_at, m.revision, r.code
  INTO v_mandate.id, v_mandate.client_id, v_mandate.site_id, v_mandate.branch_id,
    v_mandate.person_id, v_mandate.role_id, v_mandate.action, v_mandate.ceiling,
    v_mandate.valid_from, v_mandate.valid_to, v_mandate.revoked_at, v_mandate.issued_by,
    v_mandate.parent_id, v_mandate.evidence_ref, v_mandate.created_at, v_mandate.revision, v_role
  FROM iam.mandate m
  JOIN iam.person p ON p.id = m.person_id
  JOIN iam.role r ON r.id = m.role_id
  WHERE m.id::text = pg_catalog.current_setting('nr.mandate', true)
    AND p.id::text = pg_catalog.current_setting('nr.person', true)
    AND p.disabled_at IS NULL
    AND m.revoked_at IS NULL
    AND pg_catalog.statement_timestamp() >= m.valid_from
    AND pg_catalog.statement_timestamp() < m.valid_to
    AND m.action = 'WO02'
    AND r.code IN ('FL', 'TP');

  IF NOT FOUND THEN
    RAISE EXCEPTION 'forbidden_mandate';
  END IF;

  RETURN QUERY
  SELECT
    a.id,
    a.wo_id,
    w.scope,
    COALESCE(a.fee, 0)::bigint,
    COALESCE(a.expires_at, a.created_at + interval '24 hours'),
    a.revision,
    a.state,
    a.created_at
  FROM field.assignment a
  JOIN field.wo w ON w.id = a.wo_id AND w.client_id = a.client_id AND w.site_id = a.site_id
  WHERE a.client_id = v_mandate.client_id
    AND a.site_id = v_mandate.site_id
    AND (
      (v_role = 'FL' AND a.person_id = v_mandate.person_id)
      OR (v_role = 'TP')
    )
    AND (
      p_after_ts IS NULL
      OR a.created_at < p_after_ts
      OR (a.created_at = p_after_ts AND a.id < p_after_id)
    )
  ORDER BY a.created_at DESC, a.id DESC
  LIMIT p_limit;
END;
$$;

-- POR02 (syncPull): Daftar wo_id yang pernah ditugaskan ke personel tetapi telah dicabut/ditolak (U24)
CREATE OR REPLACE FUNCTION field.list_revoked_wo_ids(
  p_client uuid,
  p_site uuid
) RETURNS TABLE (wo_id uuid)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
  SELECT DISTINCT a.wo_id
  FROM field.assignment a
  WHERE a.client_id = p_client
    AND a.site_id = p_site
    AND a.person_id::text = pg_catalog.current_setting('nr.person', true)
    AND (a.revoked_at IS NOT NULL OR a.state IN ('declined', 'revoked', 'expired'))
    AND NOT EXISTS (
      SELECT 1 FROM field.assignment active_a
      WHERE active_a.wo_id = a.wo_id
        AND active_a.person_id = a.person_id
        AND active_a.state = 'accepted'
        AND active_a.revoked_at IS NULL
    );
$$;

-- Helper aman cek penugasan WO oleh peran TP/KO/SP tanpa terkena rekursi
CREATE OR REPLACE FUNCTION field.person_is_assigned_on_wo(
  p_wo_id uuid,
  p_person_id uuid
) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
  SELECT EXISTS (
    SELECT 1
    FROM field.assignment a
    WHERE a.wo_id = p_wo_id
      AND a.person_id = p_person_id
      AND a.state = 'accepted'
      AND a.revoked_at IS NULL
  );
$$;

-- Perluas docs.register_quarantine_file untuk menerima aksi Tahap 2
CREATE OR REPLACE FUNCTION docs.register_quarantine_file(
  p_file_id uuid,
  p_site_id uuid,
  p_purpose text,
  p_object_key text,
  p_sha256 text,
  p_mime text,
  p_bytes bigint,
  p_request_id uuid
) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
  v_mandate iam.mandate%ROWTYPE;
  v_role_code text;
BEGIN
  SELECT m.id, m.client_id, m.site_id, m.branch_id,
    m.person_id, m.role_id, m.action, m.ceiling,
    m.valid_from, m.valid_to, m.revoked_at, m.issued_by,
    m.parent_id, m.evidence_ref, m.created_at, m.revision, r.code
  INTO v_mandate.id, v_mandate.client_id, v_mandate.site_id, v_mandate.branch_id,
    v_mandate.person_id, v_mandate.role_id, v_mandate.action, v_mandate.ceiling,
    v_mandate.valid_from, v_mandate.valid_to, v_mandate.revoked_at, v_mandate.issued_by,
    v_mandate.parent_id, v_mandate.evidence_ref, v_mandate.created_at, v_mandate.revision, v_role_code
  FROM iam.mandate m
  JOIN iam.person p ON p.id = m.person_id
  JOIN iam.role r ON r.id = m.role_id
  JOIN nr.site s ON s.id = m.site_id AND s.client_id = m.client_id AND s.branch_id = m.branch_id
  WHERE m.id::text = pg_catalog.current_setting('nr.mandate', true)
    AND p.id::text = pg_catalog.current_setting('nr.person', true)
    AND p.disabled_at IS NULL
    AND m.revoked_at IS NULL
    AND pg_catalog.clock_timestamp() >= m.valid_from
    AND pg_catalog.clock_timestamp() < m.valid_to
    AND m.site_id = p_site_id
    AND m.action IN (
      'INT01', 'file.upload', 'TIK01', 'TIK02',
      'KLI01', 'KLI02', 'KLI03',
      'AUD01', 'AUD02', 'AUD03', 'AUD04',
      'AST01', 'AST04',
      'SLA01', 'SLA03', 'SLA05',
      'WO01', 'WO02', 'WO03', 'WO04', 'WO05', 'POR02',
      'RAB01', 'RAB02', 'RAB03', 'RAB04', 'RAB05',
      'BEL01', 'BEL02', 'BEL03',
      'DEP01', 'DEP02', 'DEP03', 'DEP04', 'DEP05',
      'KEU01', 'KEU02', 'KEU03', 'KEU04'
    );

  IF NOT FOUND THEN
    RAISE EXCEPTION 'forbidden_mandate';
  END IF;

  INSERT INTO docs.file (
    id, client_id, site_id, object_key, logical_id, revision, sha256, mime, bytes, state, purpose, uploader
  ) VALUES (
    p_file_id,
    v_mandate.client_id,
    p_site_id,
    p_object_key,
    p_file_id,
    1,
    p_sha256,
    p_mime,
    p_bytes,
    'quarantine',
    p_purpose,
    v_mandate.person_id
  );

  INSERT INTO iam.audit (
    client_id, site_id, actor, person_id, role_code, action, object_type, object_id,
    revision, old_value, new_value, reason, request_id
  ) VALUES (
    v_mandate.client_id,
    p_site_id,
    v_mandate.id,
    v_mandate.person_id,
    v_role_code,
    'INT01',
    'file',
    p_file_id,
    1,
    NULL,
    pg_catalog.jsonb_build_object('state', 'quarantine', 'purpose', p_purpose, 'bytes', p_bytes),
    'upload_quarantine',
    p_request_id
  );

  RETURN p_file_id;
END;
$$;

-- ============================================================================
-- 4. Kebijakan Row-Level Security (RLS) Tahap 2
-- ============================================================================

-- Perluasan baca referensi lintas-modul untuk Tahap 2 (nr.coverage, nr.terms, nr.setting, svc.ticket, docs.file)
DROP POLICY IF EXISTS nr_coverage_read_policy ON nr.coverage;
CREATE POLICY nr_coverage_read_policy ON nr.coverage
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, NULL)
    OR iam.active_client_mandate_matches(client_id, ARRAY['KLI02', 'DEP05'], ARRAY['OW', 'OP', 'TP', 'FK', 'PK', 'MK', 'OT'])
  );

DROP POLICY IF EXISTS nr_terms_read_policy ON nr.terms;
CREATE POLICY nr_terms_read_policy ON nr.terms
  FOR SELECT
  USING (
    iam.active_client_mandate_matches(
      client_id,
      ARRAY[
        'KLI02', 'SLA01', 'AUD04', 'AUD05', 'AST03', 'SLA02', 'SLA03', 'SLA05', 'TIK05',
        'RAB01', 'RAB02', 'RAB03', 'RAB04', 'RAB05', 'DEP05'
      ],
      ARRAY['OW', 'OP', 'TP', 'FK', 'OT', 'ES', 'PK', 'MK', 'SP', 'TK', 'FL', 'KO', 'PM']
    )
  );

DROP POLICY IF EXISTS nr_setting_read_policy ON nr.setting;
CREATE POLICY nr_setting_read_policy ON nr.setting
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, NULL)
    OR iam.active_client_mandate_matches(
      client_id,
      ARRAY['KLI02', 'SLA01', 'AUD05', 'SLA02', 'SLA03', 'SLA05', 'WO04', 'RAB01', 'RAB02', 'RAB03', 'RAB04', 'RAB05', 'BEL02', 'KEU02', 'KEU04'],
      NULL
    )
  );

DROP POLICY IF EXISTS docs_file_read_policy ON docs.file;
CREATE POLICY docs_file_read_policy ON docs.file
  FOR SELECT
  USING (
    (
      iam.active_mandate_matches(
        client_id,
        site_id,
        ARRAY[
          'INT01', 'file.read', 'file.upload',
          'TIK01', 'TIK02', 'TIK03', 'TIK05',
          'KLI01', 'KLI02', 'KLI03',
          'AUD01', 'AUD02', 'AUD03', 'AUD04', 'AUD05',
          'AST01', 'AST03', 'AST04',
          'SLA01', 'SLA03', 'SLA05',
          'WO01', 'WO02', 'WO03', 'WO04', 'WO05', 'POR02',
          'RAB01', 'RAB02', 'RAB03', 'RAB04', 'RAB05',
          'BEL01', 'BEL02', 'BEL03',
          'DEP01', 'DEP02', 'DEP03', 'DEP04', 'DEP05',
          'KEU01', 'KEU02', 'KEU03', 'KEU04'
        ]
      )
      AND (
        uploader::text = pg_catalog.current_setting('nr.person', true)
        OR EXISTS (
          SELECT 1 FROM svc.ticket_attachment ta
          WHERE ta.file_id = docs.file.id
            AND ta.client_id = docs.file.client_id
            AND ta.site_id = docs.file.site_id
        )
        OR iam.active_mandate_matches(
          client_id,
          site_id,
          ARRAY[
            'KLI01', 'KLI02', 'KLI03',
            'AUD01', 'AUD02', 'AUD03', 'AUD04', 'AUD05',
            'AST01', 'AST04',
            'TIK02', 'SLA01', 'SLA03', 'SLA05',
            'WO03', 'WO04', 'WO05',
            'RAB01', 'RAB02', 'RAB03', 'RAB04', 'RAB05',
            'BEL02', 'BEL03',
            'DEP01', 'DEP03', 'DEP04', 'DEP05',
            'KEU01', 'KEU02', 'KEU03', 'KEU04'
          ]
        )
      )
    )
    OR (
      iam.active_client_mandate_matches(client_id, ARRAY['KLI01', 'KLI02', 'SLA01', 'DEP01', 'DEP04', 'DEP05', 'KEU02', 'KEU03', 'KEU04'], ARRAY['OW', 'OP', 'TP', 'PK', 'FK', 'OT'])
      AND purpose IN ('document', 'qc', 'receipt')
    )
  );

-- field.wo (WO01–WO05, POR02, T14 check dari TIK05, RAB, BEL, DEP, KEU)
DROP POLICY IF EXISTS field_wo_read_s1_policy ON field.wo;
DROP POLICY IF EXISTS field_wo_read_s2_policy ON field.wo;
CREATE POLICY field_wo_read_s2_policy ON field.wo
  FOR SELECT
  USING (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY[
        'WO01', 'WO02', 'WO03', 'WO04', 'WO05', 'POR02',
        'RAB01', 'RAB02', 'RAB03', 'RAB04', 'RAB05',
        'BEL01', 'BEL02', 'BEL03',
        'DEP02', 'DEP03', 'DEP04', 'DEP05',
        'KEU01', 'KEU02', 'KEU03',
        'TIK05', 'SLA05'
      ],
      ARRAY['OW', 'OP', 'TP', 'PM', 'SP', 'ES', 'GD', 'PB', 'FK', 'OT', 'MK', 'KO', 'PK', 'KK']
    )
    OR (
      iam.active_mandate_matches(
        client_id,
        site_id,
        ARRAY['WO01', 'WO03', 'WO04', 'POR02', 'BEL01', 'BEL02', 'BEL03', 'KEU01', 'KEU02', 'SLA05'],
        ARRAY['TK', 'FL', 'SK']
      )
      AND field.person_has_accepted_assignment(client_id, site_id, id)
    )
  );

DROP POLICY IF EXISTS field_wo_insert_policy ON field.wo;
CREATE POLICY field_wo_insert_policy ON field.wo
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO01'], ARRAY['TP', 'PM'])
  );

DROP POLICY IF EXISTS field_wo_update_policy ON field.wo;
CREATE POLICY field_wo_update_policy ON field.wo
  FOR UPDATE
  USING (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['WO01', 'WO02', 'WO03', 'WO04', 'WO05', 'RAB01'],
      ARRAY['TP', 'PM', 'SP', 'TK', 'FL', 'SK', 'KO', 'PK']
    )
  )
  WITH CHECK (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['WO01', 'WO02', 'WO03', 'WO04', 'WO05', 'RAB01'],
      ARRAY['TP', 'PM', 'SP', 'TK', 'FL', 'SK', 'KO', 'PK']
    )
  );

-- field.assignment (WO02, WO03, WO04)
DROP POLICY IF EXISTS field_assignment_read_policy ON field.assignment;
CREATE POLICY field_assignment_read_policy ON field.assignment
  FOR SELECT
  USING (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['WO01', 'WO02', 'WO03', 'WO04', 'POR02'],
      ARRAY['TP', 'PM', 'SP']
    )
    OR (
      iam.active_mandate_matches(
        client_id,
        site_id,
        ARRAY['WO01', 'WO02', 'WO03', 'WO04', 'POR02', 'BEL01', 'BEL02', 'BEL03', 'KEU01', 'KEU02'],
        ARRAY['TK', 'FL', 'SK']
      )
      AND person_id::text = pg_catalog.current_setting('nr.person', true)
    )
  );

DROP POLICY IF EXISTS field_assignment_insert_policy ON field.assignment;
CREATE POLICY field_assignment_insert_policy ON field.assignment
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO02'], ARRAY['TP'])
  );

DROP POLICY IF EXISTS field_assignment_update_policy ON field.assignment;
CREATE POLICY field_assignment_update_policy ON field.assignment
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO02'], ARRAY['TP'])
    OR (
      iam.active_mandate_matches(client_id, site_id, ARRAY['WO02'], ARRAY['FL'])
      AND person_id::text = pg_catalog.current_setting('nr.person', true)
    )
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO02'], ARRAY['TP'])
    OR (
      iam.active_mandate_matches(client_id, site_id, ARRAY['WO02'], ARRAY['FL'])
      AND person_id::text = pg_catalog.current_setting('nr.person', true)
    )
  );

-- field.visit, field.evidence, field.qc, field.acceptance, field.sync_review
DROP POLICY IF EXISTS field_visit_read_policy ON field.visit;
CREATE POLICY field_visit_read_policy ON field.visit
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO03', 'WO04', 'WO05'], ARRAY['TP', 'PM', 'SP', 'TK', 'FL', 'SK'])
  );

DROP POLICY IF EXISTS field_visit_insert_policy ON field.visit;
CREATE POLICY field_visit_insert_policy ON field.visit
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO03'], ARRAY['SP', 'TK', 'FL', 'SK'])
  );

DROP POLICY IF EXISTS field_evidence_read_policy ON field.evidence;
CREATE POLICY field_evidence_read_policy ON field.evidence
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO03', 'WO04', 'WO05'], ARRAY['TP', 'PM', 'SP', 'TK', 'FL', 'SK', 'KO', 'PK'])
  );

DROP POLICY IF EXISTS field_evidence_insert_policy ON field.evidence;
CREATE POLICY field_evidence_insert_policy ON field.evidence
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO03', 'WO04'], ARRAY['SP', 'TK', 'FL', 'SK'])
  );

DROP POLICY IF EXISTS field_qc_read_policy ON field.qc;
CREATE POLICY field_qc_read_policy ON field.qc
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO04', 'WO05'], ARRAY['TP', 'OP', 'PM', 'SP', 'MK', 'KO', 'PK'])
  );

DROP POLICY IF EXISTS field_qc_insert_policy ON field.qc;
CREATE POLICY field_qc_insert_policy ON field.qc
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO04'], ARRAY['TP'])
  );

DROP POLICY IF EXISTS field_acceptance_read_policy ON field.acceptance;
CREATE POLICY field_acceptance_read_policy ON field.acceptance
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO05', 'DEP04'], ARRAY['TP', 'OP', 'MK', 'KO', 'PK', 'OT', 'FK'])
  );

DROP POLICY IF EXISTS field_acceptance_insert_policy ON field.acceptance;
CREATE POLICY field_acceptance_insert_policy ON field.acceptance
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO05'], ARRAY['KO', 'PK'])
  );

DROP POLICY IF EXISTS field_sync_review_read_policy ON field.sync_review;
CREATE POLICY field_sync_review_read_policy ON field.sync_review
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO03', 'WO04'], ARRAY['TP', 'SP', 'TK', 'FL', 'SK'])
  );

DROP POLICY IF EXISTS field_sync_review_insert_policy ON field.sync_review;
CREATE POLICY field_sync_review_insert_policy ON field.sync_review
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['WO03'], ARRAY['SP', 'TK', 'FL', 'SK'])
    AND author::text = pg_catalog.current_setting('nr.person', true)
  );

-- costs.quote, costs.line, costs.approval
DROP POLICY IF EXISTS costs_quote_read_policy ON costs.quote;
CREATE POLICY costs_quote_read_policy ON costs.quote
  FOR SELECT
  USING (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['RAB02', 'RAB03', 'RAB04', 'RAB05', 'BEL02', 'DEP02', 'DEP04', 'KEU02'],
      ARRAY['OW', 'OP', 'TP', 'ES', 'FK', 'OT', 'PK', 'PM', 'TK', 'PB', 'SP', 'FL']
    )
  );

DROP POLICY IF EXISTS costs_quote_insert_policy ON costs.quote;
CREATE POLICY costs_quote_insert_policy ON costs.quote
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['RAB02', 'RAB05'], ARRAY['ES'])
  );

DROP POLICY IF EXISTS costs_quote_update_policy ON costs.quote;
CREATE POLICY costs_quote_update_policy ON costs.quote
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['RAB02', 'RAB03', 'RAB04', 'RAB05'], ARRAY['OW', 'ES', 'FK', 'PK'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['RAB02', 'RAB03', 'RAB04', 'RAB05'], ARRAY['OW', 'ES', 'FK', 'PK'])
  );

DROP POLICY IF EXISTS costs_line_read_policy ON costs.line;
CREATE POLICY costs_line_read_policy ON costs.line
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['RAB02', 'RAB03', 'RAB04', 'RAB05'], ARRAY['OW', 'TP', 'ES', 'FK', 'PK', 'PM'])
  );

DROP POLICY IF EXISTS costs_line_insert_policy ON costs.line;
CREATE POLICY costs_line_insert_policy ON costs.line
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['RAB02', 'RAB05'], ARRAY['ES'])
  );

-- costs.rap: RAHASIA INTERNAL (T11 / U12) — DILARANG KERAS bagi peran klien (PK, MK, KO, KK)
DROP POLICY IF EXISTS costs_rap_read_policy ON costs.rap;
CREATE POLICY costs_rap_read_policy ON costs.rap
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['RAB02', 'RAB05'], ARRAY['OW', 'ES', 'FK', 'TP', 'PM'])
  );

DROP POLICY IF EXISTS costs_rap_insert_policy ON costs.rap;
CREATE POLICY costs_rap_insert_policy ON costs.rap
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['RAB02', 'RAB05'], ARRAY['ES', 'OW'])
  );

DROP POLICY IF EXISTS costs_approval_read_policy ON costs.approval;
CREATE POLICY costs_approval_read_policy ON costs.approval
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['RAB03', 'RAB04', 'RAB05'], ARRAY['OW', 'OP', 'TP', 'FK', 'PK', 'ES'])
  );

DROP POLICY IF EXISTS costs_approval_insert_policy ON costs.approval;
CREATE POLICY costs_approval_insert_policy ON costs.approval
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['RAB03', 'RAB04'], ARRAY['OP', 'TP', 'PK'])
  );

-- costs.material_request, costs.purchase, costs.stock_move
DROP POLICY IF EXISTS costs_material_req_read_policy ON costs.material_request;
CREATE POLICY costs_material_req_read_policy ON costs.material_request
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['BEL01', 'BEL02', 'BEL03'], ARRAY['SP', 'TK', 'FL', 'TP', 'GD', 'PB'])
  );

DROP POLICY IF EXISTS costs_material_req_insert_policy ON costs.material_request;
CREATE POLICY costs_material_req_insert_policy ON costs.material_request
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['BEL01'], ARRAY['SP', 'TK', 'FL', 'TP'])
  );

DROP POLICY IF EXISTS costs_material_req_update_policy ON costs.material_request;
CREATE POLICY costs_material_req_update_policy ON costs.material_request
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['BEL01'], ARRAY['GD'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['BEL01'], ARRAY['GD'])
  );

DROP POLICY IF EXISTS costs_purchase_read_policy ON costs.purchase;
CREATE POLICY costs_purchase_read_policy ON costs.purchase
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['BEL02', 'BEL03'], ARRAY['TK', 'PB', 'OT', 'OW', 'FK', 'GD', 'TP'])
  );

DROP POLICY IF EXISTS costs_purchase_insert_policy ON costs.purchase;
CREATE POLICY costs_purchase_insert_policy ON costs.purchase
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['BEL02'], ARRAY['TK', 'PB'])
  );

DROP POLICY IF EXISTS costs_purchase_update_policy ON costs.purchase;
CREATE POLICY costs_purchase_update_policy ON costs.purchase
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['BEL02'], ARRAY['OT', 'OW'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['BEL02'], ARRAY['OT', 'OW'])
  );

DROP POLICY IF EXISTS costs_stock_move_read_policy ON costs.stock_move;
CREATE POLICY costs_stock_move_read_policy ON costs.stock_move
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['BEL01', 'BEL03'], ARRAY['GD', 'TK', 'SP', 'TP', 'PB', 'FK'])
  );

DROP POLICY IF EXISTS costs_stock_move_insert_policy ON costs.stock_move;
CREATE POLICY costs_stock_move_insert_policy ON costs.stock_move
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['BEL03'], ARRAY['GD', 'TK', 'SP'])
  );

-- fin.wallet, fin.wallet_site, fin.entry, fin.hold (POOL MULTI-OUTLET via iam.can_access_wallet!)
DROP POLICY IF EXISTS fin_wallet_read_policy ON fin.wallet;
CREATE POLICY fin_wallet_read_policy ON fin.wallet
  FOR SELECT
  USING (iam.can_access_wallet(client_id, id));

DROP POLICY IF EXISTS fin_wallet_update_policy ON fin.wallet;
CREATE POLICY fin_wallet_update_policy ON fin.wallet
  FOR UPDATE
  USING (
    iam.active_client_mandate_matches(client_id, ARRAY['KEU04'], ARRAY['OT'])
  )
  WITH CHECK (
    iam.active_client_mandate_matches(client_id, ARRAY['KEU04'], ARRAY['OT'])
  );

DROP POLICY IF EXISTS fin_wallet_site_read_policy ON fin.wallet_site;
CREATE POLICY fin_wallet_site_read_policy ON fin.wallet_site
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, NULL)
    OR iam.can_access_wallet(client_id, wallet_id)
  );

DROP POLICY IF EXISTS fin_entry_read_policy ON fin.entry;
CREATE POLICY fin_entry_read_policy ON fin.entry
  FOR SELECT
  USING (iam.can_access_wallet(client_id, wallet_id));

DROP POLICY IF EXISTS fin_entry_insert_policy ON fin.entry;
CREATE POLICY fin_entry_insert_policy ON fin.entry
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP01', 'KEU04'], ARRAY['OT'])
  );

DROP POLICY IF EXISTS fin_hold_read_policy ON fin.hold;
CREATE POLICY fin_hold_read_policy ON fin.hold
  FOR SELECT
  USING (iam.can_access_wallet(client_id, wallet_id));

-- fin.obligation (RAB04, DEP03, DEP05)
DROP POLICY IF EXISTS fin_obligation_read_policy ON fin.obligation;
CREATE POLICY fin_obligation_read_policy ON fin.obligation
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['RAB04', 'DEP02', 'DEP03', 'DEP04', 'DEP05', 'KEU03'], ARRAY['FK', 'OT', 'OW', 'PK', 'KK', 'TP'])
  );

DROP POLICY IF EXISTS fin_obligation_insert_policy ON fin.obligation;
CREATE POLICY fin_obligation_insert_policy ON fin.obligation
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['RAB04'], ARRAY['FK'])
  );

DROP POLICY IF EXISTS fin_obligation_update_policy ON fin.obligation;
CREATE POLICY fin_obligation_update_policy ON fin.obligation
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP03'], ARRAY['OT', 'PK'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP03'], ARRAY['OT', 'PK'])
  );

-- fin.credit_request, fin.receipt_submission, fin.receipt
DROP POLICY IF EXISTS fin_credit_req_read_policy ON fin.credit_request;
CREATE POLICY fin_credit_req_read_policy ON fin.credit_request
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP01'], ARRAY['FK', 'OT', 'OW', 'KK'])
  );

DROP POLICY IF EXISTS fin_credit_req_insert_policy ON fin.credit_request;
CREATE POLICY fin_credit_req_insert_policy ON fin.credit_request
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP01'], ARRAY['FK'])
  );

DROP POLICY IF EXISTS fin_credit_req_update_policy ON fin.credit_request;
CREATE POLICY fin_credit_req_update_policy ON fin.credit_request
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP01'], ARRAY['OT'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP01'], ARRAY['OT'])
  );

DROP POLICY IF EXISTS fin_receipt_sub_read_policy ON fin.receipt_submission;
CREATE POLICY fin_receipt_sub_read_policy ON fin.receipt_submission
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU02', 'DEP04'], ARRAY['TK', 'SP', 'FL', 'FK', 'OT'])
  );

DROP POLICY IF EXISTS fin_receipt_sub_insert_policy ON fin.receipt_submission;
CREATE POLICY fin_receipt_sub_insert_policy ON fin.receipt_submission
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU02'], ARRAY['TK', 'SP', 'FL', 'FK'])
  );

DROP POLICY IF EXISTS fin_receipt_sub_update_policy ON fin.receipt_submission;
CREATE POLICY fin_receipt_sub_update_policy ON fin.receipt_submission
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU02', 'DEP04'], ARRAY['FK', 'OT'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU02', 'DEP04'], ARRAY['FK', 'OT'])
  );

DROP POLICY IF EXISTS fin_receipt_read_policy ON fin.receipt;
CREATE POLICY fin_receipt_read_policy ON fin.receipt
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP04', 'KEU02'], ARRAY['FK', 'OT', 'OW'])
  );

DROP POLICY IF EXISTS fin_receipt_insert_policy ON fin.receipt;
CREATE POLICY fin_receipt_insert_policy ON fin.receipt
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP04'], ARRAY['FK'])
  );

-- fin.invoice, fin.invoice_line
DROP POLICY IF EXISTS fin_invoice_read_policy ON fin.invoice;
CREATE POLICY fin_invoice_read_policy ON fin.invoice
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP05', 'KEU03'], ARRAY['FK', 'OT', 'KK', 'OW'])
  );

DROP POLICY IF EXISTS fin_invoice_insert_policy ON fin.invoice;
CREATE POLICY fin_invoice_insert_policy ON fin.invoice
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP05'], ARRAY['FK'])
  );

DROP POLICY IF EXISTS fin_invoice_update_policy ON fin.invoice;
CREATE POLICY fin_invoice_update_policy ON fin.invoice
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP05'], ARRAY['OT'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP05'], ARRAY['OT'])
  );

DROP POLICY IF EXISTS fin_invoice_line_read_policy ON fin.invoice_line;
CREATE POLICY fin_invoice_line_read_policy ON fin.invoice_line
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP05', 'KEU03'], ARRAY['FK', 'OT', 'KK', 'OW'])
  );

DROP POLICY IF EXISTS fin_invoice_line_insert_policy ON fin.invoice_line;
CREATE POLICY fin_invoice_line_insert_policy ON fin.invoice_line
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['DEP05'], ARRAY['FK'])
  );

-- fin.cashbook, fin.advance_request, fin.advance, fin.payment_request, fin.cash_event, fin.payable
DROP POLICY IF EXISTS fin_cashbook_read_policy ON fin.cashbook;
CREATE POLICY fin_cashbook_read_policy ON fin.cashbook
  FOR SELECT
  USING (
    EXISTS (
      SELECT 1 FROM iam.mandate m
      WHERE m.id::text = pg_catalog.current_setting('nr.mandate', true)
        AND m.person_id::text = pg_catalog.current_setting('nr.person', true)
        AND m.branch_id = fin.cashbook.branch_id
        AND m.revoked_at IS NULL
    )
  );

DROP POLICY IF EXISTS fin_cashbook_update_policy ON fin.cashbook;
CREATE POLICY fin_cashbook_update_policy ON fin.cashbook
  FOR UPDATE
  USING (
    EXISTS (
      SELECT 1 FROM iam.mandate m
      JOIN iam.role r ON r.id = m.role_id
      WHERE m.id::text = pg_catalog.current_setting('nr.mandate', true)
        AND m.person_id::text = pg_catalog.current_setting('nr.person', true)
        AND m.branch_id = fin.cashbook.branch_id
        AND m.action = 'KEU04'
        AND r.code = 'OT'
        AND m.revoked_at IS NULL
    )
  )
  WITH CHECK (
    EXISTS (
      SELECT 1 FROM iam.mandate m
      JOIN iam.role r ON r.id = m.role_id
      WHERE m.id::text = pg_catalog.current_setting('nr.mandate', true)
        AND m.person_id::text = pg_catalog.current_setting('nr.person', true)
        AND m.branch_id = fin.cashbook.branch_id
        AND m.action = 'KEU04'
        AND r.code = 'OT'
        AND m.revoked_at IS NULL
    )
  );

DROP POLICY IF EXISTS fin_advance_req_read_policy ON fin.advance_request;
CREATE POLICY fin_advance_req_read_policy ON fin.advance_request
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU01'], ARRAY['FK', 'OT', 'TK', 'SP', 'OW'])
  );

DROP POLICY IF EXISTS fin_advance_req_insert_policy ON fin.advance_request;
CREATE POLICY fin_advance_req_insert_policy ON fin.advance_request
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU01'], ARRAY['FK', 'TK', 'SP'])
  );

DROP POLICY IF EXISTS fin_advance_req_update_policy ON fin.advance_request;
CREATE POLICY fin_advance_req_update_policy ON fin.advance_request
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU01'], ARRAY['OT'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU01'], ARRAY['OT'])
  );

DROP POLICY IF EXISTS fin_advance_read_policy ON fin.advance;
CREATE POLICY fin_advance_read_policy ON fin.advance
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU01'], ARRAY['FK', 'OT', 'TK', 'SP', 'OW'])
  );

DROP POLICY IF EXISTS fin_advance_insert_policy ON fin.advance;
CREATE POLICY fin_advance_insert_policy ON fin.advance
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU01'], ARRAY['OT'])
  );

DROP POLICY IF EXISTS fin_payment_req_read_policy ON fin.payment_request;
CREATE POLICY fin_payment_req_read_policy ON fin.payment_request
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU03'], ARRAY['FK', 'OT', 'OW'])
  );

DROP POLICY IF EXISTS fin_payment_req_insert_policy ON fin.payment_request;
CREATE POLICY fin_payment_req_insert_policy ON fin.payment_request
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU03'], ARRAY['FK'])
  );

DROP POLICY IF EXISTS fin_payment_req_update_policy ON fin.payment_request;
CREATE POLICY fin_payment_req_update_policy ON fin.payment_request
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU03'], ARRAY['OT'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU03'], ARRAY['OT'])
  );

DROP POLICY IF EXISTS fin_cash_event_read_policy ON fin.cash_event;
CREATE POLICY fin_cash_event_read_policy ON fin.cash_event
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU03', 'KEU04'], ARRAY['FK', 'OT', 'OW'])
  );

DROP POLICY IF EXISTS fin_cash_event_insert_policy ON fin.cash_event;
CREATE POLICY fin_cash_event_insert_policy ON fin.cash_event
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU03'], ARRAY['OT'])
  );

DROP POLICY IF EXISTS fin_payable_read_policy ON fin.payable;
CREATE POLICY fin_payable_read_policy ON fin.payable
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU03'], ARRAY['FK', 'OT', 'OW'])
  );

-- fin.correction_request & fin.reconciliation
DROP POLICY IF EXISTS fin_correction_req_read_policy ON fin.correction_request;
CREATE POLICY fin_correction_req_read_policy ON fin.correction_request
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU04'], ARRAY['FK', 'OT', 'OW'])
  );

DROP POLICY IF EXISTS fin_correction_req_insert_policy ON fin.correction_request;
CREATE POLICY fin_correction_req_insert_policy ON fin.correction_request
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU04'], ARRAY['FK'])
  );

DROP POLICY IF EXISTS fin_correction_req_update_policy ON fin.correction_request;
CREATE POLICY fin_correction_req_update_policy ON fin.correction_request
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU04'], ARRAY['OT'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU04'], ARRAY['OT'])
  );

DROP POLICY IF EXISTS fin_reconciliation_read_policy ON fin.reconciliation;
CREATE POLICY fin_reconciliation_read_policy ON fin.reconciliation
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU04'], ARRAY['FK', 'OT', 'OW'])
  );

DROP POLICY IF EXISTS fin_reconciliation_insert_policy ON fin.reconciliation;
CREATE POLICY fin_reconciliation_insert_policy ON fin.reconciliation
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU04'], ARRAY['FK'])
  );

DROP POLICY IF EXISTS fin_reconciliation_update_policy ON fin.reconciliation;
CREATE POLICY fin_reconciliation_update_policy ON fin.reconciliation
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU04'], ARRAY['OT'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KEU04'], ARRAY['OT'])
  );

-- ============================================================================
-- 5. Hak Akses Least-Privilege untuk nr_runtime (Tanpa BYPASSRLS)
-- ============================================================================

GRANT USAGE ON SCHEMA field, costs, fin TO nr_runtime;

GRANT SELECT, INSERT, UPDATE ON field.wo, field.assignment TO nr_runtime;
GRANT SELECT, INSERT ON field.visit, field.evidence, field.qc, field.acceptance, field.sync_review TO nr_runtime;

GRANT SELECT, INSERT, UPDATE ON costs.quote, costs.purchase, costs.material_request TO nr_runtime;
GRANT SELECT, INSERT ON costs.line, costs.rap, costs.approval, costs.stock_move TO nr_runtime;

GRANT SELECT ON fin.balance, fin.wallet_site, fin.authority, fin.payable TO nr_runtime;
GRANT SELECT, UPDATE ON fin.wallet, fin.cashbook TO nr_runtime;
-- Append-only: fin.entry & fin.request hanya boleh SELECT + INSERT (tidak ada UPDATE/DELETE)
GRANT SELECT, INSERT ON fin.entry TO nr_runtime;
GRANT SELECT ON fin.hold, fin.request TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON fin.obligation, fin.invoice, fin.reconciliation TO nr_runtime;
GRANT SELECT, INSERT ON fin.receipt, fin.invoice_line, fin.advance, fin.cash_event TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON fin.credit_request, fin.advance_request, fin.receipt_submission, fin.payment_request, fin.correction_request TO nr_runtime;

REVOKE ALL ON ALL FUNCTIONS IN SCHEMA field FROM PUBLIC;
GRANT EXECUTE ON FUNCTION
  iam.can_access_wallet(uuid, uuid),
  field.person_has_accepted_assignment(uuid, uuid, uuid),
  field.list_visible_offers(timestamptz, uuid, integer),
  field.list_revoked_wo_ids(uuid, uuid),
  field.person_is_assigned_on_wo(uuid, uuid)
TO nr_runtime;

COMMIT;
