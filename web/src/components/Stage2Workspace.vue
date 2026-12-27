<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { ApiFailure } from '../api/client.ts'
import type { Me, Role } from '../api/contract.ts'
import {
  sprint2Client,
  type Offer,
  type Quote,
  type Wallet,
  type Work
} from '../api/sprint2.ts'
import {
  createIndexedDbStorage,
  VisitOutboxEngine,
  type OfflineVisitDraft
} from '../offline/visitOutbox.ts'

const props = defineProps<{
  me: Me
  siteId: string
}>()

const s2Api = sprint2Client()
const outbox = new VisitOutboxEngine(createIndexedDbStorage())

const activeTab = ref<'home' | 'tasks' | 'visits' | 'schedule' | 'profile'>('home')
const busy = ref(false)
const statusNote = ref('')
const errorNote = ref('')

const workOrders = ref<Work[]>([])
const offers = ref<Offer[]>([])
const drafts = ref<OfflineVisitDraft[]>([])

const quoteIdInput = ref('')
const quoteSummary = ref<Quote | null>(null)
const walletIdInput = ref('')
const walletSummary = ref<Wallet | null>(null)

const visitDraftForm = reactive({
  woId: '',
  assignmentId: '',
  baseRevision: 1,
  worklog: ''
})

function findMandate(actions: string[], roles?: string[], siteId?: string): Role | undefined {
  const now = Date.now()
  return props.me.roles.find((r) => {
    const valid = Number.isNaN(Date.parse(r.expires_at)) || Date.parse(r.expires_at) > now
    const matchSite = !siteId || r.site_id === siteId
    const matchRole = !roles || roles.includes(r.code)
    return valid && matchSite && matchRole && actions.includes(r.action)
  })
}

const woListMandate = computed(() =>
  findMandate(['WO01'], ['TP', 'PM', 'SP', 'TK', 'FL', 'SK'], props.siteId)
)
const offerMandate = computed(() => findMandate(['WO02'], ['FL', 'TP'], props.siteId))
const syncMandate = computed(() => findMandate(['POR02'], ['TK', 'FL', 'SP'], props.siteId))
const visitMandate = computed(() =>
  findMandate(['WO03'], ['SP', 'TK', 'FL', 'SK'], props.siteId)
)
const quoteMandate = computed(() =>
  findMandate(['RAB02', 'RAB03', 'RAB04', 'RAB05'], ['OW', 'TP', 'ES', 'FK', 'PK', 'PM'], props.siteId)
)
const walletMandate = computed(() => findMandate(['DEP01'], ['FK', 'OT', 'OW', 'KK']))

const isFieldTech = computed(() =>
  Boolean(woListMandate.value || offerMandate.value || syncMandate.value || visitMandate.value)
)

const hasFinanceView = computed(() => Boolean(quoteMandate.value || walletMandate.value))

const queuedCount = computed(() => drafts.value.filter((d) => d.status === 'queued').length)
const conflictCount = computed(() => drafts.value.filter((d) => d.status === 'conflict_review').length)

function formatIdr(val: number): string {
  return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(val)
}

function showErr(err: unknown) {
  if (err instanceof ApiFailure) {
    errorNote.value = `[${err.status} ${err.code}] ${err.message}`
    return
  }
  errorNote.value = err instanceof Error ? err.message : 'Operasi gagal.'
}

async function refreshDrafts() {
  drafts.value = await outbox.listScoped(props.me.person_id, visitMandate.value?.mandate_id)
}

async function loadWorkOrders() {
  if (!woListMandate.value || !props.siteId) return
  busy.value = true
  errorNote.value = ''
  try {
    const res = await s2Api.workQueue(woListMandate.value.mandate_id, props.siteId)
    workOrders.value = res.items
    statusNote.value = `${res.items.length} perintah kerja dimuat.`
  } catch (e) {
    showErr(e)
  } finally {
    busy.value = false
  }
}

async function loadOffers() {
  if (!offerMandate.value) return
  busy.value = true
  errorNote.value = ''
  try {
    const res = await s2Api.myOffers(offerMandate.value.mandate_id)
    offers.value = res.items
    statusNote.value = `${res.items.length} penawaran dimuat.`
  } catch (e) {
    showErr(e)
  } finally {
    busy.value = false
  }
}

