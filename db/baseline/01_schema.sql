-- NR-DOC-008 / PostgreSQL 18. Jalankan dalam database baru memakai pemilik skema khusus.
BEGIN;
CREATE SCHEMA assets;
REVOKE ALL ON SCHEMA assets FROM PUBLIC;
CREATE SCHEMA bridge;
REVOKE ALL ON SCHEMA bridge FROM PUBLIC;
CREATE SCHEMA costs;
REVOKE ALL ON SCHEMA costs FROM PUBLIC;
CREATE SCHEMA docs;
REVOKE ALL ON SCHEMA docs FROM PUBLIC;
CREATE SCHEMA field;
REVOKE ALL ON SCHEMA field FROM PUBLIC;
CREATE SCHEMA fin;
REVOKE ALL ON SCHEMA fin FROM PUBLIC;
CREATE SCHEMA iam;
REVOKE ALL ON SCHEMA iam FROM PUBLIC;
CREATE SCHEMA nr;
REVOKE ALL ON SCHEMA nr FROM PUBLIC;
CREATE SCHEMA projects;
REVOKE ALL ON SCHEMA projects FROM PUBLIC;
CREATE SCHEMA svc;
REVOKE ALL ON SCHEMA svc FROM PUBLIC;

-- Cabang operasional Nata Raksa
CREATE TABLE nr.branch (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  code text NOT NULL UNIQUE,
  name text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
COMMENT ON TABLE nr.branch IS 'Cabang operasional Nata Raksa';

-- Pelanggan organisasi atau individu
CREATE TABLE nr.client (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  code text NOT NULL UNIQUE,
  name text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
COMMENT ON TABLE nr.client IS 'Pelanggan organisasi atau individu';

-- Outlet atau properti pelanggan
CREATE TABLE nr.site (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  branch_id uuid NOT NULL,
  code text NOT NULL,
  name text NOT NULL,
  address text,
  zone text,
  access_hours jsonb,
  timezone text NOT NULL,
  locale text NOT NULL DEFAULT 'id',
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  UNIQUE (client_id,id),
  FOREIGN KEY (branch_id) REFERENCES nr.branch(id),
  UNIQUE(client_id,code),
  UNIQUE(client_id,id,branch_id)
);
COMMENT ON TABLE nr.site IS 'Outlet atau properti pelanggan';
CREATE INDEX ON nr.site (branch_id);

-- Identitas manusia tunggal untuk konflik peran
CREATE TABLE iam.person (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  name text NOT NULL,
  contact_enc bytea,
  verified_at timestamptz,
  disabled_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
COMMENT ON TABLE iam.person IS 'Identitas manusia tunggal untuk konflik peran';

-- Akun aplikasi untuk Fortify
CREATE TABLE iam.login (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  person_id uuid NOT NULL,
  login_key text NOT NULL UNIQUE,
  password_hash text NOT NULL,
  mfa_enc bytea,
  recovery_enc bytea,
  session_epoch bigint NOT NULL DEFAULT 0,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (person_id) REFERENCES iam.person(id),
  UNIQUE(person_id)
);
COMMENT ON TABLE iam.login IS 'Akun aplikasi untuk Fortify';
CREATE INDEX ON iam.login (person_id);

-- Katalog peran tanpa izin otomatis
CREATE TABLE iam.role (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  code text NOT NULL UNIQUE,
  name text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
COMMENT ON TABLE iam.role IS 'Katalog peran tanpa izin otomatis';

-- Hak terpilih per orang, tindakan dan outlet
CREATE TABLE iam.mandate (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  branch_id uuid NOT NULL,
  person_id uuid NOT NULL,
  role_id uuid NOT NULL,
  action text NOT NULL,
  ceiling bigint CHECK(ceiling>=0),
  valid_from timestamptz NOT NULL,
  valid_to timestamptz NOT NULL,
  revoked_at timestamptz,
  issued_by uuid NOT NULL,
  parent_id uuid,
  evidence_ref text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (person_id) REFERENCES iam.person(id),
  FOREIGN KEY (role_id) REFERENCES iam.role(id),
  FOREIGN KEY (issued_by) REFERENCES iam.person(id),
  FOREIGN KEY(client_id,site_id,branch_id) REFERENCES nr.site(client_id,id,branch_id),
  CHECK(valid_to>valid_from AND issued_by<>person_id),
  FOREIGN KEY(client_id,site_id,parent_id) REFERENCES iam.mandate(client_id,site_id,id)
);
COMMENT ON TABLE iam.mandate IS 'Hak terpilih per orang, tindakan dan outlet';
CREATE INDEX ON iam.mandate (person_id);
CREATE INDEX ON iam.mandate (role_id);
CREATE INDEX ON iam.mandate (issued_by);

-- Daftar K01–K06 dan I01–I06 tanpa nilai bawaan
CREATE TABLE iam.parameter (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  code text UNIQUE NOT NULL,
  title text NOT NULL,
  fallback text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
COMMENT ON TABLE iam.parameter IS 'Daftar K01–K06 dan I01–I06 tanpa nilai bawaan';

-- Kontrak per klien
CREATE TABLE nr.contract (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  number text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  UNIQUE (client_id,id),
  UNIQUE(client_id,number)
);
COMMENT ON TABLE nr.contract IS 'Kontrak per klien';

-- Versi kontrak dan periode efektif
CREATE TABLE nr.terms (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  contract_id uuid NOT NULL,
  revision integer NOT NULL CHECK(revision>0),
  effective_from date NOT NULL,
  effective_to date,
  signed_ref text,
  tariff jsonb,
  sla jsonb,
  warranty jsonb,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  UNIQUE (client_id,id),
  FOREIGN KEY (client_id,contract_id) REFERENCES nr.contract(client_id,id),
  UNIQUE(contract_id,revision),
  CHECK(effective_to IS NULL OR effective_to>=effective_from),
  UNIQUE(client_id,contract_id,id)
);
COMMENT ON TABLE nr.terms IS 'Versi kontrak dan periode efektif';
CREATE INDEX ON nr.terms (client_id,contract_id);

-- Outlet dalam versi kontrak
CREATE TABLE nr.coverage (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  terms_id uuid NOT NULL,
  contract_id uuid NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,terms_id) REFERENCES nr.terms(client_id,id),
  FOREIGN KEY (client_id,contract_id) REFERENCES nr.contract(client_id,id),
  UNIQUE(site_id,terms_id),
  UNIQUE(client_id,site_id,contract_id,terms_id),
  FOREIGN KEY(client_id,contract_id,terms_id) REFERENCES nr.terms(client_id,contract_id,id)
);
COMMENT ON TABLE nr.coverage IS 'Outlet dalam versi kontrak';
CREATE INDEX ON nr.coverage (client_id,terms_id);
CREATE INDEX ON nr.coverage (client_id,contract_id);

-- Keputusan parameter per cakupan dengan riwayat
CREATE TABLE nr.setting (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  coverage_id uuid,
  parameter_id uuid NOT NULL,
  revision integer NOT NULL CHECK(revision>0),
  value_json jsonb NOT NULL,
  effective_from timestamptz NOT NULL,
  approved_by uuid NOT NULL,
  proof_ref text NOT NULL,
  withdrawn_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,coverage_id) REFERENCES nr.coverage(client_id,site_id,id),
  FOREIGN KEY (parameter_id) REFERENCES iam.parameter(id),
  FOREIGN KEY (client_id,site_id,approved_by) REFERENCES iam.mandate(client_id,site_id,id),
  UNIQUE NULLS NOT DISTINCT(site_id,coverage_id,parameter_id,revision),
  CHECK(value_json<>'null'::jsonb)
);
COMMENT ON TABLE nr.setting IS 'Keputusan parameter per cakupan dengan riwayat';
CREATE INDEX ON nr.setting (client_id,site_id,coverage_id);
CREATE INDEX ON nr.setting (parameter_id);
CREATE INDEX ON nr.setting (client_id,site_id,approved_by);

-- Pesanan insidental tanpa kontrak wajib
CREATE TABLE nr.service_order (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  number text NOT NULL,
  scope text NOT NULL,
  accepted_offer_ref text,
  payment_method text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  UNIQUE(site_id,number)
);
COMMENT ON TABLE nr.service_order IS 'Pesanan insidental tanpa kontrak wajib';

-- Metadata objek privat dan versi
CREATE TABLE docs.file (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  object_key text NOT NULL UNIQUE,
  logical_id uuid NOT NULL,
  revision int NOT NULL CHECK(revision>0),
  sha256 text NOT NULL CHECK(length(sha256)=64),
  mime text NOT NULL,
  bytes bigint NOT NULL CHECK(bytes>0),
  state text NOT NULL CHECK(state IN ('quarantine','verified','withdrawn')),
  uploader uuid NOT NULL,
  published_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (uploader) REFERENCES iam.person(id),
  UNIQUE(site_id,logical_id,revision)
);
COMMENT ON TABLE docs.file IS 'Metadata objek privat dan versi';
CREATE INDEX ON docs.file (uploader);

-- Register aset dan penggantian unit
CREATE TABLE assets.asset (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  code text NOT NULL,
  qr uuid UNIQUE NOT NULL DEFAULT gen_random_uuid(),
  kind text NOT NULL,
  area text,
  serial_no text,
  state text NOT NULL,
  replaces uuid,
  photo_id uuid,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,photo_id) REFERENCES docs.file(client_id,site_id,id),
  UNIQUE(site_id,code),
  FOREIGN KEY(client_id,site_id,replaces) REFERENCES assets.asset(client_id,site_id,id),
  CHECK(id<>replaces)
);
COMMENT ON TABLE assets.asset IS 'Register aset dan penggantian unit';
CREATE INDEX ON assets.asset (client_id,site_id,photo_id);

-- Audit teknis satu outlet
CREATE TABLE assets.survey (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  coverage_id uuid,
  surveyor uuid NOT NULL,
  surveyed_at timestamptz NOT NULL,
  state text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,coverage_id) REFERENCES nr.coverage(client_id,site_id,id),
  FOREIGN KEY (surveyor) REFERENCES iam.person(id)
);
COMMENT ON TABLE assets.survey IS 'Audit teknis satu outlet';
CREATE INDEX ON assets.survey (client_id,site_id,coverage_id);
CREATE INDEX ON assets.survey (surveyor);

-- Temuan, pengukuran dan QC awal
CREATE TABLE assets.finding (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  survey_id uuid NOT NULL,
  asset_id uuid,
  discipline text NOT NULL,
  point text NOT NULL,
  severity text NOT NULL CHECK(severity IN ('red','yellow','green')),
  reading numeric(18,5),
  unit text,
  photo_id uuid,
  remarks text,
  qc_by uuid,
  resolved_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,survey_id) REFERENCES assets.survey(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,asset_id) REFERENCES assets.asset(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,photo_id) REFERENCES docs.file(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,qc_by) REFERENCES iam.mandate(client_id,site_id,id)
);
COMMENT ON TABLE assets.finding IS 'Temuan, pengukuran dan QC awal';
CREATE INDEX ON assets.finding (client_id,site_id,survey_id);
CREATE INDEX ON assets.finding (client_id,site_id,asset_id);
CREATE INDEX ON assets.finding (client_id,site_id,photo_id);
CREATE INDEX ON assets.finding (client_id,site_id,qc_by);

