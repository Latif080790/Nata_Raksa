-- NR-DOC-011 / NR-DOC-012 Sprint 1 Forward Migration (S1-T01 s.d. S1-T06)
-- Mencakup KLI01–KLI03, AUD01–AUD05, AST01–AST04, TIK02–TIK05, dan SLA01–SLA05.
-- Dijalankan setelah 03_sprint0_foundation.sql tanpa mengubah 01_schema.sql atau 02_controls.sql.

BEGIN;

-- ============================================================================
-- 1. Perluasan Kolom Kompatibel pada Tabel Baseline Tahap 1
-- ============================================================================

-- KLI01: Status verifikasi, revisi, dan kontak terenkripsi pada nr.site
ALTER TABLE nr.site
  ADD COLUMN IF NOT EXISTS state text NOT NULL DEFAULT 'verified'
    CHECK (state IN ('draft', 'verified', 'inactive')),
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  ADD COLUMN IF NOT EXISTS contact_channel text CHECK (contact_channel IN ('email', 'whatsapp')),
  ADD COLUMN IF NOT EXISTS contact_enc bytea,
  ADD COLUMN IF NOT EXISTS verified_by uuid REFERENCES iam.person(id),
  ADD COLUMN IF NOT EXISTS verified_proof_id uuid REFERENCES docs.file(id),
  ADD COLUMN IF NOT EXISTS verified_at timestamptz;

-- KLI02 & SLA01: Revisi baris konkuren, status tanda tangan ganda OW+PK, dan keputusan SLA pada nr.terms
ALTER TABLE nr.terms
  ADD COLUMN IF NOT EXISTS row_revision integer NOT NULL DEFAULT 1 CHECK (row_revision > 0),
  ADD COLUMN IF NOT EXISTS state text NOT NULL DEFAULT 'draft'
    CHECK (state IN ('draft', 'partially_signed', 'active', 'rejected', 'superseded')),
  ADD COLUMN IF NOT EXISTS document_id uuid REFERENCES docs.file(id),
  ADD COLUMN IF NOT EXISTS ow_signed_by uuid REFERENCES iam.person(id),
  ADD COLUMN IF NOT EXISTS ow_proof_id uuid REFERENCES docs.file(id),
  ADD COLUMN IF NOT EXISTS ow_signed_at timestamptz,
  ADD COLUMN IF NOT EXISTS pk_signed_by uuid REFERENCES iam.person(id),
  ADD COLUMN IF NOT EXISTS pk_proof_id uuid REFERENCES docs.file(id),
  ADD COLUMN IF NOT EXISTS pk_signed_at timestamptz,
  ADD COLUMN IF NOT EXISTS sla_state text NOT NULL DEFAULT 'unapproved'
    CHECK (sla_state IN ('unapproved', 'sla_partially_approved', 'sla_active')),
  ADD COLUMN IF NOT EXISTS sla_setting_id uuid REFERENCES nr.setting(id),
  ADD COLUMN IF NOT EXISTS sla_ow_approved_by uuid REFERENCES iam.person(id),
  ADD COLUMN IF NOT EXISTS sla_ow_proof_id uuid REFERENCES docs.file(id),
  ADD COLUMN IF NOT EXISTS sla_pk_approved_by uuid REFERENCES iam.person(id),
  ADD COLUMN IF NOT EXISTS sla_pk_proof_id uuid REFERENCES docs.file(id);

-- AUD05: Status aktivasi cakupan outlet per versi kontrak pada nr.coverage
ALTER TABLE nr.coverage
  ADD COLUMN IF NOT EXISTS state text NOT NULL DEFAULT 'pending'
    CHECK (state IN ('pending', 'active', 'suspended')),
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  ADD COLUMN IF NOT EXISTS activated_at timestamptz,
  ADD COLUMN IF NOT EXISTS activated_by uuid,
  ADD COLUMN IF NOT EXISTS activation_setting_id uuid REFERENCES nr.setting(id),
  ADD COLUMN IF NOT EXISTS activation_handover_id uuid;

-- KLI03: Status dan penerimaan pesanan insidental non-kontrak pada nr.service_order
ALTER TABLE nr.service_order
  ADD COLUMN IF NOT EXISTS state text NOT NULL DEFAULT 'pending_acceptance'
    CHECK (state IN ('pending_acceptance', 'accepted', 'cancelled')),
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  ADD COLUMN IF NOT EXISTS accepted_by uuid,
  ADD COLUMN IF NOT EXISTS accepted_proof_id uuid,
  ADD COLUMN IF NOT EXISTS accepted_at timestamptz;

-- AST01: Revisi dan pencegahan penggantian ganda satu unit lama pada assets.asset
ALTER TABLE assets.asset
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0);

CREATE UNIQUE INDEX IF NOT EXISTS asset_replaces_once_idx
  ON assets.asset (client_id, site_id, replaces)
  WHERE replaces IS NOT NULL;

-- AUD01–AUD02: Revisi dan rilis independen PIC pada assets.survey
ALTER TABLE assets.survey
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  ADD COLUMN IF NOT EXISTS released_by uuid,
  ADD COLUMN IF NOT EXISTS release_file_id uuid,
  ADD COLUMN IF NOT EXISTS released_at timestamptz;

-- AUD01: Teks pembacaan mentah & revisi pada assets.finding
ALTER TABLE assets.finding
  ADD COLUMN IF NOT EXISTS reading_text text,
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0);

-- AUD04: Tanda tangan dua pihak (TP + PK) dan revisi pada assets.handover
ALTER TABLE assets.handover
  ADD COLUMN IF NOT EXISTS state text NOT NULL DEFAULT 'draft'
    CHECK (state IN ('draft', 'partially_signed', 'signed', 'withdrawn')),
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  ADD COLUMN IF NOT EXISTS tp_signed_by uuid REFERENCES iam.person(id),
  ADD COLUMN IF NOT EXISTS tp_proof_id uuid,
  ADD COLUMN IF NOT EXISTS tp_signed_at timestamptz,
  ADD COLUMN IF NOT EXISTS pk_signed_by uuid REFERENCES iam.person(id),
  ADD COLUMN IF NOT EXISTS pk_proof_id uuid,
  ADD COLUMN IF NOT EXISTS pk_signed_at timestamptz;

-- AST03–AST04: Tanggal rencana awal, persetujuan TP, pemeriksaan, dan konfirmasi ganda TP+KO pada assets.schedule
ALTER TABLE assets.schedule
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  ADD COLUMN IF NOT EXISTS original_planned_at timestamptz,
  ADD COLUMN IF NOT EXISTS approved_by uuid,
  ADD COLUMN IF NOT EXISTS checked_by uuid REFERENCES iam.person(id),
  ADD COLUMN IF NOT EXISTS proof_ids jsonb,
  ADD COLUMN IF NOT EXISTS tp_reviewed_by uuid,
  ADD COLUMN IF NOT EXISTS tp_proof_id uuid,
  ADD COLUMN IF NOT EXISTS ko_reviewed_by uuid,
  ADD COLUMN IF NOT EXISTS ko_proof_id uuid,
  ADD COLUMN IF NOT EXISTS corrective_ticket_id uuid;

