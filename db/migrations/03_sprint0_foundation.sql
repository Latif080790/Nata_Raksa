-- NR-DOC-011 / NR-DOC-012 Sprint 0 Forward Migration (F02–F06)
-- Dijalankan setelah db/baseline/01_schema.sql dan db/baseline/02_controls.sql
-- tanpa mengubah kedua berkas baseline NR-DOC-008.

BEGIN;

-- 1. Perluasan kolom kompatibel pada tabel baseline
ALTER TABLE iam.mandate
  ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision > 0);

ALTER TABLE docs.file
  ADD COLUMN IF NOT EXISTS purpose text NOT NULL DEFAULT 'document'
  CHECK (purpose IN ('ticket', 'visit', 'qc', 'receipt', 'project', 'document'));

-- 2. Tabel sesi server & tantangan MFA (AKS01 / F03)
CREATE TABLE IF NOT EXISTS iam.app_session (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  token_hash text NOT NULL UNIQUE,
  login_id uuid NOT NULL REFERENCES iam.login(id),
  person_id uuid NOT NULL REFERENCES iam.person(id),
  session_epoch bigint NOT NULL,
  mfa_verified boolean NOT NULL DEFAULT false,
  ip_address text,
  user_agent text,
  expires_at timestamptz NOT NULL,
  revoked_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
COMMENT ON TABLE iam.app_session IS 'Sesi server Sanctum/SPA yang dapat dicabut seketika';
CREATE INDEX IF NOT EXISTS app_session_login_idx ON iam.app_session (login_id);
CREATE INDEX IF NOT EXISTS app_session_person_idx ON iam.app_session (person_id);

CREATE TABLE IF NOT EXISTS iam.mfa_challenge (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  session_id uuid NOT NULL REFERENCES iam.app_session(id) ON DELETE CASCADE,
  login_id uuid NOT NULL REFERENCES iam.login(id),
  attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0),
  expires_at timestamptz NOT NULL,
  consumed_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
COMMENT ON TABLE iam.mfa_challenge IS 'Tantangan MFA 6 digit terikat sesi pra-verifikasi';
CREATE INDEX IF NOT EXISTS mfa_challenge_session_idx ON iam.mfa_challenge (session_id);

-- 3. Tabel kunci idempotensi aplikasi umum di luar fin.request (NR-DOC-009 hlm. 10 & F04)
CREATE TABLE IF NOT EXISTS iam.idempotency_key (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  person_id uuid NOT NULL REFERENCES iam.person(id),
  mandate_id uuid NOT NULL,
  operation text NOT NULL,
  request_key uuid NOT NULL,
  payload_sha256 text NOT NULL CHECK (length(payload_sha256) = 64),
  state text NOT NULL CHECK (state IN ('in_progress', 'completed')),
  target_id uuid,
  response_status integer,
  response_body jsonb,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id, site_id) REFERENCES nr.site(client_id, id),
  FOREIGN KEY (client_id, site_id, mandate_id) REFERENCES iam.mandate(client_id, site_id, id),
  UNIQUE (client_id, operation, request_key)
);
COMMENT ON TABLE iam.idempotency_key IS 'Catatan idempotensi operasi tulis terikat klien, operasi, pelaku, mandat dan hash payload';
CREATE INDEX IF NOT EXISTS idempotency_lookup_idx ON iam.idempotency_key (person_id, operation, request_key);

-- 4. Tabel relasi privat tiket dan lampiran foto (F06 & ADR-001 Opsi 1)
CREATE TABLE IF NOT EXISTS svc.ticket_attachment (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  ticket_id uuid NOT NULL,
  report_id uuid NOT NULL,
  file_id uuid NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id, site_id) REFERENCES nr.site(client_id, id),
  FOREIGN KEY (client_id, site_id, ticket_id) REFERENCES svc.ticket(client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, report_id) REFERENCES svc.report(client_id, site_id, id),
  FOREIGN KEY (client_id, site_id, file_id) REFERENCES docs.file(client_id, site_id, id),
  UNIQUE (file_id)
);
COMMENT ON TABLE svc.ticket_attachment IS 'Relasi atomik lampiran foto privat ke tiket tanpa pemakaian ulang lintas objek';
CREATE INDEX IF NOT EXISTS ticket_attachment_ticket_idx ON svc.ticket_attachment (client_id, site_id, ticket_id);