-- BAST kondisi normal dan aktivasi efektif
CREATE TABLE assets.handover (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  coverage_id uuid NOT NULL,
  survey_id uuid NOT NULL,
  signed_by uuid NOT NULL,
  file_id uuid NOT NULL,
  effective_date date NOT NULL,
  withdrawn_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,coverage_id) REFERENCES nr.coverage(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,survey_id) REFERENCES assets.survey(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,signed_by) REFERENCES iam.mandate(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,file_id) REFERENCES docs.file(client_id,site_id,id)
);
COMMENT ON TABLE assets.handover IS 'BAST kondisi normal dan aktivasi efektif';
CREATE INDEX ON assets.handover (client_id,site_id,coverage_id);
CREATE INDEX ON assets.handover (client_id,site_id,survey_id);
CREATE INDEX ON assets.handover (client_id,site_id,signed_by);
CREATE INDEX ON assets.handover (client_id,site_id,file_id);

-- Jadwal berkala per unit
CREATE TABLE assets.schedule (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  asset_id uuid NOT NULL,
  coverage_id uuid NOT NULL,
  planned_at timestamptz NOT NULL,
  frequency text NOT NULL,
  state text NOT NULL,
  checklist jsonb,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,asset_id) REFERENCES assets.asset(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,coverage_id) REFERENCES nr.coverage(client_id,site_id,id),
  UNIQUE(asset_id,planned_at)
);
COMMENT ON TABLE assets.schedule IS 'Jadwal berkala per unit';
CREATE INDEX ON assets.schedule (client_id,site_id,asset_id);
CREATE INDEX ON assets.schedule (client_id,site_id,coverage_id);

-- Pesan asli yang belum tentu terpetakan
CREATE TABLE bridge.inbox (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  business_no text NOT NULL,
  message_id text NOT NULL,
  sent_at timestamptz NOT NULL,
  payload_enc bytea NOT NULL,
  verified_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  UNIQUE(business_no,message_id)
);
COMMENT ON TABLE bridge.inbox IS 'Pesan asli yang belum tentu terpetakan';

-- Status penyampaian terpisah dari isi
CREATE TABLE bridge.message_event (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  business_no text NOT NULL,
  message_id text NOT NULL,
  event_key text NOT NULL,
  state text NOT NULL,
  event_at timestamptz NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  UNIQUE(business_no,message_id,event_key)
);
COMMENT ON TABLE bridge.message_event IS 'Status penyampaian terpisah dari isi';

