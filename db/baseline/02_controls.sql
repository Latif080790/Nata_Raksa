-- NR-DOC-008. Pemilik fungsi harus menjadi pemilik tabel, NOLOGIN atau akun migrasi terpisah.
BEGIN;
CREATE FUNCTION iam.immutable_log() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION 'append_only'; END $$;
CREATE TRIGGER protect_deposit BEFORE UPDATE OR DELETE ON fin.entry FOR EACH ROW EXECUTE FUNCTION iam.immutable_log();
CREATE TRIGGER protect_audit BEFORE UPDATE OR DELETE ON iam.audit FOR EACH ROW EXECUTE FUNCTION iam.immutable_log();
CREATE TRIGGER protect_requests BEFORE UPDATE OR DELETE ON fin.request FOR EACH ROW EXECUTE FUNCTION iam.immutable_log();
CREATE FUNCTION fin.check_wallet_site() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,pg_temp AS $$
BEGIN
 IF NOT EXISTS(SELECT 1 FROM fin.wallet w WHERE w.id=NEW.wallet_id AND (w.site_id IS NULL OR w.site_id=NEW.site_id))
 THEN RAISE EXCEPTION 'wrong_wallet_site'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER check_wallet_site BEFORE INSERT OR UPDATE ON fin.wallet_site FOR EACH ROW EXECUTE FUNCTION fin.check_wallet_site();

-- Jalur internal tepercaya. Konteks wajib diisi oleh server, tidak berasal dari browser.
CREATE FUNCTION iam.can_read_file(c uuid,s uuid,f uuid) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,pg_temp AS $$
 SELECT EXISTS (
  SELECT 1 FROM iam.mandate m JOIN iam.role r ON r.id=m.role_id
   JOIN iam.person p ON p.id=m.person_id JOIN docs.file d ON d.site_id=m.site_id AND d.client_id=m.client_id
  WHERE d.id=f AND d.state='verified' AND d.published_at<=statement_timestamp()
    AND m.client_id=c AND m.site_id=s AND m.action='publication.read'
    AND m.id::text=current_setting('nr.mandate',true) AND p.id::text=current_setting('nr.person',true)
    AND r.code IN ('KO','MK') AND p.disabled_at IS NULL AND m.revoked_at IS NULL
    AND statement_timestamp()>=m.valid_from AND statement_timestamp()<m.valid_to)
$$;
DO $do$
DECLARE t record;
BEGIN
 FOR t IN SELECT tablename,schemaname FROM pg_tables WHERE schemaname IN
 ('nr','assets','iam','svc','field','projects','costs','fin','docs','bridge')
 LOOP
  EXECUTE format('ALTER TABLE %I.%I ENABLE ROW LEVEL SECURITY',t.schemaname,t.tablename);
  EXECUTE format('REVOKE ALL ON TABLE %I.%I FROM PUBLIC',t.schemaname,t.tablename);
 END LOOP;
END $do$;
CREATE POLICY published_only ON docs.publication FOR SELECT USING (
 withdrawn_at IS NULL AND iam.can_read_file(client_id,site_id,file_id)
);

-- Proyeksi internal untuk rekonsiliasi berizin.
CREATE VIEW fin.balance WITH (security_invoker=true) AS
 SELECT w.id,w.client_id,b.book,h.reserved,b.book-h.reserved AS available
 FROM fin.wallet w
 CROSS JOIN LATERAL (SELECT coalesce(sum(e.amount),0) AS book FROM fin.entry e WHERE e.wallet_id=w.id) b
 CROSS JOIN LATERAL (SELECT coalesce(sum(z.amount),0) AS reserved FROM fin.hold z WHERE z.wallet_id=w.id AND z.released_at IS NULL) h;

-- Modul Costs memeriksa keputusan RAB sebelum merilis versi cleared.
CREATE FUNCTION fin.process(p_op text,p_request uuid,p_wallet uuid,p_quote uuid,p_amount bigint)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,pg_temp AS $$
DECLARE
 q costs.quote%ROWTYPE; w fin.wallet%ROWTYPE; h fin.hold%ROWTYPE; prior fin.request%ROWTYPE;
 m iam.mandate%ROWTYPE; ob uuid; result uuid; proof uuid; amt bigint; day_local date;
 was numeric; locked numeric; live_revision int; needed text;