-- Aktifkan RLS & cabut akses PUBLIC pada semua tabel baru
DO $rls$
DECLARE
  tbl text;
BEGIN
  FOREACH tbl IN ARRAY ARRAY[
    'iam.app_session',
    'iam.mfa_challenge',
    'iam.idempotency_key',
    'svc.ticket_attachment'
  ]
  LOOP
    EXECUTE format('ALTER TABLE %s ENABLE ROW LEVEL SECURITY', tbl);
    EXECUTE format('REVOKE ALL ON TABLE %s FROM PUBLIC', tbl);
  END LOOP;
END
$rls$;

-- Paksa RLS berlaku juga apabila pemilik skema diuji dengan FORCE ROW LEVEL SECURITY pada tabel bisnis Sprint 0
ALTER TABLE nr.site FORCE ROW LEVEL SECURITY;
ALTER TABLE iam.mandate FORCE ROW LEVEL SECURITY;
ALTER TABLE iam.audit FORCE ROW LEVEL SECURITY;
ALTER TABLE iam.idempotency_key FORCE ROW LEVEL SECURITY;
ALTER TABLE svc.ticket FORCE ROW LEVEL SECURITY;
ALTER TABLE svc.report FORCE ROW LEVEL SECURITY;
ALTER TABLE svc.timeline FORCE ROW LEVEL SECURITY;
ALTER TABLE svc.ticket_attachment FORCE ROW LEVEL SECURITY;
ALTER TABLE docs.file FORCE ROW LEVEL SECURITY;
ALTER TABLE docs.publication FORCE ROW LEVEL SECURITY;
ALTER TABLE bridge.outbox FORCE ROW LEVEL SECURITY;

-- 5. Fungsi pemeriksa konteks sesi + mandat aktif (SECURITY DEFINER)
CREATE OR REPLACE FUNCTION iam.active_mandate_matches(
  p_client uuid,
  p_site uuid,
  p_actions text[] DEFAULT NULL,
  p_roles text[] DEFAULT NULL
) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
  SELECT EXISTS (
    SELECT 1
    FROM iam.mandate m
    JOIN iam.person p ON p.id = m.person_id
    JOIN iam.role r ON r.id = m.role_id
    JOIN nr.site s ON s.id = m.site_id AND s.client_id = m.client_id AND s.branch_id = m.branch_id
    WHERE m.id::text = pg_catalog.current_setting('nr.mandate', true)
      AND p.id::text = pg_catalog.current_setting('nr.person', true)
      AND p.disabled_at IS NULL
      AND m.revoked_at IS NULL
      AND pg_catalog.statement_timestamp() >= m.valid_from
      AND pg_catalog.statement_timestamp() < m.valid_to
      AND m.client_id = p_client
      AND m.site_id = p_site
      AND (p_actions IS NULL OR m.action = ANY(p_actions))
      AND (p_roles IS NULL OR r.code = ANY(p_roles))
  );
$$;

-- 6. Fungsi SECURITY DEFINER untuk siklus autentikasi sesi & MFA (tanpa mengekspos password_hash ke role runtime)
CREATE OR REPLACE FUNCTION iam.auth_find_login(p_login_key text)
RETURNS TABLE (
  login_id uuid,
  person_id uuid,
  person_name text,
  password_hash text,
  mfa_secret text,
  session_epoch bigint,
  person_disabled boolean
)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
  SELECT
    l.id,
    p.id,
    p.name,
    l.password_hash,
    pg_catalog.encode(l.mfa_enc, 'escape'),
    l.session_epoch,
    (p.disabled_at IS NOT NULL)
  FROM iam.login l
  JOIN iam.person p ON p.id = l.person_id
  WHERE l.login_key = p_login_key;