-- Masalah pelanggan dan waktu laporan pertama
CREATE TABLE svc.ticket (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  number text NOT NULL,
  coverage_id uuid,
  order_id uuid,
  asset_id uuid,
  first_report_at timestamptz NOT NULL,
  symptom text NOT NULL,
  impact text,
  priority text CHECK(priority IN ('P1','P2','P3')),
  state text NOT NULL,
  revision int NOT NULL DEFAULT 1 CHECK(revision>0),
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,coverage_id) REFERENCES nr.coverage(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,order_id) REFERENCES nr.service_order(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,asset_id) REFERENCES assets.asset(client_id,site_id,id),
  UNIQUE(site_id,number),
  CHECK(num_nonnulls(coverage_id,order_id)<=1)
);
COMMENT ON TABLE svc.ticket IS 'Masalah pelanggan dan waktu laporan pertama';
CREATE INDEX ON svc.ticket (client_id,site_id,coverage_id);
CREATE INDEX ON svc.ticket (client_id,site_id,order_id);
CREATE INDEX ON svc.ticket (client_id,site_id,asset_id);

-- Sumber keluhan, termasuk yang digabung
CREATE TABLE svc.report (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  ticket_id uuid NOT NULL,
  inbox_id uuid,
  channel text NOT NULL,
  source_key text NOT NULL,
  reported_at timestamptz NOT NULL,
  reporter uuid,
  proof_id uuid,
  body text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,ticket_id) REFERENCES svc.ticket(client_id,site_id,id),
  FOREIGN KEY (inbox_id) REFERENCES bridge.inbox(id),
  FOREIGN KEY (reporter) REFERENCES iam.person(id),
  FOREIGN KEY (client_id,site_id,proof_id) REFERENCES docs.file(client_id,site_id,id),
  UNIQUE(inbox_id),
  UNIQUE(site_id,channel,source_key)
);
COMMENT ON TABLE svc.report IS 'Sumber keluhan, termasuk yang digabung';
CREATE INDEX ON svc.report (client_id,site_id,ticket_id);
CREATE INDEX ON svc.report (inbox_id);
CREATE INDEX ON svc.report (reporter);
CREATE INDEX ON svc.report (client_id,site_id,proof_id);

-- Riwayat status, respons, tiba, pulih dan selesai
CREATE TABLE svc.timeline (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  ticket_id uuid NOT NULL,
  event text NOT NULL,
  occurred_at timestamptz NOT NULL,
  actor uuid NOT NULL,
  reason text,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,ticket_id) REFERENCES svc.ticket(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,actor) REFERENCES iam.mandate(client_id,site_id,id)
);
COMMENT ON TABLE svc.timeline IS 'Riwayat status, respons, tiba, pulih dan selesai';
CREATE INDEX ON svc.timeline (client_id,site_id,ticket_id);
CREATE INDEX ON svc.timeline (client_id,site_id,actor);

-- Jeda SLA per penghitung
CREATE TABLE svc.pause (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  ticket_id uuid NOT NULL,
  clock_type text NOT NULL,
  started_at timestamptz NOT NULL,
  ended_at timestamptz,
  reason text NOT NULL,
  proof_id uuid NOT NULL,
  approved_by uuid,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,ticket_id) REFERENCES svc.ticket(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,proof_id) REFERENCES docs.file(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,approved_by) REFERENCES iam.mandate(client_id,site_id,id),
  CHECK(ended_at>started_at)
);
COMMENT ON TABLE svc.pause IS 'Jeda SLA per penghitung';
CREATE INDEX ON svc.pause (client_id,site_id,ticket_id);
CREATE INDEX ON svc.pause (client_id,site_id,proof_id);
CREATE INDEX ON svc.pause (client_id,site_id,approved_by);

-- Proyek dan acuan anggaran awal
CREATE TABLE projects.project (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  ticket_id uuid,
  name text NOT NULL,
  lead_id uuid NOT NULL,
  baseline bigint NOT NULL CHECK(baseline>=0),
  scope text NOT NULL,
  state text NOT NULL,
  reference_id uuid,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,ticket_id) REFERENCES svc.ticket(client_id,site_id,id),
  FOREIGN KEY (lead_id) REFERENCES iam.person(id),
  FOREIGN KEY (client_id,site_id,reference_id) REFERENCES docs.file(client_id,site_id,id)
);
COMMENT ON TABLE projects.project IS 'Proyek dan acuan anggaran awal';
CREATE INDEX ON projects.project (client_id,site_id,ticket_id);
CREATE INDEX ON projects.project (lead_id);
CREATE INDEX ON projects.project (client_id,site_id,reference_id);

-- Laporan dan publikasi terverifikasi
CREATE TABLE projects.progress (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  project_id uuid NOT NULL,
  log_date date NOT NULL,
  revision int NOT NULL,
  author_id uuid NOT NULL,
  details text NOT NULL,
  photo_id uuid,
  verified_by uuid,
  published_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,project_id) REFERENCES projects.project(client_id,site_id,id),
  FOREIGN KEY (author_id) REFERENCES iam.person(id),
  FOREIGN KEY (client_id,site_id,photo_id) REFERENCES docs.file(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,verified_by) REFERENCES iam.mandate(client_id,site_id,id),
  UNIQUE(project_id,log_date,revision),
  CHECK(published_at IS NULL OR verified_by IS NOT NULL)
);
COMMENT ON TABLE projects.progress IS 'Laporan dan publikasi terverifikasi';
CREATE INDEX ON projects.progress (client_id,site_id,project_id);
CREATE INDEX ON projects.progress (author_id);
CREATE INDEX ON projects.progress (client_id,site_id,photo_id);
CREATE INDEX ON projects.progress (client_id,site_id,verified_by);

-- Lingkup perintah kerja dengan kontrol versi
CREATE TABLE field.wo (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  number text NOT NULL,
  coverage_id uuid,
  ticket_id uuid,
  schedule_id uuid,
  project_id uuid,
  finding_id uuid,
  scope text NOT NULL,
  criteria text NOT NULL,
  state text NOT NULL,
  revision int NOT NULL DEFAULT 1 CHECK(revision>0),
  access_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,coverage_id) REFERENCES nr.coverage(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,ticket_id) REFERENCES svc.ticket(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,schedule_id) REFERENCES assets.schedule(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,project_id) REFERENCES projects.project(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,finding_id) REFERENCES assets.finding(client_id,site_id,id),
  UNIQUE(site_id,number),
  CHECK(num_nonnulls(ticket_id,schedule_id,project_id,finding_id)>=1)
);
COMMENT ON TABLE field.wo IS 'Lingkup perintah kerja dengan kontrol versi';
CREATE INDEX ON field.wo (client_id,site_id,coverage_id);
CREATE INDEX ON field.wo (client_id,site_id,ticket_id);
CREATE INDEX ON field.wo (client_id,site_id,schedule_id);
CREATE INDEX ON field.wo (client_id,site_id,project_id);
CREATE INDEX ON field.wo (client_id,site_id,finding_id);