async function handleAnswerOffer(offer: Offer, decision: 'accept' | 'decline') {
  if (!offerMandate.value) return
  busy.value = true
  errorNote.value = ''
  try {
    await s2Api.answerOffer(offerMandate.value.mandate_id, crypto.randomUUID(), offer.id, {
      base_revision: offer.revision,
      decision
    })
    statusNote.value = decision === 'accept' ? 'Penawaran diterima.' : 'Penawaran ditolak.'
    await loadOffers()
  } catch (e) {
    showErr(e)
  } finally {
    busy.value = false
  }
}

async function saveOfflineDraft() {
  if (!visitMandate.value) return
  errorNote.value = ''
  try {
    await outbox.enqueueDraft({
      personId: props.me.person_id,
      mandateId: visitMandate.value.mandate_id,
      woId: visitDraftForm.woId.trim(),
      assignmentId: visitDraftForm.assignmentId.trim(),
      baseRevision: visitDraftForm.baseRevision,
      arrivedAt: new Date().toISOString(),
      worklog: visitDraftForm.worklog.trim()
    })
    visitDraftForm.worklog = ''
    statusNote.value = 'Draf kunjungan tersimpan di IndexedDB perangkat.'
    await refreshDrafts()
  } catch (e) {
    showErr(e)
  }
}

async function syncFieldAndOutbox() {
  busy.value = true
  errorNote.value = ''
  try {
    if (syncMandate.value) {
      const pulled = await s2Api.syncPull(syncMandate.value.mandate_id)
      workOrders.value = pulled.tasks
      const locked = await outbox.applySyncPull(props.me.person_id, pulled)
      if (locked > 0) {
        statusNote.value = `${locked} draf dikunci karena penugasan WO dicabut (U24).`
      }
    }
    if (visitMandate.value) {
      const res = await outbox.syncAll(props.me.person_id, visitMandate.value.mandate_id, {
        saveVisit: (m, k, w, b) => s2Api.saveVisit(m, k, w, b)
      })
      statusNote.value = `Sinkronisasi selesai: ${res.synced} berhasil, ${res.conflicts} konflik tinjauan, ${res.skippedLocked} terkunci, ${res.failed} tertunda.`
    }
    await refreshDrafts()
  } catch (e) {
    showErr(e)
  } finally {
    busy.value = false
  }
}

async function lookupQuote() {
  if (!quoteMandate.value || !quoteIdInput.value.trim()) return
  busy.value = true
  errorNote.value = ''
  try {
    quoteSummary.value = await s2Api.getQuote(quoteMandate.value.mandate_id, quoteIdInput.value.trim())
    statusNote.value = 'Ringkasan RAB berhasil dimuat (tanpa biaya internal RAP).'
  } catch (e) {
    showErr(e)
  } finally {
    busy.value = false
  }
}

async function lookupWallet() {
  if (!walletMandate.value || !walletIdInput.value.trim()) return
  busy.value = true
  errorNote.value = ''
  try {
    walletSummary.value = await s2Api.walletSummary(walletMandate.value.mandate_id, walletIdInput.value.trim())
    statusNote.value = 'Saldo dompet deposit kontrak berhasil dimuat.'
  } catch (e) {
    showErr(e)
  } finally {
    busy.value = false
  }
}

watch(
  () => [props.siteId, props.me.person_id],
  () => {
    void refreshDrafts()
  },
  { immediate: true }
)
</script>

