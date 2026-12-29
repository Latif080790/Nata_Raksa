// Antrean Draf Kunjungan Luring Berbasis IndexedDB (NFB01–NFB03, E03, U22, U24)
// Menjamin:
// 1. Isolasi penuh per (personId, mandateId, woId) agar data tidak bocor antar akun/mandat.
// 2. device_op UUID bersifat kekal per draf dan tidak pernah dibuat ulang saat retry (E03).
// 3. Kunci single-flight mencegah pengiriman ganda saat tombol sinkronisasi diketuk berulang.
// 4. Konflik revisi server (state: 'pending_review') ditandai 'conflict_review' tanpa menimpa data (U22).
// 5. syncPull() yang memuat revoked_ids langsung mengunci draf lokal terkait (U24).
import { openDB, type DBSchema, type IDBPDatabase } from 'idb'
import type { SaveVisitInput, SyncPayload, Visit } from '../api/sprint2.ts'

export type DraftStatus = 'queued' | 'synced' | 'conflict_review' | 'revoked_locked' | 'mandate_revoked_locked'

export type OfflineVisitDraft = {
  id: string
  personId: string
  mandateId: string
  woId: string
  deviceOp: string
  payload: SaveVisitInput
  status: DraftStatus
  createdAt: string
  lastError?: string
  serverVisitId?: string
}

export interface OutboxStorage {
  getAll(): Promise<OfflineVisitDraft[]>
  put(draft: OfflineVisitDraft): Promise<void>
  deleteByPerson(personId: string): Promise<void>
}

interface OutboxSchema extends DBSchema {
  drafts: {
    key: string
    value: OfflineVisitDraft
    indexes: {
      'by-person': string
    }
  }
}

export function createIndexedDbStorage(dbName = 'nr-field-outbox-v1'): OutboxStorage {
  let dbPromise: Promise<IDBPDatabase<OutboxSchema>> | null = null

  function getDb() {
    if (!dbPromise) {
      dbPromise = openDB<OutboxSchema>(dbName, 1, {
        upgrade(db) {
          const store = db.createObjectStore('drafts', { keyPath: 'id' })
          store.createIndex('by-person', 'personId')
        }
      })
    }
    return dbPromise
  }

  return {
    async getAll() {
      const db = await getDb()
      return db.getAll('drafts')
    },
    async put(draft) {
      const db = await getDb()
      await db.put('drafts', draft)
    },
    async deleteByPerson(personId) {
      const db = await getDb()
      const tx = db.transaction('drafts', 'readwrite')
      const idx = tx.store.index('by-person')
      let cursor = await idx.openCursor(personId)
      while (cursor) {
        await cursor.delete()
        cursor = await cursor.continue()
      }
      await tx.done
    }
  }
}

export function createMemoryOutboxStorage(): OutboxStorage {
  const map = new Map<string, OfflineVisitDraft>()
  return {
    async getAll() {
      return Array.from(map.values()).map((d) => ({ ...d, payload: { ...d.payload } }))
    },
    async put(draft) {
      map.set(draft.id, { ...draft, payload: { ...draft.payload } })
    },
    async deleteByPerson(personId) {
      for (const [k, v] of map.entries()) {
        if (v.personId === personId) map.delete(k)
      }
    }
  }
}

export type SyncTransport = {
  saveVisit: (
    mandateId: string,
    idempotencyKey: string,
    woId: string,
    body: SaveVisitInput
  ) => Promise<Visit>
}

function isAuthorizationRevocation(error: unknown): boolean {
  if (!error || typeof error !== 'object') return false
  const candidate = error as { status?: unknown; code?: unknown }
  return candidate.status === 401 || candidate.status === 403 ||
    candidate.code === 'MANDATE_REVOKED' || candidate.code === 'MANDATE_EXPIRED'
}


export type SyncSummary = {
  attempted: number
  synced: number
  conflicts: number
  skippedLocked: number
  failed: number
}

export class VisitOutboxEngine {
  private readonly inFlight = new Map<string, Promise<SyncSummary>>()

  constructor(private readonly storage: OutboxStorage) {}