-- Tawaran dan penugasan teknisi
CREATE TABLE field.assignment (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wo_id uuid NOT NULL,
  person_id uuid NOT NULL,
  slot text NOT NULL,
  leader boolean NOT NULL DEFAULT false,
  state text NOT NULL,
  fee bigint CHECK(fee>=0),
  expires_at timestamptz,
  revoked_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  FOREIGN KEY (person_id) REFERENCES iam.person(id),
  UNIQUE(client_id,site_id,wo_id,id)
);
COMMENT ON TABLE field.assignment IS 'Tawaran dan penugasan teknisi';
CREATE INDEX ON field.assignment (client_id,site_id,wo_id);
CREATE INDEX ON field.assignment (person_id);

-- Kunjungan dan catatan luring tersinkron
CREATE TABLE field.visit (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wo_id uuid NOT NULL,
  assignment_id uuid NOT NULL,
  device_op uuid NOT NULL,
  base_revision int NOT NULL,
  arrived_at timestamptz NOT NULL,
  departed_at timestamptz,
  worklog text NOT NULL,
  checks jsonb,
  location_notice_at timestamptz,
  location jsonb,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,assignment_id) REFERENCES field.assignment(client_id,site_id,id),
  UNIQUE(assignment_id,device_op),
  FOREIGN KEY(client_id,site_id,wo_id,assignment_id) REFERENCES field.assignment(client_id,site_id,wo_id,id),
  CHECK(departed_at>=arrived_at),
  CHECK(location IS NULL OR location_notice_at IS NOT NULL)
);
COMMENT ON TABLE field.visit IS 'Kunjungan dan catatan luring tersinkron';
CREATE INDEX ON field.visit (client_id,site_id,wo_id);
CREATE INDEX ON field.visit (client_id,site_id,assignment_id);

-- Bukti sebelum dan sesudah kunjungan
CREATE TABLE field.evidence (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  visit_id uuid NOT NULL,
  file_id uuid NOT NULL,
  kind text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,visit_id) REFERENCES field.visit(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,file_id) REFERENCES docs.file(client_id,site_id,id),
  UNIQUE(visit_id,file_id)
);
COMMENT ON TABLE field.evidence IS 'Bukti sebelum dan sesudah kunjungan';
CREATE INDEX ON field.evidence (client_id,site_id,visit_id);
CREATE INDEX ON field.evidence (client_id,site_id,file_id);

-- Riwayat verifikasi dan koreksi
CREATE TABLE field.qc (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wo_id uuid NOT NULL,
  wo_revision int NOT NULL,
  reviewer uuid NOT NULL,
  passed boolean NOT NULL,
  reason text NOT NULL,
  proof_id uuid NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,reviewer) REFERENCES iam.mandate(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,proof_id) REFERENCES docs.file(client_id,site_id,id),
  UNIQUE(client_id,site_id,wo_id,id)
);
COMMENT ON TABLE field.qc IS 'Riwayat verifikasi dan koreksi';
CREATE INDEX ON field.qc (client_id,site_id,wo_id);
CREATE INDEX ON field.qc (client_id,site_id,reviewer);
CREATE INDEX ON field.qc (client_id,site_id,proof_id);

-- Penerimaan atau penolakan setelah QC
CREATE TABLE field.acceptance (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wo_id uuid NOT NULL,
  qc_id uuid NOT NULL,
  receiver uuid NOT NULL,
  accepted boolean NOT NULL,
  proof_id uuid NOT NULL,
  reason text,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,qc_id) REFERENCES field.qc(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,receiver) REFERENCES iam.mandate(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,proof_id) REFERENCES docs.file(client_id,site_id,id),
  FOREIGN KEY(client_id,site_id,wo_id,qc_id) REFERENCES field.qc(client_id,site_id,wo_id,id),
  UNIQUE(qc_id)
);
COMMENT ON TABLE field.acceptance IS 'Penerimaan atau penolakan setelah QC';
CREATE INDEX ON field.acceptance (client_id,site_id,wo_id);
CREATE INDEX ON field.acceptance (client_id,site_id,qc_id);
CREATE INDEX ON field.acceptance (client_id,site_id,receiver);
CREATE INDEX ON field.acceptance (client_id,site_id,proof_id);

-- Garansi pada titik kerja
CREATE TABLE svc.warranty (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wo_id uuid NOT NULL,
  asset_id uuid NOT NULL,
  point text NOT NULL,
  starts_on date NOT NULL,
  ends_on date NOT NULL,
  scope text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,asset_id) REFERENCES assets.asset(client_id,site_id,id),
  CHECK(ends_on>=starts_on)
);
COMMENT ON TABLE svc.warranty IS 'Garansi pada titik kerja';
CREATE INDEX ON svc.warranty (client_id,site_id,wo_id);
CREATE INDEX ON svc.warranty (client_id,site_id,asset_id);

-- Konflik luring yang memerlukan peninjauan
CREATE TABLE field.sync_review (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wo_id uuid NOT NULL,
  author uuid NOT NULL,
  device_op uuid NOT NULL,
  base_revision int NOT NULL,
  proposed jsonb NOT NULL,
  state text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  FOREIGN KEY (author) REFERENCES iam.person(id),
  UNIQUE(author,device_op)
);
COMMENT ON TABLE field.sync_review IS 'Konflik luring yang memerlukan peninjauan';
CREATE INDEX ON field.sync_review (client_id,site_id,wo_id);
CREATE INDEX ON field.sync_review (author);

-- RAB berversi per WO
CREATE TABLE costs.quote (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wo_id uuid NOT NULL,
  revision int NOT NULL CHECK(revision>0),
  amount bigint NOT NULL CHECK(amount>0),
  basis bigint NOT NULL CHECK(basis>=0),
  fee bigint NOT NULL CHECK(fee>=0),
  state text NOT NULL,
  decision_ref text,
  beneficiary uuid,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  FOREIGN KEY (beneficiary) REFERENCES iam.person(id),
  UNIQUE(wo_id,revision),
  UNIQUE(client_id,site_id,wo_id,id)
);
COMMENT ON TABLE costs.quote IS 'RAB berversi per WO';
CREATE INDEX ON costs.quote (client_id,site_id,wo_id);
CREATE INDEX ON costs.quote (beneficiary);

-- Rincian volume dan harga klien
CREATE TABLE costs.line (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  quote_id uuid NOT NULL,
  label text NOT NULL,
  qty numeric(18,4) NOT NULL CHECK(qty>0),
  unit text NOT NULL,
  unit_price numeric(18,4) NOT NULL CHECK(unit_price>=0),
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,quote_id) REFERENCES costs.quote(client_id,site_id,id)
);
COMMENT ON TABLE costs.line IS 'Rincian volume dan harga klien';
CREATE INDEX ON costs.line (client_id,site_id,quote_id);