$$;

CREATE OR REPLACE FUNCTION iam.auth_create_session(
  p_token_hash text,
  p_login_id uuid,
  p_mfa_verified boolean,
  p_ttl_seconds integer,
  p_ip text DEFAULT NULL,
  p_ua text DEFAULT NULL
) RETURNS TABLE (
  session_id uuid,
  challenge_id uuid
)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
  v_login iam.login%ROWTYPE;
  v_person iam.person%ROWTYPE;
  v_sid uuid;
  v_cid uuid;
BEGIN
  SELECT * INTO v_login FROM iam.login WHERE id = p_login_id;
  IF NOT FOUND THEN
    RAISE EXCEPTION 'login_not_found';
  END IF;
  SELECT * INTO v_person FROM iam.person WHERE id = v_login.person_id;
  IF NOT FOUND OR v_person.disabled_at IS NOT NULL THEN
    RAISE EXCEPTION 'person_disabled';
  END IF;

  INSERT INTO iam.app_session (
    token_hash, login_id, person_id, session_epoch, mfa_verified, ip_address, user_agent, expires_at
  ) VALUES (
    p_token_hash,
    v_login.id,
    v_person.id,
    v_login.session_epoch,
    p_mfa_verified,
    p_ip,
    p_ua,
    pg_catalog.clock_timestamp() + pg_catalog.make_interval(secs => p_ttl_seconds)
  ) RETURNING id INTO v_sid;

  IF NOT p_mfa_verified THEN
    INSERT INTO iam.mfa_challenge (
      session_id, login_id, expires_at
    ) VALUES (
      v_sid,
      v_login.id,
      pg_catalog.clock_timestamp() + interval '5 minutes'
    ) RETURNING id INTO v_cid;
  END IF;

  RETURN QUERY SELECT v_sid, v_cid;
END;
$$;

CREATE OR REPLACE FUNCTION iam.auth_resolve_session(p_token_hash text)
RETURNS TABLE (
  session_id uuid,
  login_id uuid,
  person_id uuid,
  person_name text,
  mfa_verified boolean
)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
  SELECT
    s.id,
    s.login_id,
    p.id,
    p.name,
    s.mfa_verified
  FROM iam.app_session s
  JOIN iam.login l ON l.id = s.login_id
  JOIN iam.person p ON p.id = s.person_id
  WHERE s.token_hash = p_token_hash
    AND s.revoked_at IS NULL
    AND s.expires_at > pg_catalog.clock_timestamp()
    AND s.session_epoch = l.session_epoch
    AND p.disabled_at IS NULL;
$$;

CREATE OR REPLACE FUNCTION iam.auth_complete_mfa(
  p_token_hash text,
  p_challenge_id uuid,
  p_new_token_hash text,
  p_code_valid boolean
) RETURNS TABLE (
  person_id uuid,
  person_name text
)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
  v_sess iam.app_session%ROWTYPE;
  v_chal iam.mfa_challenge%ROWTYPE;
  v_login iam.login%ROWTYPE;
  v_person iam.person%ROWTYPE;