  async enqueueDraft(input: {
    personId: string
    mandateId: string
    woId: string
    assignmentId: string
    baseRevision: number
    arrivedAt: string
    worklog: string
    proofIds?: string[]
  }): Promise<OfflineVisitDraft> {
    const deviceOp = crypto.randomUUID()
    const draft: OfflineVisitDraft = {
      id: `${input.personId}:${input.mandateId}:${input.woId}:${deviceOp}`,
      personId: input.personId,
      mandateId: input.mandateId,
      woId: input.woId,
      deviceOp,
      status: 'queued',
      createdAt: new Date().toISOString(),
      payload: {
        base_revision: input.baseRevision,
        assignment_id: input.assignmentId,
        device_op: deviceOp,
        arrived_at: input.arrivedAt,
        worklog: input.worklog,
        ...(input.proofIds?.length ? { proof_ids: [...input.proofIds] } : {})
      }
    }
    await this.storage.put(draft)
    return draft
  }

  async listScoped(personId: string, mandateId?: string): Promise<OfflineVisitDraft[]> {
    const all = await this.storage.getAll()
    return all
      .filter((d) => d.personId === personId && (!mandateId || d.mandateId === mandateId))
      .sort((a, b) => a.createdAt.localeCompare(b.createdAt))
  }

  async applySyncPull(personId: string, payload: SyncPayload): Promise<number> {
    if (!payload.revoked_ids.length) return 0
    const revokedSet = new Set(payload.revoked_ids.map((id) => id.toLowerCase()))
    const scoped = await this.listScoped(personId)
    let lockedCount = 0
    for (const draft of scoped) {
      if (revokedSet.has(draft.woId.toLowerCase()) && draft.status !== 'revoked_locked') {
        await this.storage.put({
          ...draft,
          status: 'revoked_locked',
          lastError: 'Penugasan WO ini telah dicabut oleh server (U24).'
        })
        lockedCount++
      }
    }
    return lockedCount
  }

  async lockMandate(personId: string, mandateId: string, reason = 'Mandat telah dicabut atau kedaluwarsa oleh server.'): Promise<number> {
    const scoped = await this.listScoped(personId, mandateId)
    let lockedCount = 0
    for (const draft of scoped) {
      if (draft.status === 'queued') {
        await this.storage.put({ ...draft, status: 'mandate_revoked_locked', lastError: reason })
        lockedCount++
      }
    }
    return lockedCount
  }
  syncAll(personId: string, mandateId: string, transport: SyncTransport): Promise<SyncSummary> {
    const lockKey = `${personId}:${mandateId}`
    const existing = this.inFlight.get(lockKey)
    if (existing) {
      return existing
    }

    const job = this.runSync(personId, mandateId, transport).finally(() => {
      this.inFlight.delete(lockKey)
    })
    this.inFlight.set(lockKey, job)
    return job
  }

  private async runSync(
    personId: string,
    mandateId: string,
    transport: SyncTransport
  ): Promise<SyncSummary> {
    const summary: SyncSummary = {
      attempted: 0,
      synced: 0,
      conflicts: 0,
      skippedLocked: 0,
      failed: 0
    }
    const drafts = await this.listScoped(personId, mandateId)
    for (const draft of drafts) {
      if (draft.status === 'revoked_locked' || draft.status === 'mandate_revoked_locked') {
        summary.skippedLocked++
        continue
      }
      if (draft.status !== 'queued') {
        continue
      }
      summary.attempted++
      try {
        // Satu draf per permintaan HTTP menggunakan device_op kekal sebagai Idempotency-Key (E03)
        const visit = await transport.saveVisit(
          draft.mandateId,
          draft.deviceOp,
          draft.woId,
          draft.payload
        )
        if (visit.state === 'pending_review') {
          await this.storage.put({
            ...draft,
            status: 'conflict_review',
            serverVisitId: visit.id,
            lastError: 'Perubahan berbenturan dengan revisi server terbaru (U22).'
          })
          summary.conflicts++
        } else {
          await this.storage.put({
            ...draft,
            status: 'synced',
            serverVisitId: visit.id,
            lastError: undefined
          })
          summary.synced++
        }
      } catch (err) {
        if (isAuthorizationRevocation(err)) {
          await this.storage.put({
            ...draft,
            status: 'mandate_revoked_locked',
            lastError: 'Mandat ditolak server; draf dikunci dan tidak akan dikirim ulang.'
          })
          summary.skippedLocked++
        } else {
          await this.storage.put({
            ...draft,
            lastError: err instanceof Error ? err.message : 'Gagal menyinkronkan draf.'
          })
          summary.failed++
        }
      }
    }
    return summary
  }

  async wipeUserScope(personId: string): Promise<void> {
    await this.storage.deleteByPerson(personId)
  }
}