<template>
  <section v-if="isFieldTech || hasFinanceView" class="nr-panel" style="margin-top: 20px">
    <div class="nr-row-between" style="margin-bottom: 12px; flex-wrap: wrap; gap: 8px">
      <h2 style="margin: 0; font-size: 18px">Ruang Kerja Tahap 2 • Perintah Kerja, RAB &amp; Deposit</h2>
      <div v-if="isFieldTech" style="display: flex; gap: 6px; flex-wrap: wrap">
        <button type="button" class="nr-btn" :class="{ 'nr-btn-primary': activeTab === 'home' }" @click="activeTab = 'home'">
          Beranda
        </button>
        <button type="button" class="nr-btn" :class="{ 'nr-btn-primary': activeTab === 'tasks' }" @click="activeTab = 'tasks'">
          Tugas ({{ workOrders.length }})
        </button>
        <button type="button" class="nr-btn" :class="{ 'nr-btn-primary': activeTab === 'visits' }" @click="activeTab = 'visits'">
          Kunjungan ({{ queuedCount }})
        </button>
        <button type="button" class="nr-btn" :class="{ 'nr-btn-primary': activeTab === 'schedule' }" @click="activeTab = 'schedule'">
          Jadwal
        </button>
        <button type="button" class="nr-btn" :class="{ 'nr-btn-primary': activeTab === 'profile' }" @click="activeTab = 'profile'">
          Profil
        </button>
      </div>
    </div>

    <div v-if="errorNote" class="nr-alert nr-alert-error" style="margin-bottom: 10px">
      {{ errorNote }}
    </div>
    <div v-if="statusNote" class="nr-alert nr-alert-info" style="margin-bottom: 10px">
      {{ statusNote }}
    </div>

    <div v-if="isFieldTech">
      <div v-if="activeTab === 'home'" style="display: flex; gap: 12px; flex-wrap: wrap; align-items: center">
        <div class="nr-badge nr-status-reported">Draf Luring: {{ queuedCount }}</div>
        <div v-if="conflictCount" class="nr-badge nr-status-quarantine">Perlu Tinjauan: {{ conflictCount }}</div>
        <button type="button" class="nr-btn nr-btn-primary" :disabled="busy" @click="syncFieldAndOutbox">
          Tarik &amp; Sinkronkan Draf Luring
        </button>
        <button v-if="woListMandate" type="button" class="nr-btn" :disabled="busy" @click="loadWorkOrders">
          Muat Antrean WO
        </button>
        <button v-if="offerMandate" type="button" class="nr-btn" :disabled="busy" @click="loadOffers">
          Muat Tawaran Kerja
        </button>
      </div>

      <div v-if="activeTab === 'tasks'">
        <div style="margin-bottom: 10px; display: flex; gap: 8px">
          <button v-if="woListMandate" type="button" class="nr-btn" :disabled="busy" @click="loadWorkOrders">
            Segarkan Daftar WO
          </button>
        </div>
        <ul v-if="workOrders.length" style="margin: 0; padding-left: 18px; font-size: 13px">
          <li v-for="wo in workOrders" :key="wo.id">
            <strong>{{ wo.number }}</strong> — {{ wo.scope }} ({{ wo.state }}, Rev {{ wo.revision }})
          </li>
        </ul>
        <p v-else style="color: var(--nr-muted); font-size: 13px; margin: 0">
          Belum ada perintah kerja dimuat untuk lokasi ini.
        </p>
      </div>

      <div v-if="activeTab === 'visits'">
        <form v-if="visitMandate" style="margin-bottom: 14px" @submit.prevent="saveOfflineDraft">
          <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 8px; margin-bottom: 8px">
            <input v-model="visitDraftForm.woId" class="nr-input" type="text" placeholder="ID Perintah Kerja (UUID)" required />
            <input v-model="visitDraftForm.assignmentId" class="nr-input" type="text" placeholder="ID Penugasan (UUID)" required />
            <input v-model.number="visitDraftForm.baseRevision" class="nr-input" type="number" min="1" placeholder="Revisi Dasar" required />
          </div>
          <textarea
            v-model="visitDraftForm.worklog"
            class="nr-textarea"
            rows="2"
            placeholder="Catatan hasil kunjungan lapangan (tersimpan luring di IndexedDB)..."
            required
          />
          <div style="display: flex; gap: 8px; margin-top: 8px; flex-wrap: wrap">
            <button type="submit" class="nr-btn nr-btn-primary" :disabled="busy">Simpan Draf Luring</button>
            <button type="button" class="nr-btn" :disabled="busy" @click="syncFieldAndOutbox">
              Kirim Antrean (Single-Flight)
            </button>
          </div>
        </form>

        <ul v-if="drafts.length" style="margin: 0; padding-left: 18px; font-size: 12.5px">
          <li v-for="d in drafts" :key="d.id">
            <strong>[{{ d.status }}]</strong> WO {{ d.woId.slice(0, 8) }} — {{ d.payload.worklog }}
            <span v-if="d.lastError" style="color: #b42318">({{ d.lastError }})</span>
          </li>
        </ul>
      </div>

      <div v-if="activeTab === 'schedule'">
        <div v-if="offers.length" style="display: grid; gap: 8px">
          <div v-for="off in offers" :key="off.id" class="nr-ticket-card" style="cursor: default">
            <div class="nr-row-between">
              <strong>{{ off.scope }}</strong>
              <span class="nr-badge nr-status-reported">{{ off.state }}</span>
            </div>
            <small>Imbalan: {{ formatIdr(off.own_fee_idr) }} • Batas: {{ off.expires_at }}</small>
            <div v-if="off.state === 'offered'" style="display: flex; gap: 8px; margin-top: 6px">
              <button type="button" class="nr-btn nr-btn-primary" :disabled="busy" @click="handleAnswerOffer(off, 'accept')">
                Terima
              </button>
              <button type="button" class="nr-btn" :disabled="busy" @click="handleAnswerOffer(off, 'decline')">
                Tolak
              </button>
            </div>
          </div>
        </div>
        <p v-else style="color: var(--nr-muted); font-size: 13px; margin: 0">
          Tidak ada tawaran penjadwalan terbuka.
        </p>
      </div>

      <div v-if="activeTab === 'profile'" style="font-size: 13px">
        <p style="margin: 4px 0"><strong>ID Personel:</strong> {{ me.person_id }}</p>
        <p style="margin: 4px 0"><strong>Mode Penyimpanan Luring:</strong> IndexedDB terisolasi per akun &amp; mandat</p>
      </div>
    </div>

    <div
      v-if="hasFinanceView"
      class="nr-grid"
      :style="isFieldTech ? 'margin-top: 16px; padding-top: 14px; border-top: 1px solid var(--nr-edge)' : ''"
    >
      <div v-if="quoteMandate">
        <h3 style="margin: 0 0 8px; font-size: 15px">Ringkasan RAB (Tanpa RAP Internal)</h3>
        <form style="display: flex; gap: 8px; margin-bottom: 8px" @submit.prevent="lookupQuote">
          <input v-model="quoteIdInput" class="nr-input" type="text" placeholder="UUID RAB..." required />
          <button type="submit" class="nr-btn" :disabled="busy">Lihat RAB</button>
        </form>
        <div v-if="quoteSummary" style="font-size: 13px">
          <p style="margin: 2px 0"><strong>Status:</strong> {{ quoteSummary.state }} (Rev {{ quoteSummary.revision }})</p>
          <p style="margin: 2px 0"><strong>Dasar Biaya:</strong> {{ formatIdr(quoteSummary.basis_idr) }}</p>
          <p style="margin: 2px 0"><strong>Fee Pengelolaan:</strong> {{ formatIdr(quoteSummary.fee_idr) }}</p>
          <p style="margin: 2px 0"><strong>Total RAB:</strong> {{ formatIdr(quoteSummary.amount_idr) }}</p>
        </div>
      </div>

      <div v-if="walletMandate">
        <h3 style="margin: 0 0 8px; font-size: 15px">Saldo Dompet Deposit Kontrak</h3>
        <form style="display: flex; gap: 8px; margin-bottom: 8px" @submit.prevent="lookupWallet">
          <input v-model="walletIdInput" class="nr-input" type="text" placeholder="UUID Dompet Deposit..." required />
          <button type="submit" class="nr-btn" :disabled="busy">Cek Saldo</button>
        </form>
        <div v-if="walletSummary" style="font-size: 13px">
          <p style="margin: 2px 0"><strong>Saldo Buku:</strong> {{ formatIdr(walletSummary.book_idr) }}</p>
          <p style="margin: 2px 0"><strong>Dana Dicadangkan:</strong> {{ formatIdr(walletSummary.held_idr) }}</p>
          <p style="margin: 2px 0"><strong>Saldo Tersedia:</strong> {{ formatIdr(walletSummary.available_idr) }}</p>
        </div>
      </div>
    </div>
  </section>
</template>