BEGIN
  SELECT * INTO v_sess
  FROM iam.app_session
  WHERE token_hash = p_token_hash
    AND revoked_at IS NULL
    AND expires_at > pg_catalog.clock_timestamp()
  FOR UPDATE;
  IF NOT FOUND THEN
    RAISE EXCEPTION 'session_expired';
  END IF;

  SELECT * INTO v_chal
  FROM iam.mfa_challenge
  WHERE id = p_challenge_id
    AND session_id = v_sess.id
  FOR UPDATE;
  IF NOT FOUND OR v_chal.consumed_at IS NOT NULL OR v_chal.expires_at <= pg_catalog.clock_timestamp() THEN
    RAISE EXCEPTION 'challenge_invalid';
  END IF;

  IF v_chal.attempts >= 5 THEN
    UPDATE iam.app_session SET revoked_at = pg_catalog.clock_timestamp() WHERE id = v_sess.id;
    RAISE EXCEPTION 'challenge_locked';
  END IF;

  IF NOT p_code_valid THEN
    UPDATE iam.mfa_challenge SET attempts = attempts + 1 WHERE id = v_chal.id;
    RETURN;
  END IF;

  SELECT * INTO v_login FROM iam.login WHERE id = v_sess.login_id;
  SELECT * INTO v_person FROM iam.person WHERE id = v_sess.person_id;
  IF v_person.disabled_at IS NOT NULL OR v_sess.session_epoch <> v_login.session_epoch THEN
    RAISE EXCEPTION 'session_expired';
  END IF;

  UPDATE iam.mfa_challenge SET consumed_at = pg_catalog.clock_timestamp() WHERE id = v_chal.id;
  -- Rotasi token sesi saat MFA selesai (IT03)
  UPDATE iam.app_session
  SET token_hash = p_new_token_hash,
      mfa_verified = true
  WHERE id = v_sess.id;

  RETURN QUERY SELECT v_person.id, v_person.name;
END;
$$;

CREATE OR REPLACE FUNCTION iam.auth_get_mfa_secret_for_challenge(
  p_token_hash text,
  p_challenge_id uuid
) RETURNS text
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
  SELECT pg_catalog.encode(l.mfa_enc, 'escape')
  FROM iam.mfa_challenge c
  JOIN iam.app_session s ON s.id = c.session_id
  JOIN iam.login l ON l.id = s.login_id
  JOIN iam.person p ON p.id = s.person_id
  WHERE c.id = p_challenge_id
    AND s.token_hash = p_token_hash
    AND s.revoked_at IS NULL
    AND s.expires_at > pg_catalog.clock_timestamp()
    AND c.consumed_at IS NULL
    AND c.expires_at > pg_catalog.clock_timestamp()
    AND c.attempts < 5
    AND p.disabled_at IS NULL
    AND s.session_epoch = l.session_epoch;
$$;

CREATE OR REPLACE FUNCTION iam.auth_logout_session(p_token_hash text)
RETURNS boolean
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
  UPDATE iam.app_session
  SET revoked_at = pg_catalog.clock_timestamp()
  WHERE token_hash = p_token_hash
    AND revoked_at IS NULL;
  RETURN FOUND;
END;
$$;

CREATE OR REPLACE FUNCTION iam.auth_list_my_mandates()
RETURNS TABLE (
  mandate_id uuid,
  role_code text,
  action text,
  site_id uuid,
  client_id uuid,
  branch_id uuid,
  expires_at timestamptz
)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
  SELECT
    m.id,
    r.code,
    m.action,
    m.site_id,
    m.client_id,
    m.branch_id,
    m.valid_to
  FROM iam.mandate m
  JOIN iam.role r ON r.id = m.role_id
  JOIN iam.person p ON p.id = m.person_id
  WHERE p.id::text = pg_catalog.current_setting('nr.person', true)
    AND p.disabled_at IS NULL
    AND m.revoked_at IS NULL
    AND pg_catalog.statement_timestamp() >= m.valid_from
    AND pg_catalog.statement_timestamp() < m.valid_to
  ORDER BY m.created_at ASC, m.id ASC;
$$;

-- Fungsi pencabutan sesi akun oleh AD (AKS01 / IT13)
CREATE OR REPLACE FUNCTION iam.revoke_account_sessions(
  p_target_account uuid,
  p_reason text,
  p_request_id uuid
) RETURNS TABLE (
  account_id uuid,
  new_epoch bigint
)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
  v_mandate iam.mandate%ROWTYPE;
  v_role_code text;
  v_login iam.login%ROWTYPE;
  v_epoch bigint;