-- TIK02: Metadata karantina pengirim WhatsApp pada bridge.inbox
ALTER TABLE bridge.inbox
  ADD COLUMN IF NOT EXISTS state text NOT NULL DEFAULT 'held_unverified'
    CHECK (state IN ('held_unverified', 'verified', 'ignored')),
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  ADD COLUMN IF NOT EXISTS sender_hash text,
  ADD COLUMN IF NOT EXISTS client_id uuid REFERENCES nr.client(id),
  ADD COLUMN IF NOT EXISTS site_id uuid,
  ADD COLUMN IF NOT EXISTS verified_contact_id uuid REFERENCES iam.person(id),
  ADD COLUMN IF NOT EXISTS verified_evidence_id uuid REFERENCES docs.file(id),
  ADD COLUMN IF NOT EXISTS verified_by uuid;

-- TIK03 & TIK05: Jejak penggabungan tiket, PIC triase, dan kebutuhan inspeksi pada svc.ticket & svc.report
ALTER TABLE svc.ticket
  ADD COLUMN IF NOT EXISTS pic_id uuid REFERENCES iam.person(id),
  ADD COLUMN IF NOT EXISTS inspection_needed boolean,
  ADD COLUMN IF NOT EXISTS merged_into_id uuid,
  ADD COLUMN IF NOT EXISTS closure_reason text,
  ADD COLUMN IF NOT EXISTS closed_at timestamptz;

ALTER TABLE svc.report
  ADD COLUMN IF NOT EXISTS original_ticket_id uuid;

-- SLA03: Pemohon, status tinjauan, alasan keputusan, dan revisi pada svc.pause
ALTER TABLE svc.pause
  ADD COLUMN IF NOT EXISTS state text NOT NULL DEFAULT 'pending'
    CHECK (state IN ('pending', 'approved', 'rejected')),
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  ADD COLUMN IF NOT EXISTS requested_by uuid REFERENCES iam.person(id),
  ADD COLUMN IF NOT EXISTS decision_reason text,
  ADD COLUMN IF NOT EXISTS decided_at timestamptz;

-- ============================================================================
-- 2. Tabel Baru Tahap 1 (AUD03 Uji Ulang, SLA05 Klaim Garansi, TIK02 Kontak WA)
-- ============================================================================

-- AUD03: Riwayat uji ulang temuan tanpa pernah menimpa bukti uji pertama
CREATE TABLE IF NOT EXISTS assets.retest (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  finding_id uuid NOT NULL,
  tester_person_id uuid NOT NULL REFERENCES iam.person(id),
  proof_id uuid NOT NULL,
  result text NOT NULL,
  state text NOT NULL DEFAULT 'pending_inspection'
    CHECK (state IN ('pending_inspection', 'passed', 'failed')),
  revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  inspected_by uuid,
  decision_reason text,
  inspected_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id, site_id) REFERENCES nr.site(client_id, id),
  UNIQUE (client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, finding_id) REFERENCES assets.finding(client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, proof_id) REFERENCES docs.file(client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, inspected_by) REFERENCES iam.mandate(client_id, site_id, id)
);
COMMENT ON TABLE assets.retest IS 'Riwayat uji ulang temuan audit teknis tanpa menimpa bukti awal';
CREATE INDEX IF NOT EXISTS retest_finding_idx ON assets.retest (client_id, site_id, finding_id);

-- SLA05: Pengajuan dan keputusan klaim garansi atas tiket & WO asal
CREATE TABLE IF NOT EXISTS svc.warranty_claim (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  ticket_id uuid NOT NULL,
  original_wo_id uuid NOT NULL,
  asset_id uuid NOT NULL,
  warranty_id uuid,
  point text NOT NULL,
  proof_id uuid NOT NULL,
  requested_by uuid NOT NULL REFERENCES iam.person(id),
  state text NOT NULL DEFAULT 'pending_review'
    CHECK (state IN ('pending_review', 'covered', 'partial', 'declined')),
  revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
  decided_by uuid,
  decision_reason text,
  decision_proof_id uuid,
  decided_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id, site_id) REFERENCES nr.site(client_id, id),
  UNIQUE (client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, ticket_id) REFERENCES svc.ticket(client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, original_wo_id) REFERENCES field.wo(client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, asset_id) REFERENCES assets.asset(client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, warranty_id) REFERENCES svc.warranty(client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, proof_id) REFERENCES docs.file(client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, decided_by) REFERENCES iam.mandate(client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, decision_proof_id) REFERENCES docs.file(client_id, site_id, id)
);
COMMENT ON TABLE svc.warranty_claim IS 'Pengajuan dan keputusan klaim garansi 30/90 hari pada titik kerja yang sama';
CREATE INDEX IF NOT EXISTS warranty_claim_ticket_idx ON svc.warranty_claim (client_id, site_id, ticket_id);

-- TIK02: Pemetaan sidik SHA-256 nomor pengirim WhatsApp yang telah diverifikasi OP
CREATE TABLE IF NOT EXISTS bridge.verified_contact (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  sender_hash text NOT NULL UNIQUE CHECK (length(sender_hash) = 64),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  person_id uuid NOT NULL REFERENCES iam.person(id),
  evidence_id uuid NOT NULL,
  verified_by uuid NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id, site_id) REFERENCES nr.site(client_id, id),
  FOREIGN KEY (client_id, site_id, evidence_id) REFERENCES docs.file(client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, verified_by) REFERENCES iam.mandate(client_id, site_id, id)
);
COMMENT ON TABLE bridge.verified_contact IS 'Pemetaan hash pengirim WhatsApp terverifikasi ke outlet & personel';
CREATE INDEX IF NOT EXISTS verified_contact_site_idx ON bridge.verified_contact (client_id, site_id);

-- Aktifkan & paksa RLS serta cabut akses PUBLIC pada seluruh tabel Tahap 1
DO $rls_s1$
DECLARE
  tbl text;
BEGIN
  FOREACH tbl IN ARRAY ARRAY[
    'nr.branch',
    'nr.client',
    'nr.site',
    'nr.contract',
    'nr.terms',
    'nr.coverage',
    'nr.setting',
    'nr.service_order',
    'iam.parameter',
    'assets.asset',
    'assets.survey',
    'assets.finding',
    'assets.retest',
    'assets.handover',
    'assets.schedule',
    'svc.ticket',
    'svc.report',
    'svc.timeline',
    'svc.pause',
    'svc.warranty',
    'svc.warranty_claim',
    'field.wo',
    'bridge.inbox',
    'bridge.message_event',
    'bridge.verified_contact',
    'bridge.outbox',
    'bridge.attempt',
    'bridge.notice'
  ]
  LOOP
    EXECUTE format('ALTER TABLE %s ENABLE ROW LEVEL SECURITY', tbl);
    EXECUTE format('ALTER TABLE %s FORCE ROW LEVEL SECURITY', tbl);
    EXECUTE format('REVOKE ALL ON TABLE %s FROM PUBLIC', tbl);
  END LOOP;
END
$rls_s1$;

-- ============================================================================
-- 3. Fungsi Pemeriksa Mandat & Fungsi SECURITY DEFINER Tahap 1
-- ============================================================================

