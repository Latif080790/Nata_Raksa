<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref } from 'vue'
import { ApiFailure, client } from './api/client.ts'
import type { CreateTicketInput, Me, Role, Ticket } from './api/contract.ts'
import {
  sprint1Client,
  type Asset,
  type InboxItem,
  type Site,
  type TimelineItem
} from './api/sprint1.ts'
import Stage2Workspace from './components/Stage2Workspace.vue'

type AttachmentProjection = {
  file_id: string
  mime_type: string
  size_bytes: number
  status: 'pending' | 'clean' | 'rejected'
  uploaded_at: string
}

const api = client()
const s1Api = sprint1Client()

const locale = ref<'id' | 'en'>('id')
const dict = {
  id: {
    appTitle: 'Nata Raksa • Operasional',
    signInTitle: 'Masuk ke Nata Raksa',
    signInSub: 'Gunakan akun terverifikasi untuk melaporkan atau meninjau pekerjaan.',
    loginLabel: 'Akun / Email',
    passLabel: 'Kata Sandi',
    signInBtn: 'Masuk',
    mfaTitle: 'Verifikasi Dua Faktor (MFA)',
    mfaSub: 'Masukkan kode 6 digit untuk menyelesaikan pembukaan sesi.',
    mfaCodeLabel: 'Kode 6 Digit',
    verifyBtn: 'Verifikasi Kode',
    logoutBtn: 'Keluar',
    siteLabel: 'Lokasi / Outlet Aktif',
    reportTitle: 'Laporkan Kerusakan Cepat',
    qrLookupLabel: 'Pindai / Cari Kode Aset atau QR (opsional)',
    qrLookupBtn: 'Cek Unit',
    symptomLabel: 'Gejala Kerusakan (maks. 4.000 karakter)',
    impactLabel: 'Dampak Operasional (maks. 255 karakter)',
    photoLabel: 'Foto Bukti Privat (opsional)',
    submitBtn: 'Kirim Laporan',
    submitTextOnlyBtn: 'Kirim Teks Saja Tanpa Foto',
    draftSaved: 'Draf tersimpan di perangkat',
    photoChecking: 'Foto sedang diperiksa',
    ticketRecorded: 'Tiket tercatat',
    listTitle: 'Daftar Tiket Lokasi',
    searchPlaceholder: 'Cari gejala atau nomor...',
    refreshBtn: 'Muat Daftar',
    nextPageBtn: 'Berikutnya',
    detailTitle: 'Rincian Tiket & Jam SLA',
    openPhotoBtn: 'Buka Foto Bukti',
    closeDetailBtn: 'Tutup Rincian',
    triageTitle: 'Triase & Kendali PIC (TIK05 / SLA02)',
    assetsTitle: 'Register Aset Outlet (AST01)',
    inboxTitle: 'Karantina Pesan WhatsApp Masuk (TIK02)',
    adminTitle: 'Kendali Sesi & Mandat',
    logoutUnconfirmed:
      'Tampilan lokal telah dikunci, namun status penutupan sesi di server belum terkonfirmasi.'
  },
  en: {
    appTitle: 'Nata Raksa • Operations',
    signInTitle: 'Sign in to Nata Raksa',
    signInSub: 'Use a verified account to report or inspect facility work.',
    loginLabel: 'Account / Email',
    passLabel: 'Password',
    signInBtn: 'Sign In',
    mfaTitle: 'Two-Factor Verification (MFA)',
    mfaSub: 'Enter your 6-digit code to complete session authentication.',
    mfaCodeLabel: '6-Digit Code',
    verifyBtn: 'Verify Code',
    logoutBtn: 'Sign Out',
    siteLabel: 'Active Site / Outlet',
    reportTitle: 'Fast Facility Issue Report',
    qrLookupLabel: 'Scan / Lookup Asset Code or QR (optional)',
    qrLookupBtn: 'Lookup Unit',
    symptomLabel: 'Issue Symptom (max 4,000 chars)',
    impactLabel: 'Operational Impact (max 255 chars)',
    photoLabel: 'Private Photo Evidence (optional)',
    submitBtn: 'Submit Report',
    submitTextOnlyBtn: 'Submit Text Only Without Photo',
    draftSaved: 'Draft saved on device',
    photoChecking: 'Photo under inspection',
    ticketRecorded: 'Ticket recorded',
    listTitle: 'Site Ticket List',
    searchPlaceholder: 'Search symptom or number...',
    refreshBtn: 'Load List',
    nextPageBtn: 'Next Page',
    detailTitle: 'Ticket Details & SLA Clock',
    openPhotoBtn: 'Open Photo Evidence',
    closeDetailBtn: 'Close Details',
    triageTitle: 'PIC Triage & SLA Actions (TIK05 / SLA02)',
    assetsTitle: 'Outlet Asset Registry (AST01)',
    inboxTitle: 'Quarantined WhatsApp Inbox (TIK02)',
    adminTitle: 'Session & Mandate Control',
    logoutUnconfirmed:
      'Local view is locked, but server session closure could not be confirmed.'
  }
} as const

const t = computed(() => dict[locale.value])

const authStage = ref<'login' | 'mfa' | 'ready'>('login')
const busy = ref(false)
const errorMessage = ref('')
const infoMessage = ref('')

const loginForm = reactive({ login: '', password: '' })
const mfaForm = reactive({ challenge_id: '', code: '' })
const me = ref<Me | null>(null)
const selectedSiteId = ref('')
const siteDirectory = ref<Record<string, Site>>({})

const qrSearchCode = ref('')
const matchedAsset = ref<Asset | null>(null)