BEGIN
  SELECT m.*, r.code INTO v_mandate.id, v_mandate.client_id, v_mandate.site_id, v_mandate.branch_id,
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
    AND r.code = 'AD'
    AND m.action IN ('AKS01', 'session.revoke');

  IF NOT FOUND THEN
    RAISE EXCEPTION 'forbidden_mandate';
  END IF;

  -- Cocokkan baik berdasarkan iam.login.id maupun iam.person.id pada cakupan klien/cabang AD
  SELECT l.* INTO v_login
  FROM iam.login l
  WHERE (l.id = p_target_account OR l.person_id = p_target_account)
    AND EXISTS (
      SELECT 1 FROM iam.mandate tm
      WHERE tm.person_id = l.person_id
        AND tm.client_id = v_mandate.client_id
        AND tm.branch_id = v_mandate.branch_id
    )
  FOR UPDATE;

  IF NOT FOUND THEN
    RAISE EXCEPTION 'target_not_found';
  END IF;

  UPDATE iam.login
  SET session_epoch = session_epoch + 1
  WHERE id = v_login.id
  RETURNING session_epoch INTO v_epoch;

  UPDATE iam.app_session
  SET revoked_at = pg_catalog.clock_timestamp()
  WHERE login_id = v_login.id
    AND revoked_at IS NULL;

  INSERT INTO iam.audit (
    client_id, site_id, actor, person_id, role_code, action, object_type, object_id,
    revision, old_value, new_value, reason, request_id
  ) VALUES (
    v_mandate.client_id,
    v_mandate.site_id,
    v_mandate.id,
    v_mandate.person_id,
    v_role_code,
    'AKS01',
    'account',
    v_login.id,
    v_epoch::integer,
    pg_catalog.jsonb_build_object('session_epoch', v_login.session_epoch),
    pg_catalog.jsonb_build_object('session_epoch', v_epoch, 'state', 'revoked'),
    p_reason,
    p_request_id
  );

  RETURN QUERY SELECT v_login.id, v_epoch;
END;
$$;

-- Fungsi penarikan mandat oleh OW atau PK (AKS04 / IT14)
CREATE OR REPLACE FUNCTION iam.withdraw_target_mandate(
  p_target_mandate uuid,
  p_base_revision integer,
  p_reason text,
  p_request_id uuid
) RETURNS TABLE (
  mandate_id uuid,
  new_state text,
  new_revision integer
)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
  v_actor iam.mandate%ROWTYPE;
  v_actor_role text;
  v_target iam.mandate%ROWTYPE;
  v_rev integer;
BEGIN
  SELECT m.*, r.code INTO v_actor.id, v_actor.client_id, v_actor.site_id, v_actor.branch_id,
    v_actor.person_id, v_actor.role_id, v_actor.action, v_actor.ceiling,
    v_actor.valid_from, v_actor.valid_to, v_actor.revoked_at, v_actor.issued_by,
    v_actor.parent_id, v_actor.evidence_ref, v_actor.created_at, v_actor.revision, v_actor_role
  FROM iam.mandate m
  JOIN iam.person p ON p.id = m.person_id
  JOIN iam.role r ON r.id = m.role_id
  WHERE m.id::text = pg_catalog.current_setting('nr.mandate', true)
    AND p.id::text = pg_catalog.current_setting('nr.person', true)
    AND p.disabled_at IS NULL
    AND m.revoked_at IS NULL
    AND pg_catalog.clock_timestamp() >= m.valid_from
    AND pg_catalog.clock_timestamp() < m.valid_to
    AND r.code IN ('OW', 'PK')
    AND m.action IN ('AKS04', 'mandate.withdraw');

  IF NOT FOUND THEN
    RAISE EXCEPTION 'forbidden_mandate';
  END IF;

  SELECT * INTO v_target
  FROM iam.mandate
  WHERE id = p_target_mandate
    AND client_id = v_actor.client_id
    AND branch_id = v_actor.branch_id
    AND (v_actor_role = 'OW' OR site_id = v_actor.site_id)
  FOR UPDATE;

  IF NOT FOUND THEN
    RAISE EXCEPTION 'target_not_found';
  END IF;

  IF v_target.revision <> p_base_revision THEN
    RAISE EXCEPTION 'stale_revision';
  END IF;

  IF v_target.revoked_at IS NOT NULL THEN
    RETURN QUERY SELECT v_target.id, 'revoked'::text, v_target.revision;
    RETURN;
  END IF;

  UPDATE iam.mandate
  SET revoked_at = pg_catalog.clock_timestamp(),
      revision = revision + 1
  WHERE id = v_target.id
  RETURNING revision INTO v_rev;

  INSERT INTO iam.audit (
    client_id, site_id, actor, person_id, role_code, action, object_type, object_id,
    revision, old_value, new_value, reason, request_id
  ) VALUES (
    v_target.client_id,
    v_target.site_id,
    v_actor.id,
    v_actor.person_id,
    v_actor_role,
    'AKS04',
    'mandate',
    v_target.id,
    v_rev,
    pg_catalog.jsonb_build_object('state', 'active', 'revision', v_target.revision),
    pg_catalog.jsonb_build_object('state', 'revoked', 'revision', v_rev),
    p_reason,
    p_request_id
  );

  RETURN QUERY SELECT v_target.id, 'revoked'::text, v_rev;