CREATE OR REPLACE FUNCTION iam.active_client_mandate_matches(
  p_client uuid,
  p_actions text[] DEFAULT NULL,
  p_roles text[] DEFAULT NULL
) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
  SELECT EXISTS (
    SELECT 1
    FROM iam.mandate m
    JOIN iam.person p ON p.id = m.person_id
    JOIN iam.role r ON r.id = m.role_id
    WHERE m.id::text = pg_catalog.current_setting('nr.mandate', true)
      AND p.id::text = pg_catalog.current_setting('nr.person', true)
      AND p.disabled_at IS NULL
      AND m.revoked_at IS NULL
      AND pg_catalog.statement_timestamp() >= m.valid_from
      AND pg_catalog.statement_timestamp() < m.valid_to
      AND m.client_id = p_client
      AND (p_actions IS NULL OR m.action = ANY(p_actions))
      AND (p_roles IS NULL OR r.code = ANY(p_roles))
  );
$$;

CREATE OR REPLACE FUNCTION iam.active_client_branch_mandate_matches(
  p_client uuid,
  p_branch uuid,
  p_actions text[] DEFAULT NULL,
  p_roles text[] DEFAULT NULL
) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
  SELECT EXISTS (
    SELECT 1
    FROM iam.mandate m
    JOIN iam.person p ON p.id = m.person_id
    JOIN iam.role r ON r.id = m.role_id
    WHERE m.id::text = pg_catalog.current_setting('nr.mandate', true)
      AND p.id::text = pg_catalog.current_setting('nr.person', true)
      AND p.disabled_at IS NULL
      AND m.revoked_at IS NULL
      AND pg_catalog.statement_timestamp() >= m.valid_from
      AND pg_catalog.statement_timestamp() < m.valid_to
      AND m.client_id = p_client
      AND m.branch_id = p_branch
      AND (p_actions IS NULL OR m.action = ANY(p_actions))
      AND (p_roles IS NULL OR r.code = ANY(p_roles))
  );
$$;

CREATE OR REPLACE FUNCTION iam.person_holds_site_mandate(
  p_client uuid,
  p_site uuid
) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
  SELECT EXISTS (
    SELECT 1
    FROM iam.mandate m
    JOIN iam.person p ON p.id = m.person_id
    WHERE p.id::text = pg_catalog.current_setting('nr.person', true)
      AND p.disabled_at IS NULL
      AND m.revoked_at IS NULL
      AND pg_catalog.statement_timestamp() >= m.valid_from
      AND pg_catalog.statement_timestamp() < m.valid_to
      AND m.client_id = p_client
      AND m.site_id = p_site
  );
$$;

-- Perluas docs.register_quarantine_file agar mendukung unggahan bukti pada aksi Tahap 1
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
      'SLA01', 'SLA03', 'SLA05'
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

-- AUD05 (T16 & E01): Evaluasi kesiapan kohort outlet pada versi kontrak tanpa membocorkan data lintas lokasi
CREATE OR REPLACE FUNCTION assets.evaluate_cohort_readiness(
  p_coverage_id uuid
) RETURNS TABLE (
  total_coverages integer,
  ready_coverages integer,
  target_ready boolean,
  unresolved_red_on_target integer
)
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
  v_cov nr.coverage%ROWTYPE;
  v_total integer := 0;
  v_ready integer := 0;
  v_target_ready boolean := false;
  v_red_target integer := 0;
BEGIN
  SELECT * INTO v_cov FROM nr.coverage WHERE id = p_coverage_id;
  IF NOT FOUND THEN
    RETURN;
  END IF;

  IF NOT iam.active_mandate_matches(v_cov.client_id, v_cov.site_id, ARRAY['AUD05'], ARRAY['TP']) THEN
    RAISE EXCEPTION 'forbidden_mandate';
  END IF;

  SELECT count(*)::integer INTO v_total
  FROM nr.coverage c
  WHERE c.client_id = v_cov.client_id
    AND c.terms_id = v_cov.terms_id;

  SELECT count(*)::integer INTO v_ready
  FROM nr.coverage c
  WHERE c.client_id = v_cov.client_id
    AND c.terms_id = v_cov.terms_id
    AND EXISTS (
      SELECT 1
      FROM assets.handover h
      JOIN assets.survey s
        ON s.client_id = h.client_id
       AND s.site_id = h.site_id
       AND s.id = h.survey_id
      WHERE h.client_id = c.client_id
        AND h.site_id = c.site_id
        AND h.coverage_id = c.id
        AND h.withdrawn_at IS NULL
        AND h.state = 'signed'
        AND s.state = 'released'
        AND NOT EXISTS (
          SELECT 1
          FROM assets.finding f
          WHERE f.client_id = s.client_id
            AND f.site_id = s.site_id
            AND f.survey_id = s.id
            AND f.severity = 'red'
            AND f.resolved_at IS NULL
        )
    );

  SELECT count(*)::integer INTO v_red_target
  FROM assets.handover h
  JOIN assets.finding f
    ON f.client_id = h.client_id
   AND f.site_id = h.site_id
   AND f.survey_id = h.survey_id
  WHERE h.client_id = v_cov.client_id
    AND h.site_id = v_cov.site_id
    AND h.coverage_id = v_cov.id
    AND h.withdrawn_at IS NULL
    AND f.severity = 'red'
    AND f.resolved_at IS NULL;

  SELECT EXISTS (
    SELECT 1
    FROM assets.handover h
    JOIN assets.survey s
      ON s.client_id = h.client_id
     AND s.site_id = h.site_id
     AND s.id = h.survey_id
    WHERE h.client_id = v_cov.client_id
      AND h.site_id = v_cov.site_id
      AND h.coverage_id = v_cov.id
      AND h.withdrawn_at IS NULL
      AND h.state = 'signed'
      AND s.state = 'released'
      AND NOT EXISTS (
        SELECT 1
        FROM assets.finding f
        WHERE f.client_id = s.client_id
          AND f.site_id = s.site_id
          AND f.survey_id = s.id
          AND f.severity = 'red'
          AND f.resolved_at IS NULL
      )
  ) INTO v_target_ready;

  RETURN QUERY SELECT v_total, v_ready, v_target_ready, v_red_target;
END;
$$;

-- AUD05: Aktivasi serentak seluruh kohort ketika seluruh outlet pada terms_id telah memenuhi syarat
CREATE OR REPLACE FUNCTION assets.activate_simultaneous_cohort(
  p_coverage_id uuid,
  p_setting_id uuid
) RETURNS integer
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
  v_cov nr.coverage%ROWTYPE;
  v_mandate_id uuid;
  v_updated integer := 0;
BEGIN
  SELECT * INTO v_cov FROM nr.coverage WHERE id = p_coverage_id FOR UPDATE;
  IF NOT FOUND THEN
    RAISE EXCEPTION 'coverage_not_found';
  END IF;

  IF NOT iam.active_mandate_matches(v_cov.client_id, v_cov.site_id, ARRAY['AUD05'], ARRAY['TP']) THEN
    RAISE EXCEPTION 'forbidden_mandate';
  END IF;

  v_mandate_id := pg_catalog.current_setting('nr.mandate', true)::uuid;

  UPDATE nr.coverage c
  SET state = 'active',
      activated_at = COALESCE(c.activated_at, pg_catalog.clock_timestamp()),
      activated_by = COALESCE(c.activated_by, v_mandate_id),
      activation_setting_id = p_setting_id,
      revision = CASE WHEN c.state = 'active' THEN c.revision ELSE c.revision + 1 END
  WHERE c.client_id = v_cov.client_id
    AND c.terms_id = v_cov.terms_id;

  GET DIAGNOSTICS v_updated = ROW_COUNT;
  RETURN v_updated;