-- Rencana biaya internal terbatas
CREATE TABLE costs.rap (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  quote_id uuid NOT NULL,
  description text NOT NULL,
  amount bigint NOT NULL CHECK(amount>=0),
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,quote_id) REFERENCES costs.quote(client_id,site_id,id)
);
COMMENT ON TABLE costs.rap IS 'Rencana biaya internal terbatas';
CREATE INDEX ON costs.rap (client_id,site_id,quote_id);

-- Bukti keputusan per versi dan jalur
CREATE TABLE costs.approval (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  quote_id uuid NOT NULL,
  mandate_id uuid NOT NULL,
  kind text NOT NULL,
  amount bigint NOT NULL,
  approved boolean NOT NULL,
  proof_id uuid NOT NULL,
  channel text NOT NULL,
  decided_at timestamptz NOT NULL,
  withdrawn_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,quote_id) REFERENCES costs.quote(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,mandate_id) REFERENCES iam.mandate(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,proof_id) REFERENCES docs.file(client_id,site_id,id)
);
COMMENT ON TABLE costs.approval IS 'Bukti keputusan per versi dan jalur';
CREATE INDEX ON costs.approval (client_id,site_id,quote_id);
CREATE INDEX ON costs.approval (client_id,site_id,mandate_id);
CREATE INDEX ON costs.approval (client_id,site_id,proof_id);

-- Pembelian lapangan dan sumber dana
CREATE TABLE costs.purchase (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wo_id uuid NOT NULL,
  buyer_id uuid NOT NULL,
  amount bigint NOT NULL CHECK(amount>0),
  authorization_id uuid,
  fund_source text NOT NULL,
  receipt_id uuid,
  state text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  FOREIGN KEY (buyer_id) REFERENCES iam.person(id),
  FOREIGN KEY (client_id,site_id,authorization_id) REFERENCES iam.mandate(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,receipt_id) REFERENCES docs.file(client_id,site_id,id)
);
COMMENT ON TABLE costs.purchase IS 'Pembelian lapangan dan sumber dana';
CREATE INDEX ON costs.purchase (client_id,site_id,wo_id);
CREATE INDEX ON costs.purchase (buyer_id);
CREATE INDEX ON costs.purchase (client_id,site_id,authorization_id);
CREATE INDEX ON costs.purchase (client_id,site_id,receipt_id);

-- Stok dan alokasi material per lokasi
CREATE TABLE costs.stock_move (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wo_id uuid,
  purchase_id uuid,
  sku text NOT NULL,
  unit text NOT NULL,
  qty numeric(18,4) NOT NULL CHECK(qty<>0),
  movement text NOT NULL,
  recipient uuid,
  occurred_at timestamptz NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,purchase_id) REFERENCES costs.purchase(client_id,site_id,id),
  FOREIGN KEY (recipient) REFERENCES iam.person(id)
);
COMMENT ON TABLE costs.stock_move IS 'Stok dan alokasi material per lokasi';
CREATE INDEX ON costs.stock_move (client_id,site_id,wo_id);
CREATE INDEX ON costs.stock_move (client_id,site_id,purchase_id);
CREATE INDEX ON costs.stock_move (recipient);

-- Akun deposit per kontrak
CREATE TABLE fin.wallet (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  contract_id uuid NOT NULL,
  site_id uuid,
  currency text NOT NULL DEFAULT 'IDR' CHECK(currency='IDR'),
  closed_through date,
  active boolean NOT NULL DEFAULT true,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  UNIQUE (client_id,id),
  FOREIGN KEY (client_id,contract_id) REFERENCES nr.contract(client_id,id),
  FOREIGN KEY(client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE NULLS NOT DISTINCT(contract_id,site_id),
  UNIQUE(client_id,contract_id,id)
);
COMMENT ON TABLE fin.wallet IS 'Akun deposit per kontrak';
CREATE INDEX ON fin.wallet (client_id,contract_id);

-- Keikutsertaan outlet pada akun kontrak
CREATE TABLE fin.wallet_site (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  contract_id uuid NOT NULL,
  terms_id uuid NOT NULL,
  wallet_id uuid NOT NULL,
  k05_ref text NOT NULL CHECK(trim(k05_ref)<>''),
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,contract_id) REFERENCES nr.contract(client_id,id),
  FOREIGN KEY (client_id,terms_id) REFERENCES nr.terms(client_id,id),
  FOREIGN KEY (client_id,wallet_id) REFERENCES fin.wallet(client_id,id),
  FOREIGN KEY(client_id,contract_id,wallet_id) REFERENCES fin.wallet(client_id,contract_id,id),
  FOREIGN KEY(client_id,site_id,contract_id,terms_id) REFERENCES nr.coverage(client_id,site_id,contract_id,terms_id),
  UNIQUE(site_id,contract_id),
  UNIQUE(client_id,site_id,wallet_id)
);
COMMENT ON TABLE fin.wallet_site IS 'Keikutsertaan outlet pada akun kontrak';
CREATE INDEX ON fin.wallet_site (client_id,contract_id);
CREATE INDEX ON fin.wallet_site (client_id,terms_id);
CREATE INDEX ON fin.wallet_site (client_id,wallet_id);

-- Penugasan mandat pada rekening deposit
CREATE TABLE fin.authority (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wallet_id uuid NOT NULL,
  mandate_id uuid NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,wallet_id) REFERENCES fin.wallet(client_id,id),
  FOREIGN KEY (client_id,site_id,mandate_id) REFERENCES iam.mandate(client_id,site_id,id),
  UNIQUE(mandate_id,wallet_id),
  FOREIGN KEY(client_id,site_id,wallet_id) REFERENCES fin.wallet_site(client_id,site_id,wallet_id)
);
COMMENT ON TABLE fin.authority IS 'Penugasan mandat pada rekening deposit';
CREATE INDEX ON fin.authority (client_id,wallet_id);
CREATE INDEX ON fin.authority (client_id,site_id,mandate_id);

-- Satu hak tagih per sumber biaya
CREATE TABLE fin.obligation (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wo_id uuid NOT NULL,
  source_key text NOT NULL,
  method text NOT NULL CHECK(method IN ('deposit','invoice')),
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  UNIQUE(client_id,source_key),
  UNIQUE(wo_id),
  UNIQUE(client_id,site_id,wo_id,id,method)
);
COMMENT ON TABLE fin.obligation IS 'Satu hak tagih per sumber biaya';
CREATE INDEX ON fin.obligation (client_id,site_id,wo_id);