END;
$$;

-- 7. Fungsi SECURITY DEFINER untuk manajemen berkas privat tanpa membocorkan object_key pada tabel docs.file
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
  SELECT m.*, r.code INTO v_mandate.id, v_mandate.client_id, v_mandate.site_id, v_mandate.branch_id,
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
    AND m.action IN ('INT01', 'file.upload', 'TIK01');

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

CREATE OR REPLACE FUNCTION docs.transition_file_verification(
  p_file_id uuid,
  p_new_state text
) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
  IF p_new_state NOT IN ('verified', 'withdrawn') THEN
    RAISE EXCEPTION 'invalid_file_state';
  END IF;
  UPDATE docs.file
  SET state = p_new_state
  WHERE id = p_file_id
    AND (state = 'quarantine' OR (state = 'verified' AND p_new_state = 'withdrawn'));
END;
$$;

CREATE OR REPLACE FUNCTION docs.open_authorized_evidence(p_file_id uuid)
RETURNS TABLE (
  object_key text,
  mime text,
  bytes bigint,
  sha256 text,
  file_state text
)
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
  v_file docs.file%ROWTYPE;
BEGIN
  SELECT * INTO v_file FROM docs.file WHERE id = p_file_id;
  IF NOT FOUND THEN
    RETURN;
  END IF;

  IF NOT iam.active_mandate_matches(
    v_file.client_id,
    v_file.site_id,
    ARRAY['INT01', 'file.read', 'TIK01', 'TIK05']
  ) THEN
    RETURN;
  END IF;

  -- Hanya bukti yang sudah tertaut ke tiket pada outlet tersebut yang dapat dibuka sebagai evidence
  IF NOT EXISTS (
    SELECT 1 FROM svc.ticket_attachment ta
    WHERE ta.file_id = v_file.id
      AND ta.client_id = v_file.client_id
      AND ta.site_id = v_file.site_id
  ) THEN
    RETURN;
  END IF;

  RETURN QUERY SELECT v_file.object_key, v_file.mime, v_file.bytes, v_file.sha256, v_file.state;
END;
$$;

-- 8. Kebijakan Row-Level Security (RLS) pada tabel Sprint 0
DROP POLICY IF EXISTS nr_site_mandate_read ON nr.site;
CREATE POLICY nr_site_mandate_read ON nr.site
  FOR SELECT USING (iam.active_mandate_matches(client_id, id, NULL));

DROP POLICY IF EXISTS iam_mandate_self_read ON iam.mandate;
CREATE POLICY iam_mandate_self_read ON iam.mandate
  FOR SELECT USING (
    person_id::text = pg_catalog.current_setting('nr.person', true)
    AND revoked_at IS NULL
  );