END;
$$;

-- TIK02 (U08): Ingesti webhook WhatsApp idempoten & karantina pengirim tak dikenal
CREATE OR REPLACE FUNCTION bridge.ingest_whatsapp_message(
  p_business_no text,
  p_message_id text,
  p_sent_at timestamptz,
  p_payload_enc bytea,
  p_sender_hash text,
  p_body_text text
) RETURNS TABLE (
  inbox_id uuid,
  inbox_state text,
  ticket_id uuid,
  was_duplicate boolean
)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
  v_existing bridge.inbox%ROWTYPE;
  v_vc bridge.verified_contact%ROWTYPE;
  v_inbox_id uuid;
  v_ticket_id uuid;
  v_report_id uuid;
  v_number text;
BEGIN
  SELECT * INTO v_existing
  FROM bridge.inbox
  WHERE business_no = p_business_no
    AND message_id = p_message_id;

  IF FOUND THEN
    RETURN QUERY SELECT v_existing.id, v_existing.state, NULL::uuid, true;
    RETURN;
  END IF;

  SELECT * INTO v_vc
  FROM bridge.verified_contact
  WHERE sender_hash = p_sender_hash;

  IF NOT FOUND THEN
    -- Pengirim belum terverifikasi (U08): tahan di karantina tanpa membuat tiket & tanpa membocorkan lokasi
    INSERT INTO bridge.inbox (
      business_no, message_id, sent_at, payload_enc, verified_at, state, revision, sender_hash
    ) VALUES (
      p_business_no, p_message_id, p_sent_at, p_payload_enc, NULL, 'held_unverified', 1, p_sender_hash
    ) RETURNING id INTO v_inbox_id;

    RETURN QUERY SELECT v_inbox_id, 'held_unverified'::text, NULL::uuid, false;
    RETURN;
  END IF;

  -- Pengirim terverifikasi: rekam pesan terverifikasi dan buat tiket keluhan resmi pada outlet terpetakan
  INSERT INTO bridge.inbox (
    business_no, message_id, sent_at, payload_enc, verified_at, state, revision,
    sender_hash, client_id, site_id, verified_contact_id, verified_evidence_id, verified_by
  ) VALUES (
    p_business_no, p_message_id, p_sent_at, p_payload_enc, pg_catalog.clock_timestamp(), 'verified', 1,
    p_sender_hash, v_vc.client_id, v_vc.site_id, v_vc.person_id, v_vc.evidence_id, v_vc.verified_by
  ) RETURNING id INTO v_inbox_id;

  v_ticket_id := pg_catalog.gen_random_uuid();
  v_report_id := pg_catalog.gen_random_uuid();
  v_number := 'NR-TKT-' || pg_catalog.to_char(p_sent_at AT TIME ZONE 'UTC', 'YYYY') || '-' ||
              pg_catalog.upper(pg_catalog.substr(pg_catalog.replace(v_ticket_id::text, '-', ''), 1, 8));

  INSERT INTO svc.ticket (
    id, client_id, site_id, number, first_report_at, symptom, impact, state, revision
  ) VALUES (
    v_ticket_id,
    v_vc.client_id,
    v_vc.site_id,
    v_number,
    p_sent_at,
    COALESCE(NULLIF( pg_catalog.btrim(p_body_text), '' ), 'Laporan masuk melalui WhatsApp'),
    'Dilaporkan melalui kanal WhatsApp terverifikasi',
    'reported',
    1
  );

  INSERT INTO svc.report (
    id, client_id, site_id, ticket_id, original_ticket_id, inbox_id, channel, source_key, reported_at, reporter, body
  ) VALUES (
    v_report_id,
    v_vc.client_id,
    v_vc.site_id,
    v_ticket_id,
    v_ticket_id,
    v_inbox_id,
    'whatsapp',
    p_business_no || ':' || p_message_id,
    p_sent_at,
    v_vc.person_id,
    COALESCE(NULLIF( pg_catalog.btrim(p_body_text), '' ), 'Laporan masuk melalui WhatsApp')
  );

  RETURN QUERY SELECT v_inbox_id, 'verified'::text, v_ticket_id, false;
END;
$$;

CREATE OR REPLACE FUNCTION bridge.ingest_whatsapp_status(
  p_business_no text,
  p_message_id text,
  p_event_key text,
  p_state text,
  p_event_at timestamptz
) RETURNS boolean
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
  INSERT INTO bridge.message_event (
    business_no, message_id, event_key, state, event_at
  ) VALUES (
    p_business_no, p_message_id, p_event_key, p_state, p_event_at
  ) ON CONFLICT (business_no, message_id, event_key) DO NOTHING;

  RETURN FOUND;
END;
$$;

-- TIK02: Daftar pesan tertahan di karantina untuk OP/TP tanpa membocorkan payload mentah atau klien asing
CREATE OR REPLACE FUNCTION bridge.list_pending_inbox(
  p_after_sent_at timestamptz DEFAULT NULL,
  p_after_id uuid DEFAULT NULL,
  p_limit integer DEFAULT 25
) RETURNS TABLE (
  id uuid,
  state text,
  sent_at timestamptz
)
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
  v_client_id uuid;
BEGIN
  SELECT m.client_id INTO v_client_id
  FROM iam.mandate m
  JOIN iam.person p ON p.id = m.person_id
  JOIN iam.role r ON r.id = m.role_id
  WHERE m.id::text = pg_catalog.current_setting('nr.mandate', true)
    AND p.id::text = pg_catalog.current_setting('nr.person', true)
    AND p.disabled_at IS NULL
    AND m.revoked_at IS NULL
    AND pg_catalog.statement_timestamp() >= m.valid_from
    AND pg_catalog.statement_timestamp() < m.valid_to
    AND m.action = 'TIK02'
    AND r.code IN ('OP', 'TP');

  IF NOT FOUND THEN
    RAISE EXCEPTION 'forbidden_mandate';
  END IF;

  RETURN QUERY
  SELECT i.id, i.state, i.sent_at
  FROM bridge.inbox i
  WHERE (i.client_id IS NULL OR i.client_id = v_client_id)
    AND i.state = 'held_unverified'
    AND (
      p_after_sent_at IS NULL
      OR i.sent_at < p_after_sent_at
      OR (i.sent_at = p_after_sent_at AND i.id < p_after_id)
    )
  ORDER BY i.sent_at DESC, i.id DESC
  LIMIT p_limit;
END;
$$;