BEGIN
 IF current_setting('transaction_isolation')<>'read committed' THEN RAISE EXCEPTION 'use_read_committed'; END IF;
 IF p_op IS NULL OR p_op NOT IN ('reserve','settle') OR p_amount IS NULL OR p_amount<=0 OR p_request IS NULL
 THEN RAISE EXCEPTION 'bad_request'; END IF;
 needed:=CASE p_op WHEN 'reserve' THEN 'DEP02' ELSE 'DEP04' END;
 -- Urutan kunci tetap, mulai dari akun, RAB dan mandat.
 SELECT * INTO w FROM fin.wallet WHERE id=p_wallet FOR UPDATE;
 SELECT * INTO q FROM costs.quote WHERE id=p_quote AND client_id=w.client_id FOR UPDATE;
 IF q.id IS NULL OR NOT w.active THEN RAISE EXCEPTION 'not_authorized'; END IF;
 SELECT x.* INTO m FROM iam.mandate x JOIN iam.person p ON p.id=x.person_id JOIN iam.role r ON r.id=x.role_id
 JOIN fin.authority a ON a.mandate_id=x.id
 WHERE x.id::text=current_setting('nr.mandate',true) AND x.person_id::text=current_setting('nr.person',true)
 AND x.site_id=q.site_id AND x.client_id=q.client_id AND a.wallet_id=w.id AND x.action=needed AND r.code='OT'
 AND x.revoked_at IS NULL AND p.disabled_at IS NULL AND x.ceiling>=p_amount
 AND x.person_id IS DISTINCT FROM q.beneficiary FOR SHARE OF x,p,a;
 IF NOT FOUND OR clock_timestamp()<m.valid_from OR clock_timestamp()>=m.valid_to THEN RAISE EXCEPTION 'not_authorized'; END IF;

 SELECT * INTO prior FROM fin.request WHERE client_id=q.client_id AND op=p_op AND request_id=p_request;
 IF FOUND THEN
  IF (prior.wallet_id,prior.quote_id,prior.amount,prior.actor) IS DISTINCT FROM (p_wallet,p_quote,p_amount,m.id)
  THEN RAISE EXCEPTION 'key_reused'; END IF;
  RETURN prior.result_id;
 END IF;
 SELECT * INTO h FROM fin.hold WHERE quote_id=p_quote;
 IF h.id IS NOT NULL AND h.wallet_id<>p_wallet THEN RAISE EXCEPTION 'wrong_wallet'; END IF;
 IF p_op='reserve' AND h.id IS NOT NULL THEN
  IF h.amount<>p_amount THEN RAISE EXCEPTION 'amount_mismatch'; END IF;
  result:=h.id;
 ELSIF p_op='settle' AND h.id IS NOT NULL THEN
  SELECT id,-amount INTO result,amt FROM fin.entry WHERE hold_id=h.id;
  IF FOUND AND amt<>p_amount THEN RAISE EXCEPTION 'amount_mismatch'; END IF;
 END IF;

 IF result IS NULL THEN
  SELECT (clock_timestamp() AT TIME ZONE timezone)::date INTO day_local FROM nr.site WHERE id=q.site_id;
  IF w.closed_through>=day_local THEN RAISE EXCEPTION 'period_closed'; END IF;
  IF q.state<>'cleared' OR nullif(btrim(q.decision_ref),'') IS NULL THEN RAISE EXCEPTION 'quote_not_released'; END IF;
  SELECT id INTO ob FROM fin.obligation WHERE wo_id=q.wo_id AND method='deposit' FOR SHARE;
  IF NOT FOUND THEN RAISE EXCEPTION 'no_obligation'; END IF;
  SELECT z.revision INTO live_revision FROM field.wo z
   JOIN nr.coverage cv ON cv.id=z.coverage_id
   JOIN fin.wallet_site ws ON ws.wallet_id=w.id AND ws.site_id=z.site_id
    AND ws.terms_id=cv.terms_id AND ws.contract_id=cv.contract_id
   WHERE z.id=q.wo_id AND z.state NOT IN ('cancelled','disputed')
    AND (w.site_id IS NULL OR w.site_id=z.site_id)
   FOR UPDATE OF z FOR SHARE OF cv,ws;
  IF NOT FOUND THEN RAISE EXCEPTION 'wo_unavailable'; END IF;
  SELECT book,reserved INTO was,locked FROM fin.balance WHERE id=w.id;
  IF p_op='reserve' THEN
   IF q.amount<>p_amount THEN RAISE EXCEPTION 'amount_mismatch'; END IF;
   IF was-locked<p_amount THEN RAISE EXCEPTION 'insufficient_balance'; END IF;
   IF EXISTS(SELECT 1 FROM fin.hold x JOIN fin.entry e ON e.hold_id=x.id WHERE x.obligation_id=ob)
   THEN RAISE EXCEPTION 'already_paid'; END IF;
   INSERT INTO fin.hold(client_id,site_id,wallet_id,wo_id,quote_id,obligation_id,amount,actor)
   VALUES(q.client_id,q.site_id,w.id,q.wo_id,q.id,ob,p_amount,m.id) RETURNING id INTO result;
  ELSE
   IF h.id IS NULL OR h.released_at IS NOT NULL OR h.amount<p_amount OR q.amount<p_amount
   THEN RAISE EXCEPTION 'invalid_hold'; END IF;
   SELECT d.id INTO proof FROM fin.receipt t JOIN docs.file d ON d.id=t.proof_id
    WHERE t.quote_id=q.id AND t.amount=p_amount AND d.state='verified' FOR SHARE OF t,d;
   IF NOT FOUND THEN RAISE EXCEPTION 'receipt_missing'; END IF;
   PERFORM 1 FROM field.acceptance x JOIN field.qc u ON u.id=x.qc_id
   JOIN iam.mandate checker ON checker.id=u.reviewer
   JOIN docs.file df ON df.id=x.proof_id JOIN docs.file uf ON uf.id=u.proof_id
   WHERE x.wo_id=q.wo_id AND x.accepted AND u.passed AND u.wo_revision=live_revision
   AND df.state='verified' AND uf.state='verified'
   AND NOT EXISTS(SELECT 1 FROM field.assignment aa WHERE aa.wo_id=x.wo_id AND aa.person_id=checker.person_id AND aa.state='accepted')
   AND u.id=(SELECT latest.id FROM field.qc latest WHERE latest.wo_id=q.wo_id ORDER BY latest.created_at DESC,latest.id DESC LIMIT 1)
   FOR SHARE OF x,u,df,uf;
   IF NOT FOUND THEN RAISE EXCEPTION 'acceptance_missing'; END IF;
   IF was-locked+h.amount<p_amount THEN RAISE EXCEPTION 'insufficient_balance'; END IF;
   INSERT INTO fin.entry(client_id,site_id,wallet_id,kind,amount,hold_id,proof_id,actor,ref,posted_on)
    VALUES(q.client_id,q.site_id,w.id,'debit',-p_amount,h.id,proof,m.id,'WO/'||ob,day_local) RETURNING id INTO result;
   UPDATE fin.hold SET released_at=clock_timestamp() WHERE id=h.id;
  END IF;
  INSERT INTO iam.audit(client_id,site_id,actor,person_id,role_code,action,object_type,object_id,revision,old_value,new_value,reason,request_id)
  VALUES(q.client_id,q.site_id,m.id,m.person_id,'OT',needed,'quote',q.id,q.revision,
    jsonb_build_object('book',was,'reserved',locked),jsonb_build_object('amount',p_amount,'result',result),q.decision_ref,p_request);
  INSERT INTO bridge.outbox(client_id,site_id,event_key,kind,payload)
   VALUES(q.client_id,q.site_id,p_op||'/'||result,p_op,jsonb_build_object('result',result));
 END IF;
 INSERT INTO fin.request(client_id,site_id,op,request_id,wallet_id,quote_id,amount,actor,result_id)
 VALUES(q.client_id,q.site_id,p_op,p_request,w.id,q.id,p_amount,m.id,result);
 RETURN result;
END $$;
REVOKE EXECUTE ON ALL FUNCTIONS IN SCHEMA iam,fin FROM PUBLIC;
REVOKE ALL ON fin.balance FROM PUBLIC;
COMMIT;