DROP POLICY IF EXISTS iam_idempotency_policy ON iam.idempotency_key;
CREATE POLICY iam_idempotency_policy ON iam.idempotency_key
  FOR ALL
  USING (iam.active_mandate_matches(client_id, site_id, NULL))
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, NULL)
    AND person_id::text = pg_catalog.current_setting('nr.person', true)
    AND mandate_id::text = pg_catalog.current_setting('nr.mandate', true)
  );

DROP POLICY IF EXISTS iam_audit_insert_policy ON iam.audit;
CREATE POLICY iam_audit_insert_policy ON iam.audit
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, NULL)
    AND person_id::text = pg_catalog.current_setting('nr.person', true)
    AND actor::text = pg_catalog.current_setting('nr.mandate', true)
  );

DROP POLICY IF EXISTS iam_audit_read_policy ON iam.audit;
CREATE POLICY iam_audit_read_policy ON iam.audit
  FOR SELECT
  USING (iam.active_mandate_matches(client_id, site_id, ARRAY['AKS01', 'AKS03', 'AKS04', 'NFA05']));

DROP POLICY IF EXISTS svc_ticket_read_policy ON svc.ticket;
CREATE POLICY svc_ticket_read_policy ON svc.ticket
  FOR SELECT
  USING (iam.active_mandate_matches(client_id, site_id, ARRAY['TIK01', 'TIK05', 'ticket.list', 'ticket.read', 'ticket.create']));

DROP POLICY IF EXISTS svc_ticket_insert_policy ON svc.ticket;
CREATE POLICY svc_ticket_insert_policy ON svc.ticket
  FOR INSERT
  WITH CHECK (iam.active_mandate_matches(
    client_id,
    site_id,
    ARRAY['TIK01', 'ticket.create'],
    ARRAY['OP', 'TP', 'TK', 'FL', 'MK', 'KO']
  ));

DROP POLICY IF EXISTS svc_report_read_policy ON svc.report;
CREATE POLICY svc_report_read_policy ON svc.report
  FOR SELECT
  USING (iam.active_mandate_matches(client_id, site_id, ARRAY['TIK01', 'TIK05', 'ticket.list', 'ticket.read', 'ticket.create']));

DROP POLICY IF EXISTS svc_report_insert_policy ON svc.report;
CREATE POLICY svc_report_insert_policy ON svc.report
  FOR INSERT
  WITH CHECK (iam.active_mandate_matches(
    client_id,
    site_id,
    ARRAY['TIK01', 'ticket.create'],
    ARRAY['OP', 'TP', 'TK', 'FL', 'MK', 'KO']
  ));

DROP POLICY IF EXISTS svc_timeline_read_policy ON svc.timeline;
CREATE POLICY svc_timeline_read_policy ON svc.timeline
  FOR SELECT
  USING (iam.active_mandate_matches(client_id, site_id, ARRAY['TIK01', 'TIK05', 'ticket.list', 'ticket.read', 'ticket.create']));

DROP POLICY IF EXISTS svc_timeline_insert_policy ON svc.timeline;
CREATE POLICY svc_timeline_insert_policy ON svc.timeline
  FOR INSERT
  WITH CHECK (
    iam.active_mandate_matches(client_id, site_id, ARRAY['TIK01', 'TIK05', 'ticket.create'])
    AND actor::text = pg_catalog.current_setting('nr.mandate', true)
  );

DROP POLICY IF EXISTS svc_ticket_attachment_read_policy ON svc.ticket_attachment;
CREATE POLICY svc_ticket_attachment_read_policy ON svc.ticket_attachment
  FOR SELECT
  USING (iam.active_mandate_matches(client_id, site_id, ARRAY['INT01', 'file.read', 'TIK01', 'TIK05']));