-- TIK02: Verifikasi pengirim pesan WhatsApp tertahan oleh OP (mengubah karantina menjadi laporan tiket sah)
CREATE OR REPLACE FUNCTION bridge.verify_inbox_sender(
  p_inbox_id uuid,
  p_site_id uuid,
  p_contact_id uuid,
  p_evidence_id uuid,
  p_request_id uuid
) RETURNS TABLE (
  inbox_id uuid,
  new_state text,
  new_revision integer,
  created_ticket_id uuid
)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
  v_mandate iam.mandate%ROWTYPE;
  v_role_code text;
  v_inbox bridge.inbox%ROWTYPE;
  v_file docs.file%ROWTYPE;
  v_rev integer;
  v_ticket_id uuid;
  v_report_id uuid;
  v_number text;
  v_symptom text;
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
  WHERE m.id::text = pg_catalog.current_setting('nr.mandate', true)
    AND p.id::text = pg_catalog.current_setting('nr.person', true)
    AND p.disabled_at IS NULL
    AND m.revoked_at IS NULL
    AND pg_catalog.clock_timestamp() >= m.valid_from
    AND pg_catalog.clock_timestamp() < m.valid_to
    AND m.site_id = p_site_id
    AND m.action = 'TIK02'
    AND r.code = 'OP';

  IF NOT FOUND THEN
    RAISE EXCEPTION 'forbidden_mandate';
  END IF;

  SELECT * INTO v_inbox
  FROM bridge.inbox
  WHERE id = p_inbox_id
    AND (client_id IS NULL OR client_id = v_mandate.client_id)
  FOR UPDATE;

  IF NOT FOUND THEN
    RAISE EXCEPTION 'inbox_not_found';
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM iam.person p
    WHERE p.id = p_contact_id
      AND p.disabled_at IS NULL
      AND EXISTS (
        SELECT 1 FROM iam.mandate cm
        WHERE cm.person_id = p.id
          AND cm.client_id = v_mandate.client_id
          AND cm.site_id = p_site_id
          AND cm.revoked_at IS NULL
      )
  ) THEN
    RAISE EXCEPTION 'contact_not_in_site';
  END IF;

  SELECT * INTO v_file
  FROM docs.file
  WHERE id = p_evidence_id
    AND client_id = v_mandate.client_id
    AND site_id = p_site_id;

  IF NOT FOUND OR v_file.state <> 'verified' THEN
    RAISE EXCEPTION 'evidence_not_verified';
  END IF;

  IF v_inbox.state = 'verified' THEN
    RETURN QUERY SELECT v_inbox.id, v_inbox.state, v_inbox.revision, NULL::uuid;
    RETURN;
  END IF;

  UPDATE bridge.inbox
  SET verified_at = pg_catalog.clock_timestamp(),
      state = 'verified',
      revision = revision + 1,
      client_id = v_mandate.client_id,
      site_id = p_site_id,
      verified_contact_id = p_contact_id,
      verified_evidence_id = p_evidence_id,
      verified_by = v_mandate.id
  WHERE id = v_inbox.id
  RETURNING revision INTO v_rev;

  IF v_inbox.sender_hash IS NOT NULL AND pg_catalog.length(v_inbox.sender_hash) = 64 THEN
    INSERT INTO bridge.verified_contact (
      sender_hash, client_id, site_id, person_id, evidence_id, verified_by
    ) VALUES (
      v_inbox.sender_hash, v_mandate.client_id, p_site_id, p_contact_id, p_evidence_id, v_mandate.id
    ) ON CONFLICT (sender_hash) DO UPDATE
      SET client_id = EXCLUDED.client_id,
          site_id = EXCLUDED.site_id,
          person_id = EXCLUDED.person_id,
          evidence_id = EXCLUDED.evidence_id,
          verified_by = EXCLUDED.verified_by;
  END IF;

  v_ticket_id := pg_catalog.gen_random_uuid();
  v_report_id := pg_catalog.gen_random_uuid();
  v_number := 'NR-TKT-' || pg_catalog.to_char(v_inbox.sent_at AT TIME ZONE 'UTC', 'YYYY') || '-' ||
              pg_catalog.upper(pg_catalog.substr(pg_catalog.replace(v_ticket_id::text, '-', ''), 1, 8));
  v_symptom := 'Laporan WhatsApp terverifikasi (' || v_inbox.message_id || ')';

  INSERT INTO svc.ticket (
    id, client_id, site_id, number, first_report_at, symptom, impact, state, revision
  ) VALUES (
    v_ticket_id,
    v_mandate.client_id,
    p_site_id,
    v_number,
    v_inbox.sent_at,
    v_symptom,
    'Pesan pengirim terverifikasi oleh Admin Layanan',
    'reported',
    1
  );

  INSERT INTO svc.report (
    id, client_id, site_id, ticket_id, original_ticket_id, inbox_id, channel, source_key,
    reported_at, reporter, proof_id, body
  ) VALUES (
    v_report_id,
    v_mandate.client_id,
    p_site_id,
    v_ticket_id,
    v_ticket_id,
    v_inbox.id,
    'whatsapp',
    v_inbox.business_no || ':' || v_inbox.message_id,
    v_inbox.sent_at,
    p_contact_id,
    p_evidence_id,
    v_symptom
  );

  INSERT INTO svc.timeline (
    client_id, site_id, ticket_id, event, occurred_at, actor, reason
  ) VALUES (
    v_mandate.client_id,
    p_site_id,
    v_ticket_id,
    'reported',
    v_inbox.sent_at,
    v_mandate.id,
    'Pengirim WhatsApp diverifikasi oleh OP'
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
    'TIK02',
    'inbox',
    v_inbox.id,
    v_rev,
    pg_catalog.jsonb_build_object('state', 'held_unverified'),
    pg_catalog.jsonb_build_object('state', 'verified', 'site_id', p_site_id, 'ticket_id', v_ticket_id),
    'verify_whatsapp_sender',
    p_request_id
  );

  RETURN QUERY SELECT v_inbox.id, 'verified'::text, v_rev, v_ticket_id;
END;
$$;

-- Fungsi bantu untuk memvalidasi apakah personel memiliki mandat aktif pada suatu klien/lokasi tanpa membuka seluruh iam.mandate
CREATE OR REPLACE FUNCTION iam.person_has_role_at_site(
  p_person_id uuid,
  p_client_id uuid,
  p_site_id uuid,
  p_roles text[] DEFAULT NULL
) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
  SELECT EXISTS (
    SELECT 1
    FROM iam.mandate m
    JOIN iam.person p ON p.id = m.person_id
    JOIN iam.role r ON r.id = m.role_id
    WHERE m.person_id = p_person_id
      AND p.disabled_at IS NULL
      AND m.revoked_at IS NULL
      AND pg_catalog.statement_timestamp() >= m.valid_from
      AND pg_catalog.statement_timestamp() < m.valid_to
      AND m.client_id = p_client_id
      AND m.site_id = p_site_id
      AND (p_roles IS NULL OR r.code = ANY(p_roles))
  );
$$;

-- ============================================================================
-- 4. Kebijakan Row-Level Security (RLS) Tahap 1
-- ============================================================================

-- nr.branch & nr.client & iam.parameter (referensi baca sesuai mandat aktif)
DROP POLICY IF EXISTS nr_branch_read_policy ON nr.branch;
CREATE POLICY nr_branch_read_policy ON nr.branch
  FOR SELECT
  USING (
    EXISTS (
      SELECT 1 FROM iam.mandate m
      WHERE m.id::text = pg_catalog.current_setting('nr.mandate', true)
        AND m.person_id::text = pg_catalog.current_setting('nr.person', true)
        AND m.branch_id = nr.branch.id
        AND m.revoked_at IS NULL
    )
  );

DROP POLICY IF EXISTS nr_client_read_policy ON nr.client;
CREATE POLICY nr_client_read_policy ON nr.client
  FOR SELECT
  USING (iam.active_client_mandate_matches(id, NULL, NULL));