const draft = reactive({
  symptom: '',
  impact: '',
  ticketKey: '',
  photoKey: '',
  file: null as globalThis.File | null,
  uploadedFileId: '',
  uploadFailed: false,
  stage: 'idle' as 'idle' | 'draft' | 'checking_photo' | 'recorded',
  recordedNumber: ''
})

const filterForm = reactive({ q: '', state: '' })
const tickets = ref<Ticket[]>([])
const nextCursor = ref<string | undefined>(undefined)
const selectedTicket = ref<Ticket | null>(null)
const ticketAttachments = ref<AttachmentProjection[]>([])
const ticketTimeline = ref<TimelineItem[]>([])
const evidencePreviewUrl = ref('')
const recentUploadedIds = reactive<Record<string, string[]>>({})

const triageForm = reactive({
  priority: 'P2' as 'P1' | 'P2' | 'P3',
  reason: '',
  inspectionNeeded: true
})
const slaTimeForm = reactive({
  event: 'response' as 'response' | 'arrival' | 'restoration' | 'follow_up',
  note: ''
})
const closureReason = ref('')

const siteAssets = ref<Asset[]>([])
const newAssetForm = reactive({ code: '', kind: '', area: '', serialNumber: '' })
const inboxItems = ref<InboxItem[]>([])

const revokeForm = reactive({ accountId: '', reason: '' })
const withdrawForm = reactive({ mandateId: '', baseRevision: 1, reason: '' })

function revokeBlobUrl() {
  if (evidencePreviewUrl.value) {
    URL.revokeObjectURL(evidencePreviewUrl.value)
    evidencePreviewUrl.value = ''
  }
}

function clearViewContext() {
  revokeBlobUrl()
  tickets.value = []
  nextCursor.value = undefined
  selectedTicket.value = null
  ticketAttachments.value = []
  ticketTimeline.value = []
  matchedAsset.value = null
  qrSearchCode.value = ''
  siteAssets.value = []
  inboxItems.value = []
  draft.uploadedFileId = ''
  draft.uploadFailed = false
  draft.recordedNumber = ''
  draft.stage = draft.symptom || draft.impact ? 'draft' : 'idle'
}

const availableSites = computed(() => {
  if (!me.value) return []
  const set = new Set<string>()
  for (const r of me.value.roles) {
    if (r.site_id) set.add(r.site_id)
  }
  return Array.from(set)
})

function siteDisplayLabel(siteId: string, index: number): string {
  const known = siteDirectory.value[siteId]
  if (known) {
    return `${known.name} (${known.zone})`
  }
  return `Outlet Terdaftar #${index + 1}`
}

function findMandate(actions: string[], siteId?: string, roles?: string[]): Role | undefined {
  if (!me.value) return undefined
  const now = Date.now()
  return me.value.roles.find((r) => {
    const validTime = Number.isNaN(Date.parse(r.expires_at)) || Date.parse(r.expires_at) > now
    const matchSite = !siteId || r.site_id === siteId
    const matchRole = !roles || roles.includes(r.code)
    return validTime && matchSite && matchRole && actions.includes(r.action)
  })
}

const activeRolesSummary = computed(() => {
  if (!me.value) return ''
  const codes = Array.from(new Set(me.value.roles.map((r) => r.code)))
  return codes.join(', ')
})

const sitesMandate = computed(() => findMandate(['KLI01', 'site.list', 'site.read']))
const createMandate = computed(() => findMandate(['TIK01', 'ticket.create'], selectedSiteId.value))
const listMandate = computed(() =>
  findMandate(['TIK01', 'ticket.list', 'ticket.create'], selectedSiteId.value)
)
const detailMandate = computed(() => findMandate(['TIK05', 'ticket.read'], selectedSiteId.value))
const triageMandate = computed(() =>
  findMandate(['TIK05', 'ticket.triage'], selectedSiteId.value, ['TP'])
)
const timelineReadMandate = computed(() =>
  findMandate(['SLA02', 'TIK05', 'TIK01'], selectedSiteId.value)
)
const timelineWriteMandate = computed(() =>
  findMandate(['SLA02'], selectedSiteId.value, ['OP', 'TP', 'SP', 'TK', 'FL'])
)
const assetScanMandate = computed(() =>
  findMandate(['AST02', 'AST01'], selectedSiteId.value, ['TP', 'SP', 'TK', 'FL', 'MK', 'KO'])
)
const assetManageMandate = computed(() =>
  findMandate(['AST01'], selectedSiteId.value, ['TP', 'SP', 'TK', 'FL'])
)
const inboxMandate = computed(() => findMandate(['TIK02'], undefined, ['OP', 'TP']))
const uploadMandate = computed(() =>
  findMandate(['INT01', 'file.upload', 'TIK01'], selectedSiteId.value)
)
const fileReadMandate = computed(() =>
  findMandate(['INT01', 'file.read', 'TIK01', 'TIK05'], selectedSiteId.value)
)
const revokeSessionMandate = computed(() => findMandate(['AKS01', 'session.revoke']))
const withdrawMandateRole = computed(() => findMandate(['AKS04', 'mandate.withdraw']))

function formatError(err: unknown): string {
  if (err instanceof ApiFailure) {
    return `[${err.status} ${err.code}]${err.trace_id ? ' trace:' + err.trace_id : ''}`
  }
  return err instanceof Error ? err.message : 'Terjadi kesalahan'
}

async function computeSha256Hex(blob: Blob): Promise<string> {
  const buf = await blob.arrayBuffer()
  const hash = await crypto.subtle.digest('SHA-256', buf)
  return Array.from(new Uint8Array(hash))
    .map((b) => b.toString(16).padStart(2, '0'))
    .join('')
}