DROP POLICY IF EXISTS svc_ticket_attachment_insert_policy ON svc.ticket_attachment;
CREATE POLICY svc_ticket_attachment_insert_policy ON svc.ticket_attachment
  FOR INSERT
  WITH CHECK (iam.active_mandate_matches(
    client_id,
    site_id,
    ARRAY['TIK01', 'ticket.create'],
    ARRAY['OP', 'TP', 'TK', 'FL', 'MK', 'KO']
  ));

DROP POLICY IF EXISTS docs_file_read_policy ON docs.file;
CREATE POLICY docs_file_read_policy ON docs.file
  FOR SELECT
  USING (
    iam.active_mandate_matches(client_id, site_id, ARRAY['INT01', 'file.read', 'file.upload', 'TIK01', 'TIK05'])
    AND (
      EXISTS (
        SELECT 1 FROM svc.ticket_attachment ta
        WHERE ta.file_id = docs.file.id
          AND ta.client_id = docs.file.client_id
          AND ta.site_id = docs.file.site_id
      )
      OR uploader::text = pg_catalog.current_setting('nr.person', true)
    )
  );

DROP POLICY IF EXISTS bridge_outbox_insert_policy ON bridge.outbox;
CREATE POLICY bridge_outbox_insert_policy ON bridge.outbox
  FOR INSERT
  WITH CHECK (iam.active_mandate_matches(client_id, site_id, NULL));

-- 9. Peran Runtime Aplikasi Terbatas Tanpa BYPASSRLS (IT01–IT02)
DO $role$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'nr_runtime') THEN
    CREATE ROLE nr_runtime LOGIN PASSWORD 'nr_runtime_dev_only' NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
  END IF;
END
$role$;

GRANT nr_runtime TO CURRENT_USER;

GRANT USAGE ON SCHEMA nr, iam, svc, docs, bridge, fin TO nr_runtime;
GRANT SELECT ON nr.site TO nr_runtime;
GRANT SELECT ON iam.mandate TO nr_runtime;
GRANT SELECT, INSERT ON iam.audit TO nr_runtime;
GRANT SELECT, INSERT, UPDATE ON iam.idempotency_key TO nr_runtime;
GRANT SELECT, INSERT ON svc.ticket TO nr_runtime;
GRANT SELECT, INSERT ON svc.report TO nr_runtime;
GRANT SELECT, INSERT ON svc.timeline TO nr_runtime;
GRANT SELECT, INSERT ON svc.ticket_attachment TO nr_runtime;
-- Kolom object_key sengaja TIDAK di-grant pada docs.file agar tidak pernah bocor lewat SELECT langsung
GRANT SELECT (id, client_id, site_id, logical_id, revision, sha256, mime, bytes, state, purpose, uploader, published_at, created_at) ON docs.file TO nr_runtime;
GRANT SELECT (id, title) ON docs.publication TO nr_runtime;
GRANT INSERT ON bridge.outbox TO nr_runtime;

REVOKE ALL ON ALL FUNCTIONS IN SCHEMA iam, docs FROM PUBLIC;
GRANT EXECUTE ON FUNCTION
  iam.can_read_file(uuid, uuid, uuid),
  iam.active_mandate_matches(uuid, uuid, text[], text[]),
  iam.auth_find_login(text),
  iam.auth_create_session(text, uuid, boolean, integer, text, text),
  iam.auth_resolve_session(text),
  iam.auth_get_mfa_secret_for_challenge(text, uuid),
  iam.auth_complete_mfa(text, uuid, text, boolean),
  iam.auth_logout_session(text),
  iam.auth_list_my_mandates(),
  iam.revoke_account_sessions(uuid, text, uuid),
  iam.withdraw_target_mandate(uuid, integer, text, uuid),
  docs.register_quarantine_file(uuid, uuid, text, text, text, text, bigint, uuid),
  docs.transition_file_verification(uuid, text),
  docs.open_authorized_evidence(uuid),
  fin.process(text, uuid, uuid, uuid, bigint)
TO nr_runtime;

COMMIT;