-- Dana terikat per versi biaya
CREATE TABLE fin.hold (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wallet_id uuid NOT NULL,
  wo_id uuid NOT NULL,
  quote_id uuid NOT NULL,
  obligation_id uuid NOT NULL,
  method text NOT NULL DEFAULT 'deposit' CHECK(method='deposit'),
  amount bigint NOT NULL CHECK(amount>0),
  actor uuid NOT NULL,
  released_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,wallet_id) REFERENCES fin.wallet(client_id,id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,quote_id) REFERENCES costs.quote(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,obligation_id) REFERENCES fin.obligation(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,actor) REFERENCES iam.mandate(client_id,site_id,id),
  UNIQUE(quote_id),
  UNIQUE(client_id,site_id,wallet_id,id),
  FOREIGN KEY(client_id,site_id,wallet_id) REFERENCES fin.wallet_site(client_id,site_id,wallet_id),
  FOREIGN KEY(client_id,site_id,wo_id,quote_id) REFERENCES costs.quote(client_id,site_id,wo_id,id),
  FOREIGN KEY(client_id,site_id,wo_id,obligation_id,method) REFERENCES fin.obligation(client_id,site_id,wo_id,id,method)
);
COMMENT ON TABLE fin.hold IS 'Dana terikat per versi biaya';
CREATE INDEX ON fin.hold (client_id,wallet_id);
CREATE INDEX ON fin.hold (client_id,site_id,wo_id);
CREATE INDEX ON fin.hold (client_id,site_id,quote_id);
CREATE INDEX ON fin.hold (client_id,site_id,obligation_id);
CREATE INDEX ON fin.hold (client_id,site_id,actor);

-- Nota diverifikasi untuk RAB terkait
CREATE TABLE fin.receipt (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  quote_id uuid NOT NULL,
  proof_id uuid NOT NULL,
  amount bigint NOT NULL CHECK(amount>0),
  verified_by uuid NOT NULL,
  verified_at timestamptz NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,quote_id) REFERENCES costs.quote(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,proof_id) REFERENCES docs.file(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,verified_by) REFERENCES iam.mandate(client_id,site_id,id),
  UNIQUE(quote_id),
  UNIQUE(proof_id)
);
COMMENT ON TABLE fin.receipt IS 'Nota diverifikasi untuk RAB terkait';
CREATE INDEX ON fin.receipt (client_id,site_id,quote_id);
CREATE INDEX ON fin.receipt (client_id,site_id,proof_id);
CREATE INDEX ON fin.receipt (client_id,site_id,verified_by);

-- Mutasi deposit bertanda dan pembalik
CREATE TABLE fin.entry (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wallet_id uuid NOT NULL,
  kind text NOT NULL,
  amount bigint NOT NULL,
  hold_id uuid,
  proof_id uuid NOT NULL,
  actor uuid NOT NULL,
  ref text NOT NULL,
  reversal_of uuid,
  posted_on date NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,wallet_id) REFERENCES fin.wallet(client_id,id),
  FOREIGN KEY (client_id,site_id,hold_id) REFERENCES fin.hold(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,proof_id) REFERENCES docs.file(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,actor) REFERENCES iam.mandate(client_id,site_id,id),
  UNIQUE(wallet_id,ref),
  UNIQUE(hold_id),
  UNIQUE(reversal_of),
  UNIQUE(client_id,site_id,wallet_id,id),
  FOREIGN KEY(client_id,site_id,wallet_id,hold_id) REFERENCES fin.hold(client_id,site_id,wallet_id,id),
  FOREIGN KEY(client_id,site_id,wallet_id,reversal_of) REFERENCES fin.entry(client_id,site_id,wallet_id,id),
  CHECK((kind='credit' AND amount>0 AND hold_id IS NULL AND reversal_of IS NULL) OR (kind='debit' AND amount<0 AND hold_id IS NOT NULL AND reversal_of IS NULL) OR (kind='reversal' AND reversal_of IS NOT NULL AND hold_id IS NULL AND amount<>0 AND reversal_of<>id))
);
COMMENT ON TABLE fin.entry IS 'Mutasi deposit bertanda dan pembalik';
CREATE INDEX ON fin.entry (client_id,wallet_id);
CREATE INDEX ON fin.entry (client_id,site_id,hold_id);
CREATE INDEX ON fin.entry (client_id,site_id,proof_id);
CREATE INDEX ON fin.entry (client_id,site_id,actor);

-- Kunci permintaan dan bukti hasil
CREATE TABLE fin.request (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  op text NOT NULL,
  request_id uuid NOT NULL,
  wallet_id uuid NOT NULL,
  quote_id uuid NOT NULL,
  amount bigint NOT NULL,
  actor uuid NOT NULL,
  result_id uuid NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,wallet_id) REFERENCES fin.wallet(client_id,id),
  FOREIGN KEY (client_id,site_id,quote_id) REFERENCES costs.quote(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,actor) REFERENCES iam.mandate(client_id,site_id,id),
  UNIQUE(client_id,op,request_id)
);
COMMENT ON TABLE fin.request IS 'Kunci permintaan dan bukti hasil';
CREATE INDEX ON fin.request (client_id,wallet_id);
CREATE INDEX ON fin.request (client_id,site_id,quote_id);
CREATE INDEX ON fin.request (client_id,site_id,actor);

-- Tagihan klien per periode
CREATE TABLE fin.invoice (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  number text NOT NULL,
  coverage_id uuid,
  kind text NOT NULL,
  period_from date NOT NULL,
  period_to date NOT NULL,
  due_on date NOT NULL,
  total bigint NOT NULL CHECK(total>=0),
  state text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,coverage_id) REFERENCES nr.coverage(client_id,site_id,id),
  UNIQUE(client_id,number),
  CHECK(period_to>=period_from)
);
COMMENT ON TABLE fin.invoice IS 'Tagihan klien per periode';
CREATE INDEX ON fin.invoice (client_id,site_id,coverage_id);

-- Rincian tagihan, tanpa debit ganda
CREATE TABLE fin.invoice_line (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  invoice_id uuid NOT NULL,
  obligation_id uuid,
  wo_id uuid,
  method text NOT NULL DEFAULT 'invoice' CHECK(method='invoice'),
  source_key text NOT NULL,
  amount bigint NOT NULL CHECK(amount>0),
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,invoice_id) REFERENCES fin.invoice(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,obligation_id) REFERENCES fin.obligation(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  UNIQUE(obligation_id),
  UNIQUE(client_id,source_key),
  CHECK((wo_id IS NULL)=(obligation_id IS NULL)),
  FOREIGN KEY(client_id,site_id,wo_id,obligation_id,method) REFERENCES fin.obligation(client_id,site_id,wo_id,id,method)
);
COMMENT ON TABLE fin.invoice_line IS 'Rincian tagihan, tanpa debit ganda';
CREATE INDEX ON fin.invoice_line (client_id,site_id,invoice_id);
CREATE INDEX ON fin.invoice_line (client_id,site_id,obligation_id);
CREATE INDEX ON fin.invoice_line (client_id,site_id,wo_id);