function readXsrfCookie(): string | undefined {
  return document.cookie
    .split(/;\s*/)
    .find((item) => item.startsWith('XSRF-TOKEN='))
    ?.slice(11)
}

async function refreshSiteDirectory() {
  if (!sitesMandate.value) return
  try {
    const page = await s1Api.sites(sitesMandate.value.mandate_id, undefined, 50)
    const nextMap: Record<string, Site> = {}
    for (const s of page.items) {
      nextMap[s.id] = s
    }
    siteDirectory.value = nextMap
  } catch {
    // Biarkan label fallback outlet bila mandat KLI01 tidak mencakup direktori penuh
  }
}

async function handleLogin() {
  errorMessage.value = ''
  infoMessage.value = ''
  busy.value = true
  try {
    await api.csrfCookie()
    const res = await api.login({ login: loginForm.login.trim(), password: loginForm.password })
    loginForm.password = ''
    if (res.state === 'mfa_required') {
      mfaForm.challenge_id = res.challenge_id
      mfaForm.code = ''
      authStage.value = 'mfa'
      return
    }
    const profile = await api.me()
    await applyAuthenticatedProfile(profile)
  } catch (err) {
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

async function handleMfa() {
  errorMessage.value = ''
  busy.value = true
  try {
    const profile = await api.challenge({
      challenge_id: mfaForm.challenge_id,
      code: mfaForm.code.trim()
    })
    mfaForm.code = ''
    await applyAuthenticatedProfile(profile)
  } catch (err) {
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

async function applyAuthenticatedProfile(profile: Me) {
  clearViewContext()
  siteDirectory.value = {}
  me.value = profile
  authStage.value = 'ready'
  const sites = Array.from(new Set(profile.roles.map((r) => r.site_id).filter(Boolean)))
  selectedSiteId.value = sites[0] ?? ''
  await refreshSiteDirectory()
}

function handleSiteSwitch() {
  api.reset()
  s1Api.reset()
  clearViewContext()
  errorMessage.value = ''
  infoMessage.value = ''
}

async function handleLogout() {
  errorMessage.value = ''
  infoMessage.value = ''
  clearViewContext()
  siteDirectory.value = {}
  me.value = null
  selectedSiteId.value = ''
  authStage.value = 'login'
  s1Api.reset()
  try {
    await api.logout()
  } catch {
    errorMessage.value = t.value.logoutUnconfirmed
  }
}

async function handleAssetLookup() {
  errorMessage.value = ''
  matchedAsset.value = null
  if (!selectedSiteId.value || !assetScanMandate.value || !qrSearchCode.value.trim()) return
  busy.value = true
  try {
    matchedAsset.value = await s1Api.scanAsset(
      assetScanMandate.value.mandate_id,
      selectedSiteId.value,
      qrSearchCode.value
    )
    infoMessage.value = `Unit teridentifikasi: ${matchedAsset.value.code} (${matchedAsset.value.kind})`
  } catch (err) {
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

function onDraftEdit() {
  if (draft.stage === 'recorded') {
    draft.ticketKey = ''
    draft.photoKey = ''
    draft.recordedNumber = ''
  }
  draft.stage = draft.symptom || draft.impact ? 'draft' : 'idle'
}

function onFileSelected(ev: Event) {
  const input = ev.target as HTMLInputElement
  draft.file = input.files?.[0] ?? null
  draft.uploadedFileId = ''
  draft.photoKey = ''
  draft.uploadFailed = false
}

async function submitTicket(skipPhoto = false) {
  errorMessage.value = ''
  infoMessage.value = ''
  if (!selectedSiteId.value || !createMandate.value) {
    errorMessage.value = 'Mandat TIK01 tidak tersedia untuk lokasi ini.'
    return
  }
  const symptom = draft.symptom.trim()
  const impact = draft.impact.trim()
  if (!symptom || !impact) {
    errorMessage.value = 'Gejala dan dampak wajib diisi.'
    return
  }
  if (!draft.ticketKey) {
    draft.ticketKey = crypto.randomUUID()
  }

  busy.value = true
  try {
    let verifiedAttachmentId = skipPhoto ? '' : draft.uploadedFileId
    if (!skipPhoto && draft.file && !verifiedAttachmentId) {
      if (!uploadMandate.value || !fileReadMandate.value) {
        throw new Error('Mandat unggah/baca berkas (INT01) tidak tersedia.')
      }
      draft.stage = 'checking_photo'
      if (!draft.photoKey) {
        draft.photoKey = crypto.randomUUID()
      }
      try {
        const sha256 = await computeSha256Hex(draft.file)
        const uploaded = await api.upload(uploadMandate.value.mandate_id, draft.photoKey, {
          site_id: selectedSiteId.value,
          sha256,
          file: draft.file
        })
        const status =
          uploaded.state === 'verified'
            ? uploaded
            : await api.fileStatus(fileReadMandate.value.mandate_id, uploaded.id)
        if (status.state !== 'verified') {
          draft.uploadFailed = true
          draft.stage = 'draft'
          errorMessage.value = `Status foto masih '${status.state}'. Anda dapat menunggu atau mengirim teks saja.`
          return
        }
        verifiedAttachmentId = status.id
        draft.uploadedFileId = status.id
        draft.uploadFailed = false
      } catch (uploadErr) {
        draft.uploadFailed = true
        draft.stage = 'draft'
        errorMessage.value = `Unggah foto gagal (${formatError(uploadErr)}). Draf teks Anda tetap aman.`
        return
      }
    }

    const payload: CreateTicketInput = {
      site_id: selectedSiteId.value,
      symptom,
      impact,
      ...(matchedAsset.value ? { asset_id: matchedAsset.value.id } : {}),
      ...(verifiedAttachmentId ? { attachment_ids: [verifiedAttachmentId] } : {})
    }

    const created = await api.createTicket(createMandate.value.mandate_id, draft.ticketKey, payload)
    if (verifiedAttachmentId) {
      recentUploadedIds[created.id] = [verifiedAttachmentId]
    }
    draft.stage = 'recorded'
    draft.recordedNumber = created.number
    draft.symptom = ''
    draft.impact = ''
    draft.file = null
    draft.uploadedFileId = ''
    draft.ticketKey = ''
    draft.photoKey = ''
    draft.uploadFailed = false
    matchedAsset.value = null
    qrSearchCode.value = ''
    infoMessage.value = `${t.value.ticketRecorded}: ${created.number}`
    await loadTickets()
  } catch (err) {
    if (err instanceof ApiFailure && err.status === 401) {
      clearViewContext()
      me.value = null
      authStage.value = 'login'
    }
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

async function loadTickets(cursor?: string) {
  errorMessage.value = ''
  if (!selectedSiteId.value || !listMandate.value) {
    errorMessage.value = 'Mandat daftar tiket (TIK01) tidak tersedia.'
    return
  }
  busy.value = true
  try {
    const page = await api.listTickets(listMandate.value.mandate_id, {
      site_id: selectedSiteId.value,
      q: filterForm.q.trim() || undefined,
      state: filterForm.state || undefined,
      cursor,
      limit: 25
    })
    tickets.value = cursor ? [...tickets.value, ...page.items] : page.items
    nextCursor.value = page.next_cursor
  } catch (err) {
    if (err instanceof ApiFailure && err.status === 401) {
      clearViewContext()
      me.value = null
      authStage.value = 'login'
    }
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

async function inspectTicket(ticketId: string) {
  errorMessage.value = ''
  revokeBlobUrl()
  ticketAttachments.value = []
  ticketTimeline.value = []
  if (!detailMandate.value) {
    errorMessage.value = 'Mandat rincian tiket (TIK05) tidak tersedia.'
    return
  }
  busy.value = true
  try {
    selectedTicket.value = await api.getTicket(detailMandate.value.mandate_id, ticketId)
    const resp = await fetch(`/api/v1/tickets/${encodeURIComponent(ticketId)}/attachments`, {
      method: 'GET',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        Accept: 'application/json, application/problem+json',
        'X-Mandate-Id': detailMandate.value.mandate_id
      }
    })
    if (resp.ok) {
      const body = (await resp.json()) as { items?: AttachmentProjection[] }
      ticketAttachments.value = body.items ?? []
    } else if (recentUploadedIds[ticketId]) {
      ticketAttachments.value = recentUploadedIds[ticketId].map((fid) => ({
        file_id: fid,
        mime_type: 'application/octet-stream',
        size_bytes: 1,
        status: 'clean',
        uploaded_at: new Date().toISOString()
      }))
    }

    if (timelineReadMandate.value) {
      const tl = await s1Api.timeline(timelineReadMandate.value.mandate_id, ticketId)
      ticketTimeline.value = tl.items
    }
  } catch (err) {
    selectedTicket.value = null
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

async function handleTriageTicket() {
  if (!selectedTicket.value || !triageMandate.value || !me.value) return
  errorMessage.value = ''
  infoMessage.value = ''
  busy.value = true
  try {
    if (!readXsrfCookie()) await api.csrfCookie()
    const updated = await s1Api.triage(
      triageMandate.value.mandate_id,
      crypto.randomUUID(),
      selectedTicket.value.id,
      {
        base_revision: selectedTicket.value.revision,
        priority: triageForm.priority,
        pic_id: me.value.person_id,
        reason: triageForm.reason.trim(),
        inspection_needed: triageForm.inspectionNeeded
      }
    )
    selectedTicket.value = updated
    triageForm.reason = ''
    infoMessage.value = `Triase ${updated.number} ditetapkan (${updated.priority ?? ''}).`
    if (timelineReadMandate.value) {
      const tl = await s1Api.timeline(timelineReadMandate.value.mandate_id, updated.id)
      ticketTimeline.value = tl.items
    }
    if (listMandate.value) await loadTickets()
  } catch (err) {
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

async function handleRecordSlaTime() {
  if (!selectedTicket.value || !timelineWriteMandate.value) return
  errorMessage.value = ''
  infoMessage.value = ''
  busy.value = true
  try {
    if (!readXsrfCookie()) await api.csrfCookie()
    await s1Api.recordTime(
      timelineWriteMandate.value.mandate_id,
      crypto.randomUUID(),
      selectedTicket.value.id,
      {
        event: slaTimeForm.event,
        occurred_at: new Date().toISOString(),
        ...(slaTimeForm.note.trim() ? { note: slaTimeForm.note.trim() } : {})
      }
    )
    slaTimeForm.note = ''
    infoMessage.value = `Waktu SLA (${slaTimeForm.event}) berhasil dicatat.`
    await inspectTicket(selectedTicket.value.id)
  } catch (err) {
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

async function handleResolveTicket() {
  if (!selectedTicket.value || !triageMandate.value || !closureReason.value.trim()) return
  errorMessage.value = ''
  infoMessage.value = ''
  busy.value = true
  try {
    if (!readXsrfCookie()) await api.csrfCookie()
    const closed = await s1Api.resolveTicket(
      triageMandate.value.mandate_id,
      crypto.randomUUID(),
      selectedTicket.value.id,
      {
        base_revision: selectedTicket.value.revision,
        reason: closureReason.value.trim()
      }
    )
    selectedTicket.value = closed
    closureReason.value = ''
    infoMessage.value = `Tiket ${closed.number} telah ditutup.`
    if (listMandate.value) await loadTickets()
  } catch (err) {
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

async function loadSiteAssets() {
  if (!selectedSiteId.value || !assetManageMandate.value) return
  errorMessage.value = ''
  busy.value = true
  try {
    const page = await s1Api.assetList(
      assetManageMandate.value.mandate_id,
      selectedSiteId.value,
      undefined,
      25
    )
    siteAssets.value = page.items
  } catch (err) {
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

async function handleCreateAsset() {
  if (!selectedSiteId.value || !assetManageMandate.value) return
  errorMessage.value = ''
  infoMessage.value = ''
  busy.value = true
  try {
    if (!readXsrfCookie()) await api.csrfCookie()
    const created = await s1Api.createAsset(
      assetManageMandate.value.mandate_id,
      crypto.randomUUID(),
      {
        site_id: selectedSiteId.value,
        code: newAssetForm.code.trim(),
        kind: newAssetForm.kind.trim(),
        ...(newAssetForm.area.trim() ? { area: newAssetForm.area.trim() } : {}),
        ...(newAssetForm.serialNumber.trim()
          ? { serial_number: newAssetForm.serialNumber.trim() }
          : {})
      }
    )
    newAssetForm.code = ''
    newAssetForm.kind = ''
    newAssetForm.area = ''
    newAssetForm.serialNumber = ''
    infoMessage.value = `Aset ${created.code} terdaftar.`
    await loadSiteAssets()
  } catch (err) {
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

async function loadPendingInbox() {
  if (!inboxMandate.value) return
  errorMessage.value = ''
  busy.value = true
  try {
    const page = await s1Api.pendingMessages(inboxMandate.value.mandate_id)
    inboxItems.value = page.items
  } catch (err) {
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

async function openPhotoEvidence(fileId: string) {
  errorMessage.value = ''
  revokeBlobUrl()
  if (!fileReadMandate.value) {
    errorMessage.value = 'Mandat baca berkas (INT01) tidak tersedia.'
    return
  }
  busy.value = true
  try {
    const blob = await api.openEvidence(fileReadMandate.value.mandate_id, fileId)
    evidencePreviewUrl.value = URL.createObjectURL(blob)
  } catch (err) {
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

async function handleRevokeSession() {
  if (!revokeSessionMandate.value) return
  errorMessage.value = ''
  infoMessage.value = ''
  busy.value = true
  try {
    if (!readXsrfCookie()) await api.csrfCookie()
    const res = await api.revokeSession(
      revokeSessionMandate.value.mandate_id,
      crypto.randomUUID(),
      revokeForm.accountId.trim(),
      { reason: revokeForm.reason.trim() }
    )
    infoMessage.value = `Sesi akun berhasil dicabut (revisi ${res.revision}).`
  } catch (err) {
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

async function handleWithdrawMandate() {
  if (!withdrawMandateRole.value) return
  errorMessage.value = ''
  infoMessage.value = ''
  busy.value = true
  try {
    if (!readXsrfCookie()) await api.csrfCookie()
    const res = await api.withdrawMandate(
      withdrawMandateRole.value.mandate_id,
      crypto.randomUUID(),
      withdrawForm.mandateId.trim(),
      {
        base_revision: Number(withdrawForm.baseRevision),
        reason: withdrawForm.reason.trim()
      }
    )
    infoMessage.value = `Mandat berhasil ditarik (${res.state}, revisi ${res.revision}).`
  } catch (err) {
    errorMessage.value = formatError(err)
  } finally {
    busy.value = false
  }
}

onBeforeUnmount(() => {
  revokeBlobUrl()
})
</script>

<template>
  <div class="nr-shell">
    <header class="nr-topbar">
      <div class="nr-brand">
        <img src="/mark.svg" alt="Nata Raksa" />
        <span>{{ t.appTitle }}</span>
      </div>
      <div style="display: flex; align-items: center; gap: 10px">
        <button
          type="button"
          class="nr-btn"
          style="color: #142e41"
          @click="locale = locale === 'id' ? 'en' : 'id'"
        >
          {{ locale === 'id' ? 'ID • Bahasa' : 'EN • Language' }}
        </button>
        <button
          v-if="authStage === 'ready'"
          type="button"
          class="nr-btn nr-btn-danger"
          @click="handleLogout"
        >
          {{ t.logoutBtn }}
        </button>
      </div>
    </header>

    <main v-if="authStage === 'login'" class="nr-auth-wrap">
      <section class="nr-panel">
        <h1 class="nr-title">{{ t.signInTitle }}</h1>
        <p class="nr-subtitle">{{ t.signInSub }}</p>

        <div v-if="errorMessage" class="nr-alert nr-alert-error" role="alert">
          {{ errorMessage }}
        </div>

        <form @submit.prevent="handleLogin">
          <label class="nr-field">
            <span>{{ t.loginLabel }}</span>
            <input
              v-model="loginForm.login"
              class="nr-input"
              type="text"
              autocomplete="username"
              required
            />
          </label>
          <label class="nr-field">
            <span>{{ t.passLabel }}</span>
            <input
              v-model="loginForm.password"
              class="nr-input"
              type="password"
              autocomplete="current-password"
              required
            />
          </label>
          <button
            type="submit"
            class="nr-btn nr-btn-primary"
            style="width: 100%"
            :disabled="busy"
          >
            {{ t.signInBtn }}
          </button>
        </form>
      </section>
    </main>

    <main v-else-if="authStage === 'mfa'" class="nr-auth-wrap">
      <section class="nr-panel">
        <h1 class="nr-title">{{ t.mfaTitle }}</h1>
        <p class="nr-subtitle">{{ t.mfaSub }}</p>

        <div v-if="errorMessage" class="nr-alert nr-alert-error" role="alert">
          {{ errorMessage }}
        </div>

        <form @submit.prevent="handleMfa">
          <label class="nr-field">
            <span>{{ t.mfaCodeLabel }}</span>
            <input
              v-model="mfaForm.code"
              class="nr-input"
              type="text"
              inputmode="numeric"
              pattern="[0-9]{6}"
              maxlength="6"
              required
            />
          </label>
          <button
            type="submit"
            class="nr-btn nr-btn-primary"
            style="width: 100%"
            :disabled="busy"
          >
            {{ t.verifyBtn }}
          </button>
        </form>
      </section>
    </main>

    <main v-else class="nr-container">
      <div v-if="errorMessage" class="nr-alert nr-alert-error" role="alert">
        {{ errorMessage }}
      </div>
      <div v-if="infoMessage" class="nr-alert nr-alert-info" role="status">
        {{ infoMessage }}
      </div>

      <section class="nr-panel" style="margin-bottom: 20px">
        <div class="nr-row-between">
          <div>
            <strong>{{ me?.name }}</strong>
            <div style="color: var(--nr-muted); font-size: 12px">
              Peran: {{ activeRolesSummary }} • Mandat aktif: {{ me?.roles.length ?? 0 }}
            </div>
          </div>
          <label style="min-width: 260px">
            <span style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px">
              {{ t.siteLabel }}
            </span>
            <select v-model="selectedSiteId" class="nr-select" @change="handleSiteSwitch">
              <option v-for="(sid, idx) in availableSites" :key="sid" :value="sid">
                {{ siteDisplayLabel(sid, idx) }}
              </option>
            </select>
          </label>
        </div>
      </section>

      <div class="nr-grid">
        <section class="nr-panel">
          <div class="nr-row-between" style="margin-bottom: 12px">
            <h2 style="margin: 0; font-size: 18px">{{ t.reportTitle }}</h2>
            <span v-if="draft.stage === 'draft'" class="nr-badge nr-status-reported">
              {{ t.draftSaved }}
            </span>
            <span
              v-else-if="draft.stage === 'checking_photo'"
              class="nr-badge nr-status-quarantine"
            >
              {{ t.photoChecking }}
            </span>
            <span v-else-if="draft.stage === 'recorded'" class="nr-badge nr-status-verified">
              {{ t.ticketRecorded }} ({{ draft.recordedNumber }})
            </span>
          </div>

          <div v-if="assetScanMandate" class="nr-field">
            <span>{{ t.qrLookupLabel }}</span>
            <div style="display: flex; gap: 8px">
              <input
                v-model="qrSearchCode"
                class="nr-input"
                type="text"
                placeholder="Mis. AC-KASIR-01"
              />
              <button
                type="button"
                class="nr-btn"
                :disabled="busy || !qrSearchCode.trim()"
                @click="handleAssetLookup"
              >
                {{ t.qrLookupBtn }}
              </button>
            </div>
            <div
              v-if="matchedAsset"
              style="margin-top: 6px; font-size: 12px; color: var(--nr-action); font-weight: 600"
            >
              Terhubung ke unit: {{ matchedAsset.code }} • {{ matchedAsset.kind }}
              {{ matchedAsset.area ? '• ' + matchedAsset.area : '' }}
            </div>
          </div>

          <form @submit.prevent="submitTicket(false)">
            <label class="nr-field">
              <span>{{ t.symptomLabel }}</span>
              <textarea
                v-model="draft.symptom"
                class="nr-textarea"
                maxlength="4000"
                required
                @input="onDraftEdit"
              ></textarea>
            </label>
            <label class="nr-field">
              <span>{{ t.impactLabel }}</span>
              <input
                v-model="draft.impact"
                class="nr-input"
                type="text"
                maxlength="255"
                required
                @input="onDraftEdit"
              />
            </label>
            <label class="nr-field">
              <span>{{ t.photoLabel }}</span>
              <input
                class="nr-input"
                type="file"
                accept="image/jpeg,image/png,image/webp"
                @change="onFileSelected"
              />
            </label>

            <div style="display: flex; flex-direction: column; gap: 10px">
              <button
                type="submit"
                class="nr-btn nr-btn-primary"
                :disabled="busy || !createMandate"
              >
                {{ t.submitBtn }}
              </button>
              <button
                v-if="draft.uploadFailed"
                type="button"
                class="nr-btn"
                :disabled="busy || !createMandate"
                @click="submitTicket(true)"
              >
                {{ t.submitTextOnlyBtn }}
              </button>
            </div>
          </form>
        </section>

        <section class="nr-panel">
          <div class="nr-row-between" style="margin-bottom: 14px">
            <h2 style="margin: 0; font-size: 18px">{{ t.listTitle }}</h2>
            <button
              type="button"
              class="nr-btn"
              :disabled="busy || !listMandate"
              @click="loadTickets()"
            >
              {{ t.refreshBtn }}
            </button>
          </div>

          <div style="display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 14px">
            <input
              v-model="filterForm.q"
              class="nr-input"
              style="flex: 1; min-width: 180px"
              type="search"
              :placeholder="t.searchPlaceholder"
            />
            <select v-model="filterForm.state" class="nr-select" style="width: 160px">
              <option value="">Semua Status</option>
              <option value="reported">reported</option>
              <option value="triaged">triaged</option>
              <option value="active">active</option>
              <option value="restored">restored</option>
              <option value="closed">closed</option>
            </select>
          </div>

          <div class="nr-ticket-list">
            <button
              v-for="item in tickets"
              :key="item.id"
              type="button"
              class="nr-ticket-card"
              @click="inspectTicket(item.id)"
            >
              <div class="nr-row-between">
                <strong style="color: var(--nr-action)">{{ item.number }}</strong>
                <div style="display: flex; gap: 6px; align-items: center">
                  <span v-if="item.priority" class="nr-badge nr-status-quarantine">
                    {{ item.priority }}
                  </span>
                  <span class="nr-badge nr-status-reported">{{ item.state }}</span>
                </div>
              </div>
              <div style="font-weight: 600">{{ item.symptom }}</div>
              <small style="color: var(--nr-muted)">
                {{ item.impact }} • Rev {{ item.revision }} • {{ item.first_report_at }}
              </small>
            </button>
          </div>

          <div v-if="nextCursor" style="margin-top: 14px">
            <button
              type="button"
              class="nr-btn"
              :disabled="busy"
              @click="loadTickets(nextCursor)"
            >
              {{ t.nextPageBtn }}
            </button>
          </div>

          <div v-if="selectedTicket" class="nr-panel" style="margin-top: 18px; background: #f9fbfd">
            <div class="nr-row-between" style="margin-bottom: 10px">
              <h3 style="margin: 0; font-size: 16px">
                {{ t.detailTitle }} • {{ selectedTicket.number }}
              </h3>
              <button
                type="button"
                class="nr-btn"
                @click="
                  revokeBlobUrl();
                  selectedTicket = null
                "
              >
                {{ t.closeDetailBtn }}
              </button>
            </div>
            <p style="margin: 4px 0">
              <strong>Status:</strong> {{ selectedTicket.state }}
              <span v-if="selectedTicket.priority"> • Prioritas {{ selectedTicket.priority }}</span>
            </p>
            <p style="margin: 4px 0"><strong>Gejala:</strong> {{ selectedTicket.symptom }}</p>
            <p style="margin: 4px 0"><strong>Dampak:</strong> {{ selectedTicket.impact }}</p>
            <p style="margin: 4px 0">
              <strong>Waktu Masuk Pertama:</strong> {{ selectedTicket.first_report_at }}
            </p>

            <div v-if="ticketTimeline.length" style="margin-top: 12px">
              <strong style="display: block; margin-bottom: 6px">Linimasa SLA (SLA02):</strong>
              <ul style="margin: 0; padding-left: 18px; font-size: 12.5px">
                <li v-for="ev in ticketTimeline" :key="ev.id">
                  <strong>{{ ev.event }}</strong> — {{ ev.occurred_at }}
                </li>
              </ul>
            </div>

            <div v-if="ticketAttachments.length" style="margin-top: 12px">
              <strong style="display: block; margin-bottom: 8px">Lampiran Bukti Privat:</strong>
              <div style="display: flex; gap: 8px; flex-wrap: wrap">
                <button
                  v-for="(att, idx) in ticketAttachments"
                  :key="att.file_id"
                  type="button"
                  class="nr-btn"
                  :disabled="busy || att.status !== 'clean'"
                  @click="openPhotoEvidence(att.file_id)"
                >
                  {{ t.openPhotoBtn }} #{{ idx + 1 }} ({{ att.status }})
                </button>
              </div>
            </div>

            <div v-if="evidencePreviewUrl" style="margin-top: 14px">
              <img
                :src="evidencePreviewUrl"
                alt="Bukti privat tiket"
                style="
                  max-width: 100%;
                  max-height: 320px;
                  border-radius: 10px;
                  border: 1px solid var(--nr-edge);
                "
              />
            </div>

            <div
              v-if="triageMandate || timelineWriteMandate"
              style="margin-top: 16px; padding-top: 14px; border-top: 1px solid var(--nr-edge)"
            >
              <strong style="display: block; margin-bottom: 10px">{{ t.triageTitle }}</strong>

              <form
                v-if="triageMandate && selectedTicket.state !== 'closed'"
                style="margin-bottom: 12px"
                @submit.prevent="handleTriageTicket"
              >
                <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 8px">
                  <select v-model="triageForm.priority" class="nr-select" style="width: 110px">
                    <option value="P1">P1 (Darurat)</option>
                    <option value="P2">P2 (Penting)</option>
                    <option value="P3">P3 (Terjadwal)</option>
                  </select>
                  <input
                    v-model="triageForm.reason"
                    class="nr-input"
                    style="flex: 1; min-width: 180px"
                    type="text"
                    placeholder="Alasan penetapan prioritas..."
                    required
                  />
                  <button type="submit" class="nr-btn nr-btn-primary" :disabled="busy">
                    Tetapkan Triase
                  </button>
                </div>
              </form>

              <form
                v-if="timelineWriteMandate && selectedTicket.state !== 'closed'"
                style="margin-bottom: 12px"
                @submit.prevent="handleRecordSlaTime"
              >
                <div style="display: flex; gap: 8px; flex-wrap: wrap">
                  <select v-model="slaTimeForm.event" class="nr-select" style="width: 150px">
                    <option value="response">Respons Manusia</option>
                    <option value="arrival">Tiba di Lokasi</option>
                    <option value="restoration">Layanan Pulih</option>
                    <option value="follow_up">Tindak Lanjut</option>
                  </select>
                  <input
                    v-model="slaTimeForm.note"
                    class="nr-input"
                    style="flex: 1; min-width: 160px"
                    type="text"
                    placeholder="Catatan waktu SLA..."
                  />
                  <button type="submit" class="nr-btn" :disabled="busy">Catat Waktu</button>
                </div>
              </form>

              <form
                v-if="triageMandate && selectedTicket.state !== 'closed'"
                @submit.prevent="handleResolveTicket"
              >
                <div style="display: flex; gap: 8px; flex-wrap: wrap">
                  <input
                    v-model="closureReason"
                    class="nr-input"
                    style="flex: 1; min-width: 180px"
                    type="text"
                    placeholder="Ringkasan penyelesaian untuk penutupan tiket..."
                    required
                  />
                  <button type="submit" class="nr-btn" :disabled="busy">Tutup Tiket</button>
                </div>
              </form>
            </div>
          </div>
        </section>
      </div>

      <Stage2Workspace v-if="me" :me="me" :site-id="selectedSiteId" />

      <section
        v-if="assetManageMandate || inboxMandate"
        class="nr-panel"
        style="margin-top: 20px"
      >
        <div class="nr-grid">
          <div v-if="assetManageMandate">
            <div class="nr-row-between" style="margin-bottom: 12px">
              <h2 style="margin: 0; font-size: 18px">{{ t.assetsTitle }}</h2>
              <button type="button" class="nr-btn" :disabled="busy" @click="loadSiteAssets">
                Muat Aset
              </button>
            </div>
            <form style="margin-bottom: 14px" @submit.prevent="handleCreateAsset">
              <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 8px">
                <input
                  v-model="newAssetForm.code"
                  class="nr-input"
                  style="flex: 1; min-width: 130px"
                  type="text"
                  placeholder="Kode unit (mis. AC-01)"
                  required
                />
                <input
                  v-model="newAssetForm.kind"
                  class="nr-input"
                  style="flex: 1; min-width: 130px"
                  type="text"
                  placeholder="Jenis (mis. hvac_split)"
                  required
                />
                <input
                  v-model="newAssetForm.area"
                  class="nr-input"
                  style="flex: 1; min-width: 130px"
                  type="text"
                  placeholder="Area (opsional)"
                />
              </div>
              <button type="submit" class="nr-btn nr-btn-primary" :disabled="busy">
                Daftarkan Unit Aset
              </button>
            </form>
            <ul v-if="siteAssets.length" style="margin: 0; padding-left: 18px; font-size: 13px">
              <li v-for="ast in siteAssets" :key="ast.id">
                <strong>{{ ast.code }}</strong> • {{ ast.kind }}
                {{ ast.area ? '• ' + ast.area : '' }} ({{ ast.state }})
              </li>
            </ul>
          </div>

          <div v-if="inboxMandate">
            <div class="nr-row-between" style="margin-bottom: 12px">
              <h2 style="margin: 0; font-size: 18px">{{ t.inboxTitle }}</h2>
              <button type="button" class="nr-btn" :disabled="busy" @click="loadPendingInbox">
                Periksa Karantina
              </button>
            </div>
            <p style="margin: 0 0 10px; font-size: 12.5px; color: var(--nr-muted)">
              Pengirim belum dikenal ditahan tanpa balasan data lokasi sampai diverifikasi Admin
              Layanan.
            </p>
            <ul v-if="inboxItems.length" style="margin: 0; padding-left: 18px; font-size: 13px">
              <li v-for="(msg, idx) in inboxItems" :key="msg.id">
                Pesan Karantina #{{ idx + 1 }} • <strong>{{ msg.state }}</strong> •
                {{ msg.sent_at }}
              </li>
            </ul>
          </div>
        </div>
      </section>

      <section
        v-if="revokeSessionMandate || withdrawMandateRole"
        class="nr-panel"
        style="margin-top: 20px"
      >
        <h2 style="margin: 0 0 14px; font-size: 18px">{{ t.adminTitle }}</h2>
        <div class="nr-grid">
          <form v-if="revokeSessionMandate" @submit.prevent="handleRevokeSession">
            <label class="nr-field">
              <span>Cabut Sesi Akun (Kode Akun)</span>
              <input v-model="revokeForm.accountId" class="nr-input" type="text" required />
            </label>
            <label class="nr-field">
              <span>Alasan Pencabutan Sesi</span>
              <input v-model="revokeForm.reason" class="nr-input" type="text" required />
            </label>
            <button type="submit" class="nr-btn nr-btn-danger" :disabled="busy">
              Cabut Sesi (AKS01)
            </button>
          </form>

          <form v-if="withdrawMandateRole" @submit.prevent="handleWithdrawMandate">
            <label class="nr-field">
              <span>Tarik Mandat (Kode Mandat)</span>
              <input v-model="withdrawForm.mandateId" class="nr-input" type="text" required />
            </label>
            <label class="nr-field">
              <span>Revisi Dasar</span>
              <input
                v-model.number="withdrawForm.baseRevision"
                class="nr-input"
                type="number"
                min="1"
                required
              />
            </label>
            <label class="nr-field">
              <span>Alasan Penarikan Mandat</span>
              <input v-model="withdrawForm.reason" class="nr-input" type="text" required />
            </label>
            <button type="submit" class="nr-btn nr-btn-danger" :disabled="busy">
              Tarik Mandat (AKS04)
            </button>
          </form>
        </div>
      </section>
    </main>
  </div>
</template>