DROP POLICY IF EXISTS iam_parameter_read_policy ON iam.parameter;
CREATE POLICY iam_parameter_read_policy ON iam.parameter
  FOR SELECT
  USING (pg_catalog.current_setting('nr.mandate', true) <> '');

-- nr.site (KLI01 + menjaga isolasi ketat IT02 untuk mandat non-KLI01)
DROP POLICY IF EXISTS nr_site_mandate_read ON nr.site;
CREATE POLICY nr_site_mandate_read ON nr.site
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, id, NULL)
    OR iam.active_client_branch_mandate_matches(client_id, branch_id, ARRAY['KLI01'], ARRAY['OP', 'TP', 'FK'])
    OR iam.active_client_mandate_matches(client_id, ARRAY['KLI02'], ARRAY['OP', 'OW', 'PK'])
    OR (
      iam.active_client_mandate_matches(client_id, ARRAY['KLI01'], ARRAY['MK'])
      AND iam.person_holds_site_mandate(client_id, id)
    )
  );

DROP POLICY IF EXISTS nr_site_insert_policy ON nr.site;
CREATE POLICY nr_site_insert_policy ON nr.site
  FOR INSERT
  WITH CHECK (
    iam.active_client_branch_mandate_matches(client_id, branch_id, ARRAY['KLI01'], ARRAY['OP'])
  );

DROP POLICY IF EXISTS nr_site_update_policy ON nr.site;
CREATE POLICY nr_site_update_policy ON nr.site
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, id, ARRAY['KLI01'], ARRAY['TP'])
    OR iam.active_client_branch_mandate_matches(client_id, branch_id, ARRAY['KLI01'], ARRAY['TP'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, id, ARRAY['KLI01'], ARRAY['TP'])
    OR iam.active_client_branch_mandate_matches(client_id, branch_id, ARRAY['KLI01'], ARRAY['TP'])
  );

-- nr.contract & nr.terms (KLI02, SLA01)
DROP POLICY IF EXISTS nr_contract_read_policy ON nr.contract;
CREATE POLICY nr_contract_read_policy ON nr.contract
  FOR SELECT
  USING (
    iam.active_client_mandate_matches(
      client_id,
      ARRAY['KLI02', 'SLA01', 'AUD04', 'AUD05', 'AST03'],
      ARRAY['OW', 'OP', 'TP', 'FK', 'PK', 'MK']
    )
  );

DROP POLICY IF EXISTS nr_terms_read_policy ON nr.terms;
CREATE POLICY nr_terms_read_policy ON nr.terms
  FOR SELECT
  USING (
    iam.active_client_mandate_matches(
      client_id,
      ARRAY['KLI02', 'SLA01', 'AUD04', 'AUD05', 'AST03', 'SLA02', 'SLA03', 'SLA05', 'TIK05'],
      ARRAY['OW', 'OP', 'TP', 'FK', 'PK', 'MK', 'SP', 'TK', 'FL', 'KO']
    )
  );

DROP POLICY IF EXISTS nr_terms_insert_policy ON nr.terms;
CREATE POLICY nr_terms_insert_policy ON nr.terms
  FOR INSERT
  WITH CHECK (
    iam.active_client_mandate_matches(client_id, ARRAY['KLI02'], ARRAY['OP'])
  );

DROP POLICY IF EXISTS nr_terms_update_policy ON nr.terms;
CREATE POLICY nr_terms_update_policy ON nr.terms
  FOR UPDATE
  USING (
    iam.active_client_mandate_matches(client_id, ARRAY['KLI02', 'SLA01'], ARRAY['OW', 'PK'])
  )
  WITH CHECK (
    iam.active_client_mandate_matches(client_id, ARRAY['KLI02', 'SLA01'], ARRAY['OW', 'PK'])
  );

-- nr.coverage (KLI02, AUD01..AUD05, AST03..AST04)
DROP POLICY IF EXISTS nr_coverage_read_policy ON nr.coverage;
CREATE POLICY nr_coverage_read_policy ON nr.coverage
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, NULL)
    OR iam.active_client_mandate_matches(client_id, ARRAY['KLI02'], ARRAY['OW', 'OP', 'TP', 'FK', 'PK', 'MK'])
  );

DROP POLICY IF EXISTS nr_coverage_insert_policy ON nr.coverage;
CREATE POLICY nr_coverage_insert_policy ON nr.coverage
  FOR INSERT
  WITH CHECK (
    iam.active_client_mandate_matches(client_id, ARRAY['KLI02'], ARRAY['OP'])
  );

DROP POLICY IF EXISTS nr_coverage_update_policy ON nr.coverage;
CREATE POLICY nr_coverage_update_policy ON nr.coverage
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD05'], ARRAY['TP'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD05'], ARRAY['TP'])
  );

-- nr.setting (K01–K06, I01–I06)
DROP POLICY IF EXISTS nr_setting_read_policy ON nr.setting;
CREATE POLICY nr_setting_read_policy ON nr.setting
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, NULL)
    OR iam.active_client_mandate_matches(client_id, ARRAY['KLI02', 'SLA01', 'AUD05', 'SLA02', 'SLA03', 'SLA05'], NULL)
  );

-- nr.service_order (KLI03)
DROP POLICY IF EXISTS nr_service_order_read_policy ON nr.service_order;
CREATE POLICY nr_service_order_read_policy ON nr.service_order
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KLI03', 'TIK01', 'TIK05'], ARRAY['OP', 'MK', 'KO', 'PK', 'TP'])
  );

DROP POLICY IF EXISTS nr_service_order_insert_policy ON nr.service_order;
CREATE POLICY nr_service_order_insert_policy ON nr.service_order
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KLI03'], ARRAY['OP', 'MK', 'KO'])
  );

DROP POLICY IF EXISTS nr_service_order_update_policy ON nr.service_order;
CREATE POLICY nr_service_order_update_policy ON nr.service_order
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KLI03'], ARRAY['PK'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['KLI03'], ARRAY['PK'])
  );

-- assets.asset (AST01, AST02, AUD01, AST03, SLA05)
DROP POLICY IF EXISTS assets_asset_read_policy ON assets.asset;
CREATE POLICY assets_asset_read_policy ON assets.asset
  FOR SELECT
  USING (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['AST01', 'AST02', 'AST03', 'AST04', 'AUD01', 'AUD02', 'AUD03', 'TIK01', 'TIK05', 'SLA05'],
      ARRAY['OP', 'TP', 'SP', 'TK', 'FL', 'MK', 'KO']
    )
  );

DROP POLICY IF EXISTS assets_asset_insert_policy ON assets.asset;
CREATE POLICY assets_asset_insert_policy ON assets.asset
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AST01'], ARRAY['TP', 'SP', 'TK', 'FL'])
  );

DROP POLICY IF EXISTS assets_asset_update_policy ON assets.asset;
CREATE POLICY assets_asset_update_policy ON assets.asset
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AST01'], ARRAY['TP', 'SP', 'TK', 'FL'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AST01'], ARRAY['TP', 'SP', 'TK', 'FL'])
  );