-- Rekening kas, bank atau kas kecil internal
CREATE TABLE fin.cashbook (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  branch_id uuid NOT NULL,
  name text NOT NULL,
  kind text NOT NULL,
  closed_through date,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (branch_id) REFERENCES nr.branch(id),
  UNIQUE(branch_id,name)
);
COMMENT ON TABLE fin.cashbook IS 'Rekening kas, bank atau kas kecil internal';
CREATE INDEX ON fin.cashbook (branch_id);

-- Kasbon terkait pekerjaan
CREATE TABLE fin.advance (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  wo_id uuid NOT NULL,
  cashbook_id uuid NOT NULL,
  payee uuid NOT NULL,
  amount bigint NOT NULL CHECK(amount>0),
  due_on date NOT NULL,
  proof_id uuid NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  FOREIGN KEY (cashbook_id) REFERENCES fin.cashbook(id),
  FOREIGN KEY (payee) REFERENCES iam.person(id),
  FOREIGN KEY (client_id,site_id,proof_id) REFERENCES docs.file(client_id,site_id,id)
);
COMMENT ON TABLE fin.advance IS 'Kasbon terkait pekerjaan';
CREATE INDEX ON fin.advance (client_id,site_id,wo_id);
CREATE INDEX ON fin.advance (cashbook_id);
CREATE INDEX ON fin.advance (payee);
CREATE INDEX ON fin.advance (client_id,site_id,proof_id);

-- Arus kas, pertanggungjawaban dan transfer
CREATE TABLE fin.cash_event (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  cashbook_id uuid NOT NULL,
  wo_id uuid,
  invoice_id uuid,
  advance_id uuid,
  project_id uuid,
  kind text NOT NULL,
  amount bigint NOT NULL CHECK(amount<>0),
  transfer_ref uuid,
  proof_id uuid,
  exception_reason text,
  authorized_by uuid NOT NULL,
  booked_on date NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (cashbook_id) REFERENCES fin.cashbook(id),
  FOREIGN KEY (client_id,site_id,wo_id) REFERENCES field.wo(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,invoice_id) REFERENCES fin.invoice(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,advance_id) REFERENCES fin.advance(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,project_id) REFERENCES projects.project(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,proof_id) REFERENCES docs.file(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,authorized_by) REFERENCES iam.mandate(client_id,site_id,id),
  CHECK(proof_id IS NOT NULL OR exception_reason IS NOT NULL)
);
COMMENT ON TABLE fin.cash_event IS 'Arus kas, pertanggungjawaban dan transfer';
CREATE INDEX ON fin.cash_event (cashbook_id);
CREATE INDEX ON fin.cash_event (client_id,site_id,wo_id);
CREATE INDEX ON fin.cash_event (client_id,site_id,invoice_id);
CREATE INDEX ON fin.cash_event (client_id,site_id,advance_id);
CREATE INDEX ON fin.cash_event (client_id,site_id,project_id);
CREATE INDEX ON fin.cash_event (client_id,site_id,proof_id);
CREATE INDEX ON fin.cash_event (client_id,site_id,authorized_by);

-- Kewajiban pembayaran vendor
CREATE TABLE fin.payable (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  purchase_id uuid NOT NULL,
  vendor_ref text NOT NULL,
  due_on date NOT NULL,
  amount bigint NOT NULL CHECK(amount>0),
  state text NOT NULL,
  paid_event uuid,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,purchase_id) REFERENCES costs.purchase(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,paid_event) REFERENCES fin.cash_event(client_id,site_id,id)
);
COMMENT ON TABLE fin.payable IS 'Kewajiban pembayaran vendor';
CREATE INDEX ON fin.payable (client_id,site_id,purchase_id);
CREATE INDEX ON fin.payable (client_id,site_id,paid_event);

-- Rekonsiliasi dan penutupan periode
CREATE TABLE fin.reconciliation (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  cashbook_id uuid,
  wallet_id uuid,
  through_date date NOT NULL,
  book bigint NOT NULL,
  observed bigint NOT NULL,
  reviewer uuid NOT NULL,
  note text,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (cashbook_id) REFERENCES fin.cashbook(id),
  FOREIGN KEY (client_id,wallet_id) REFERENCES fin.wallet(client_id,id),
  FOREIGN KEY (client_id,site_id,reviewer) REFERENCES iam.mandate(client_id,site_id,id),
  CHECK(num_nonnulls(cashbook_id,wallet_id)=1)
);
COMMENT ON TABLE fin.reconciliation IS 'Rekonsiliasi dan penutupan periode';
CREATE INDEX ON fin.reconciliation (cashbook_id);
CREATE INDEX ON fin.reconciliation (client_id,wallet_id);
CREATE INDEX ON fin.reconciliation (client_id,site_id,reviewer);

-- Versi dokumen terbit dan sumber
CREATE TABLE docs.issue (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  file_id uuid NOT NULL,
  kind text NOT NULL,
  number text NOT NULL,
  version int NOT NULL,
  issuer uuid NOT NULL,
  sources jsonb NOT NULL,
  published_at timestamptz,
  revoked_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,file_id) REFERENCES docs.file(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,issuer) REFERENCES iam.mandate(client_id,site_id,id),
  UNIQUE(site_id,kind,number,version)
);
COMMENT ON TABLE docs.issue IS 'Versi dokumen terbit dan sumber';
CREATE INDEX ON docs.issue (client_id,site_id,file_id);
CREATE INDEX ON docs.issue (client_id,site_id,issuer);

-- Proyeksi berkas outlet terverifikasi
CREATE TABLE docs.publication (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  file_id uuid NOT NULL,
  title text NOT NULL,
  published_by uuid NOT NULL,
  withdrawn_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,file_id) REFERENCES docs.file(client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,published_by) REFERENCES iam.mandate(client_id,site_id,id),
  UNIQUE(file_id)
);
COMMENT ON TABLE docs.publication IS 'Proyeksi berkas outlet terverifikasi';
CREATE INDEX ON docs.publication (client_id,site_id,file_id);
CREATE INDEX ON docs.publication (client_id,site_id,published_by);

-- Pekerjaan pengiriman setelah commit
CREATE TABLE bridge.outbox (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  event_key text NOT NULL,
  kind text NOT NULL,
  payload jsonb NOT NULL,
  next_at timestamptz DEFAULT now(),
  attempts int NOT NULL DEFAULT 0,
  state text NOT NULL DEFAULT 'pending',
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  UNIQUE(client_id,event_key)
);
COMMENT ON TABLE bridge.outbox IS 'Pekerjaan pengiriman setelah commit';

-- Riwayat percobaan pengiriman
CREATE TABLE bridge.attempt (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  outbox_id uuid NOT NULL,
  attempt int NOT NULL,
  status text NOT NULL,
  external_ref text,
  error_code text,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,outbox_id) REFERENCES bridge.outbox(client_id,site_id,id),
  UNIQUE(outbox_id,attempt)
);
COMMENT ON TABLE bridge.attempt IS 'Riwayat percobaan pengiriman';
CREATE INDEX ON bridge.attempt (client_id,site_id,outbox_id);