-- assets.survey (AUD01, AUD02, AUD04, AUD05)
DROP POLICY IF EXISTS assets_survey_read_policy ON assets.survey;
CREATE POLICY assets_survey_read_policy ON assets.survey
  FOR SELECT
  USING (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['AUD01', 'AUD02', 'AUD03', 'AUD04', 'AUD05'],
      ARRAY['OP', 'TP', 'SP', 'TK', 'FL', 'PK']
    )
  );

DROP POLICY IF EXISTS assets_survey_insert_policy ON assets.survey;
CREATE POLICY assets_survey_insert_policy ON assets.survey
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD01'], ARRAY['SP', 'TK', 'FL'])
  );

DROP POLICY IF EXISTS assets_survey_update_policy ON assets.survey;
CREATE POLICY assets_survey_update_policy ON assets.survey
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD02'], ARRAY['TP'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD02'], ARRAY['TP'])
  );

-- assets.finding (AUD01, AUD02, AUD03, AUD04, AUD05)
DROP POLICY IF EXISTS assets_finding_read_policy ON assets.finding;
CREATE POLICY assets_finding_read_policy ON assets.finding
  FOR SELECT
  USING (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['AUD01', 'AUD02', 'AUD03', 'AUD04', 'AUD05'],
      ARRAY['OP', 'TP', 'SP', 'TK', 'FL', 'PK']
    )
  );

DROP POLICY IF EXISTS assets_finding_insert_policy ON assets.finding;
CREATE POLICY assets_finding_insert_policy ON assets.finding
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD01'], ARRAY['SP', 'TK', 'FL'])
  );

DROP POLICY IF EXISTS assets_finding_update_policy ON assets.finding;
CREATE POLICY assets_finding_update_policy ON assets.finding
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD02', 'AUD03'], ARRAY['TP'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD02', 'AUD03'], ARRAY['TP'])
  );

-- assets.retest (AUD03)
DROP POLICY IF EXISTS assets_retest_read_policy ON assets.retest;
CREATE POLICY assets_retest_read_policy ON assets.retest
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD03', 'AUD04', 'AUD05'], ARRAY['TP', 'SP', 'TK', 'FL', 'OP'])
  );

DROP POLICY IF EXISTS assets_retest_insert_policy ON assets.retest;
CREATE POLICY assets_retest_insert_policy ON assets.retest
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD03'], ARRAY['SP', 'TK', 'FL'])
  );

DROP POLICY IF EXISTS assets_retest_update_policy ON assets.retest;
CREATE POLICY assets_retest_update_policy ON assets.retest
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD03'], ARRAY['TP'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD03'], ARRAY['TP'])
  );

-- assets.handover (AUD04, AUD05)
DROP POLICY IF EXISTS assets_handover_read_policy ON assets.handover;
CREATE POLICY assets_handover_read_policy ON assets.handover
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD04', 'AUD05'], ARRAY['OP', 'TP', 'PK'])
  );

DROP POLICY IF EXISTS assets_handover_insert_policy ON assets.handover;
CREATE POLICY assets_handover_insert_policy ON assets.handover
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD04'], ARRAY['OP'])
  );

DROP POLICY IF EXISTS assets_handover_update_policy ON assets.handover;
CREATE POLICY assets_handover_update_policy ON assets.handover
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD04'], ARRAY['TP', 'PK'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AUD04'], ARRAY['TP', 'PK'])
  );

-- assets.schedule (AST03, AST04)
DROP POLICY IF EXISTS assets_schedule_read_policy ON assets.schedule;
CREATE POLICY assets_schedule_read_policy ON assets.schedule
  FOR SELECT
  USING (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['AST03', 'AST04'],
      ARRAY['OP', 'TP', 'SP', 'TK', 'FL', 'KO', 'MK']
    )
  );

DROP POLICY IF EXISTS assets_schedule_insert_policy ON assets.schedule;
CREATE POLICY assets_schedule_insert_policy ON assets.schedule
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AST03'], ARRAY['OP', 'TP'])
  );

DROP POLICY IF EXISTS assets_schedule_update_policy ON assets.schedule;
CREATE POLICY assets_schedule_update_policy ON assets.schedule
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AST03', 'AST04'], ARRAY['TP', 'SP', 'TK', 'FL', 'KO'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['AST03', 'AST04'], ARRAY['TP', 'SP', 'TK', 'FL', 'KO'])
  );

-- svc.ticket, svc.report, svc.timeline perluasan untuk TIK03, TIK05, AST04 (R19), SLA02..SLA05
DROP POLICY IF EXISTS svc_ticket_read_policy ON svc.ticket;
CREATE POLICY svc_ticket_read_policy ON svc.ticket
  FOR SELECT
  USING (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['TIK01', 'TIK03', 'TIK05', 'SLA02', 'SLA03', 'SLA04', 'SLA05', 'AST04', 'ticket.list', 'ticket.read', 'ticket.create']
    )
  );

DROP POLICY IF EXISTS svc_ticket_insert_policy ON svc.ticket;
CREATE POLICY svc_ticket_insert_policy ON svc.ticket
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['TIK01', 'AST04', 'ticket.create'],
      ARRAY['OP', 'TP', 'SP', 'TK', 'FL', 'MK', 'KO']
    )
  );

DROP POLICY IF EXISTS svc_ticket_update_policy ON svc.ticket;
CREATE POLICY svc_ticket_update_policy ON svc.ticket
  FOR UPDATE
  USING (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['TIK03', 'TIK05', 'SLA02'],
      ARRAY['TP', 'OP', 'SP', 'TK', 'FL']
    )
  )
  WITH CHECK (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['TIK03', 'TIK05', 'SLA02'],
      ARRAY['TP', 'OP', 'SP', 'TK', 'FL']
    )
  );

DROP POLICY IF EXISTS svc_report_read_policy ON svc.report;
CREATE POLICY svc_report_read_policy ON svc.report
  FOR SELECT
  USING (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['TIK01', 'TIK03', 'TIK05', 'AST04', 'ticket.list', 'ticket.read', 'ticket.create']
    )
  );

DROP POLICY IF EXISTS svc_report_insert_policy ON svc.report;
CREATE POLICY svc_report_insert_policy ON svc.report
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['TIK01', 'AST04', 'ticket.create'],
      ARRAY['OP', 'TP', 'SP', 'TK', 'FL', 'MK', 'KO']
    )
  );

DROP POLICY IF EXISTS svc_report_update_policy ON svc.report;
CREATE POLICY svc_report_update_policy ON svc.report
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['TIK03'], ARRAY['TP'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['TIK03'], ARRAY['TP'])
  );

DROP POLICY IF EXISTS svc_ticket_attachment_update_policy ON svc.ticket_attachment;
CREATE POLICY svc_ticket_attachment_update_policy ON svc.ticket_attachment
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['TIK03'], ARRAY['TP'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['TIK03'], ARRAY['TP'])
  );

DROP POLICY IF EXISTS svc_timeline_read_policy ON svc.timeline;
CREATE POLICY svc_timeline_read_policy ON svc.timeline
  FOR SELECT
  USING (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['TIK01', 'TIK03', 'TIK05', 'SLA02', 'SLA04', 'AST04', 'ticket.list', 'ticket.read', 'ticket.create'],
      ARRAY['OP', 'TP', 'SP', 'TK', 'FL', 'MK', 'KO']
    )
  );

DROP POLICY IF EXISTS svc_timeline_insert_policy ON svc.timeline;
CREATE POLICY svc_timeline_insert_policy ON svc.timeline
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(
      client_id,
      site_id,
      ARRAY['TIK01', 'TIK03', 'TIK05', 'SLA02', 'SLA04', 'AST04', 'ticket.create'],
      ARRAY['OP', 'TP', 'SP', 'TK', 'FL', 'MK', 'KO']
    )
    AND actor::text = pg_catalog.current_setting('nr.mandate', true)
  );

-- svc.pause (SLA03)
DROP POLICY IF EXISTS svc_pause_read_policy ON svc.pause;
CREATE POLICY svc_pause_read_policy ON svc.pause
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['SLA03', 'SLA02', 'TIK05'], ARRAY['SP', 'TK', 'FL', 'TP', 'OP'])
  );

DROP POLICY IF EXISTS svc_pause_insert_policy ON svc.pause;
CREATE POLICY svc_pause_insert_policy ON svc.pause
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['SLA03'], ARRAY['SP', 'TK', 'FL', 'TP'])
  );

DROP POLICY IF EXISTS svc_pause_update_policy ON svc.pause;
CREATE POLICY svc_pause_update_policy ON svc.pause
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['SLA03'], ARRAY['TP'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['SLA03'], ARRAY['TP'])
  );

-- field.wo (baca untuk validasi WO asal pada SLA05)
DROP POLICY IF EXISTS field_wo_read_s1_policy ON field.wo;
CREATE POLICY field_wo_read_s1_policy ON field.wo
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['SLA05', 'TIK05'], ARRAY['OP', 'TP', 'TK', 'MK', 'KO'])
  );

-- svc.warranty & svc.warranty_claim (SLA05)
DROP POLICY IF EXISTS svc_warranty_read_policy ON svc.warranty;
CREATE POLICY svc_warranty_read_policy ON svc.warranty
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['SLA05', 'TIK05'], ARRAY['OP', 'TP', 'TK', 'MK', 'KO'])
  );

DROP POLICY IF EXISTS svc_warranty_claim_read_policy ON svc.warranty_claim;
CREATE POLICY svc_warranty_claim_read_policy ON svc.warranty_claim
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['SLA05', 'TIK05'], ARRAY['OP', 'TP', 'TK', 'MK', 'KO'])
  );

DROP POLICY IF EXISTS svc_warranty_claim_insert_policy ON svc.warranty_claim;
CREATE POLICY svc_warranty_claim_insert_policy ON svc.warranty_claim
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['SLA05'], ARRAY['OP', 'TK', 'MK', 'KO'])
  );

DROP POLICY IF EXISTS svc_warranty_claim_update_policy ON svc.warranty_claim;
CREATE POLICY svc_warranty_claim_update_policy ON svc.warranty_claim
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['SLA05'], ARRAY['TP'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['SLA05'], ARRAY['TP'])
  );

-- bridge.outbox, bridge.attempt, bridge.notice (TIK04, SLA04)
DROP POLICY IF EXISTS bridge_outbox_read_policy ON bridge.outbox;
CREATE POLICY bridge_outbox_read_policy ON bridge.outbox
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['TIK04', 'SLA04'], ARRAY['OP', 'TP'])
  );

DROP POLICY IF EXISTS bridge_outbox_update_policy ON bridge.outbox;
CREATE POLICY bridge_outbox_update_policy ON bridge.outbox
  FOR UPDATE
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['TIK04'], ARRAY['OP'])
  )
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['TIK04'], ARRAY['OP'])
  );

DROP POLICY IF EXISTS bridge_attempt_read_policy ON bridge.attempt;
CREATE POLICY bridge_attempt_read_policy ON bridge.attempt
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['TIK04'], ARRAY['OP', 'TP'])
  );

DROP POLICY IF EXISTS bridge_attempt_insert_policy ON bridge.attempt;
CREATE POLICY bridge_attempt_insert_policy ON bridge.attempt
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['TIK04'], ARRAY['OP'])
  );

DROP POLICY IF EXISTS bridge_notice_insert_policy ON bridge.notice;
CREATE POLICY bridge_notice_insert_policy ON bridge.notice
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, NULL)
  );

DROP POLICY IF EXISTS bridge_notice_read_policy ON bridge.notice;
CREATE POLICY bridge_notice_read_policy ON bridge.notice
  FOR SELECT
  USING (
    recipient::text = pg_catalog.current_setting('nr.person', true)
    OR iam.active_mandate_matches(client_id, site_id, ARRAY['SLA04', 'TIK04'], ARRAY['OP', 'TP'])
  );

-- docs.file baca metadata terverifikasi dalam cakupan site/klien yang sama (tanpa object_key!)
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
          'SLA01', 'SLA03', 'SLA05'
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
            'TIK02', 'SLA01', 'SLA03', 'SLA05'
          ]
        )
      )
    )
    OR (
      iam.active_client_mandate_matches(client_id, ARRAY['KLI01', 'KLI02', 'SLA01'], ARRAY['OW', 'OP', 'TP', 'PK'])
      AND purpose IN ('document', 'qc', 'receipt')
    )
  );

-- ============================================================================
-- 5. Hak Akses Least-Privilege untuk nr_runtime (Tanpa BYPASSRLS)
-- ============================================================================

GRANT USAGE ON SCHEMA assets, field TO nr_runtime;

GRANT SELECT ON nr.branch, nr.client, iam.parameter, nr.contract, nr.setting, field.wo, svc.warranty TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON nr.site TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON nr.terms TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON nr.coverage TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON nr.service_order TO nr_runtime;

GRANT SELECT, INSERT, UPDATE ON assets.asset TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON assets.survey TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON assets.finding TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON assets.retest TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON assets.handover TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON assets.schedule TO nr_runtime;

GRANT UPDATE ON svc.ticket, svc.report, svc.ticket_attachment TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON svc.pause TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON svc.warranty_claim TO nr_runtime;

GRANT SELECT, INSERT, UPDATE ON bridge.outbox TO nr_runtime;
GRANT SELECT, INSERT ON bridge.attempt TO nr_runtime;
GRANT SELECT, INSERT ON bridge.notice TO nr_runtime;

REVOKE ALL ON ALL FUNCTIONS IN SCHEMA iam, docs, assets, bridge FROM PUBLIC;
GRANT EXECUTE ON FUNCTION
  iam.active_client_mandate_matches(uuid, text[], text[]),
  iam.active_client_branch_mandate_matches(uuid, uuid, text[], text[]),
  iam.person_holds_site_mandate(uuid, uuid),
  iam.person_has_role_at_site(uuid, uuid, uuid, text[]),
  docs.register_quarantine_file(uuid, uuid, text, text, text, text, bigint, uuid),
  assets.evaluate_cohort_readiness(uuid),
  assets.activate_simultaneous_cohort(uuid, uuid),
  bridge.ingest_whatsapp_message(text, text, timestamptz, bytea, text, text),
  bridge.ingest_whatsapp_status(text, text, text, text, timestamptz),
  bridge.list_pending_inbox(timestamptz, uuid, integer),
  bridge.verify_inbox_sender(uuid, uuid, uuid, uuid, uuid)
TO nr_runtime;

COMMIT;