-- Notifikasi dalam aplikasi
CREATE TABLE bridge.notice (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  recipient uuid NOT NULL,
  outbox_id uuid,
  title text NOT NULL,
  read_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (recipient) REFERENCES iam.person(id),
  FOREIGN KEY (client_id,site_id,outbox_id) REFERENCES bridge.outbox(client_id,site_id,id)
);
COMMENT ON TABLE bridge.notice IS 'Notifikasi dalam aplikasi';
CREATE INDEX ON bridge.notice (recipient);
CREATE INDEX ON bridge.notice (client_id,site_id,outbox_id);

-- Jejak perubahan keputusan per outlet
CREATE TABLE iam.audit (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES nr.client(id),
  site_id uuid NOT NULL,
  actor uuid NOT NULL,
  person_id uuid NOT NULL,
  role_code text NOT NULL,
  action text NOT NULL,
  object_type text NOT NULL,
  object_id uuid NOT NULL,
  revision int,
  old_value jsonb,
  new_value jsonb,
  reason text NOT NULL,
  request_id uuid NOT NULL,
  created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  FOREIGN KEY (client_id,site_id) REFERENCES nr.site(client_id,id),
  UNIQUE (client_id,site_id,id),
  FOREIGN KEY (client_id,site_id,actor) REFERENCES iam.mandate(client_id,site_id,id),
  FOREIGN KEY (person_id) REFERENCES iam.person(id)
);
COMMENT ON TABLE iam.audit IS 'Jejak perubahan keputusan per outlet';
CREATE INDEX ON iam.audit (client_id,site_id,actor);
CREATE INDEX ON iam.audit (person_id);
INSERT INTO iam.role(code,name) VALUES ('OW','Pemilik');
INSERT INTO iam.role(code,name) VALUES ('AD','Admin akses');
INSERT INTO iam.role(code,name) VALUES ('OP','Admin layanan');
INSERT INTO iam.role(code,name) VALUES ('TP','Technical PIC');
INSERT INTO iam.role(code,name) VALUES ('PM','Manajer proyek');
INSERT INTO iam.role(code,name) VALUES ('SP','Pengawas lapangan');
INSERT INTO iam.role(code,name) VALUES ('ES','Estimator');
INSERT INTO iam.role(code,name) VALUES ('DS','Perancang');
INSERT INTO iam.role(code,name) VALUES ('PB','Pengadaan');
INSERT INTO iam.role(code,name) VALUES ('GD','Petugas gudang');
INSERT INTO iam.role(code,name) VALUES ('FK','Keuangan');
INSERT INTO iam.role(code,name) VALUES ('OT','Otorisator keuangan');
INSERT INTO iam.role(code,name) VALUES ('TK','Teknisi tetap');
INSERT INTO iam.role(code,name) VALUES ('FL','Teknisi lepas');
INSERT INTO iam.role(code,name) VALUES ('VD','Vendor');
INSERT INTO iam.role(code,name) VALUES ('SK','Subkontraktor');
INSERT INTO iam.role(code,name) VALUES ('MK','Manajemen klien');
INSERT INTO iam.role(code,name) VALUES ('KO','Kepala outlet');
INSERT INTO iam.role(code,name) VALUES ('PK','Penyetuju klien');
INSERT INTO iam.role(code,name) VALUES ('KK','Keuangan klien');
INSERT INTO iam.parameter(code,title,fallback) VALUES ('K01','Tepat tiga jam atau Rp1,5 juta, serta cara menghitung durasi.','Minta keputusan manual. Jangan memilih kategori otomatis.');
INSERT INTO iam.parameter(code,title,fallback) VALUES ('K02','Dasar fee, nilai pembanding, kanal dan mandat persetujuan.','Tampilkan nilai sebelum dan setelah fee. Tahan biaya yang ambigu.');
INSERT INTO iam.parameter(code,title,fallback) VALUES ('K03','Batas respons, pembagian zona, kalender dan waktu layanan.','Simpan waktu mentah. Tandai target belum dapat dinilai.');
INSERT INTO iam.parameter(code,title,fallback) VALUES ('K04','Izin jeda, awal garansi dan titik yang ditanggung.','Jangan kurangi waktu atau menolak klaim otomatis.');
INSERT INTO iam.parameter(code,title,fallback) VALUES ('K05','Aktivasi, pro-rata, pemilik saldo dan pengisian ulang.','Tunda aktivasi atau tagihan yang belum memiliki dasar sah.');
INSERT INTO iam.parameter(code,title,fallback) VALUES ('K06','Frekuensi dan biaya cuci AC, filter serta pipa kondensasi.','Catat temuan dan minta verifikasi sebelum membebankan jasa.');
INSERT INTO iam.parameter(code,title,fallback) VALUES ('I01','Batas, periode dan jenis belanja teknisi.','Minta persetujuan per transaksi kepada pemilik.');
INSERT INTO iam.parameter(code,title,fallback) VALUES ('I02','Petugas kas, bukti alternatif dan tenggat kasbon.','Tahan pengecualian sampai ada otorisasi.');
INSERT INTO iam.parameter(code,title,fallback) VALUES ('I03','Penerima pengganti dan kriteria QC jarak jauh.','PIC menilai langsung atau menunjuk pengganti berwenang.');
INSERT INTO iam.parameter(code,title,fallback) VALUES ('I04','Kontak siaga dan kewenangan biaya darurat.','Eskalasi tetap berjalan. Jangan memperluas izin biaya.');
INSERT INTO iam.parameter(code,title,fallback) VALUES ('I05','Peninjau konflik, proyek, pembayaran dan koreksi.','Tahan keputusan yang belum memiliki pejabat sah.');
INSERT INTO iam.parameter(code,title,fallback) VALUES ('I06','Pengelola akses, bahasa dan publikasi.','Simpan draf internal sampai mandat publikasi tersedia.');
CREATE UNIQUE INDEX one_leader ON field.assignment(wo_id) WHERE leader AND state='accepted' AND revoked_at IS NULL;
CREATE UNIQUE INDEX one_person_per_slot ON field.assignment(wo_id,slot) WHERE state='accepted' AND revoked_at IS NULL;
CREATE UNIQUE INDEX one_active_hold ON fin.hold(wo_id) WHERE released_at IS NULL;
CREATE UNIQUE INDEX one_active_quote ON costs.quote(wo_id) WHERE state='cleared';
CREATE INDEX ON fin.entry(wallet_id, posted_on);
CREATE INDEX ON fin.hold(wallet_id) WHERE released_at IS NULL;
CREATE INDEX ON svc.ticket(client_id, site_id, state, first_report_at DESC);
CREATE INDEX ON bridge.outbox(next_at) WHERE state='pending';
CREATE INDEX ON iam.audit(client_id,site_id,object_type,object_id,created_at);
CREATE INDEX ON iam.mandate(person_id,site_id,action) WHERE revoked_at IS NULL;
COMMIT;
