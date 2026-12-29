import { describe, expect, it } from 'vitest'
import { sprint2Operations } from '../src/api/sprint2.ts'
import {
  createMemoryOutboxStorage,
  VisitOutboxEngine
} from '../src/offline/visitOutbox.ts'

describe('Stage 2 API Parity & Offline-First Outbox Engine', () => {
  it('registers all 49 Stage 2 operations cleanly matching OpenAPI v1.0.0', () => {
    expect(Object.keys(sprint2Operations)).toHaveLength(49)
    expect(sprint2Operations.workQueue.path).toBe('/api/v1/work-orders')
    expect(sprint2Operations.syncPull.path).toBe('/api/v1/field/sync')
    expect(sprint2Operations.saveVisit.path).toBe('/api/v1/work-orders/{woId}/visits')
    expect(sprint2Operations.draftQuote.path).toBe('/api/v1/work-orders/{woId}/quotes')
    expect(sprint2Operations.reserveFunds.path).toBe('/api/v1/wallets/{walletId}/reservations')
    expect(sprint2Operations.settleFunds.path).toBe('/api/v1/wallets/{walletId}/settlements')
    expect(sprint2Operations.closePeriod.path).toBe('/api/v1/reconciliations/{reconciliationId}/close')
  })

  it('sends strictly 3 HTTP calls on double concurrent sync for 3 drafts (E03 single-flight + immutable device_op)', async () => {
    const outbox = new VisitOutboxEngine(createMemoryOutboxStorage())
    const personId = '10000000-1111-4222-8333-000000000008'
    const mandateId = '32000000-1111-4222-8333-000000000022'
    const woId = '90000000-1111-4222-8333-000000000001'
    const assignId = '91000000-1111-4222-8333-000000000001'

    const d1 = await outbox.enqueueDraft({
      personId,
      mandateId,
      woId,
      assignmentId: assignId,
      baseRevision: 3,
      arrivedAt: '2026-12-27T09:00:00Z',
      worklog: 'Draf 1'
    })
    const d2 = await outbox.enqueueDraft({
      personId,
      mandateId,
      woId,
      assignmentId: assignId,
      baseRevision: 3,
      arrivedAt: '2026-12-27T09:15:00Z',
      worklog: 'Draf 2'
    })
    const d3 = await outbox.enqueueDraft({
      personId,
      mandateId,
      woId,
      assignmentId: assignId,
      baseRevision: 3,
      arrivedAt: '2026-12-27T09:30:00Z',
      worklog: 'Draf 3'
    })

    const calls: string[] = []
    const transport = {
      async saveVisit(_m: string, key: string, w: string, body: { device_op: string }) {
        expect(key).toBe(body.device_op)
        calls.push(key)
        await new Promise((r) => setTimeout(r, 15))
        return {
          id: crypto.randomUUID(),
          wo_id: w,
          device_op: key,
          revision: 4,
          state: 'recorded' as const
        }
      }
    }

    const [s1, s2] = await Promise.all([
      outbox.syncAll(personId, mandateId, transport),
      outbox.syncAll(personId, mandateId, transport)
    ])

    expect(calls).toHaveLength(3)
    expect(new Set(calls)).toEqual(new Set([d1.deviceOp, d2.deviceOp, d3.deviceOp]))
    expect(s1.synced).toBe(3)
    expect(s2.synced).toBe(3)
  })

  it('marks draft conflict_review on server pending_review without overwriting (U22)', async () => {
    const outbox = new VisitOutboxEngine(createMemoryOutboxStorage())
    const personId = '10000000-1111-4222-8333-000000000008'
    const mandateId = '32000000-1111-4222-8333-000000000022'

    await outbox.enqueueDraft({
      personId,
      mandateId,
      woId: '90000000-1111-4222-8333-000000000002',
      assignmentId: '91000000-1111-4222-8333-000000000002',
      baseRevision: 1,
      arrivedAt: '2026-12-27T10:00:00Z',
      worklog: 'Draf bentrok revisi'
    })

    const res = await outbox.syncAll(personId, mandateId, {
      async saveVisit(_m, key, w) {
        return {
          id: crypto.randomUUID(),
          wo_id: w,
          device_op: key,
          revision: 5,
          state: 'pending_review'
        }
      }
    })

    expect(res.conflicts).toBe(1)
    const saved = await outbox.listScoped(personId, mandateId)
    expect(saved[0].status).toBe('conflict_review')
  })

  it('locks drafts on revoked_ids from syncPull and enforces cross-user isolation (U24)', async () => {
    const outbox = new VisitOutboxEngine(createMemoryOutboxStorage())
    const personA = '10000000-1111-4222-8333-000000000008'
    const personB = '10000000-1111-4222-8333-000000000009'
    const mandateA = '32000000-1111-4222-8333-000000000022'
    const mandateB = '32000000-1111-4222-8333-000000000033'
    const revokedWo = '90000000-1111-4222-8333-000000000009'

    await outbox.enqueueDraft({
      personId: personA,
      mandateId: mandateA,
      woId: revokedWo,
      assignmentId: '91000000-1111-4222-8333-000000000009',
      baseRevision: 3,
      arrivedAt: '2026-12-27T11:00:00Z',
      worklog: 'Draf milik teknisi A'
    })

    expect(await outbox.listScoped(personB, mandateB)).toHaveLength(0)

    const locked = await outbox.applySyncPull(personA, {
      synced_at: '2026-12-27T11:05:00Z',
      tasks: [],
      revoked_ids: [revokedWo]
    })
    expect(locked).toBe(1)

    let httpCalls = 0
    const res = await outbox.syncAll(personA, mandateA, {
      async saveVisit(_m, key, w) {
        httpCalls++
        return { id: crypto.randomUUID(), wo_id: w, device_op: key, revision: 4, state: 'recorded' }
      }
    })
    expect(httpCalls).toBe(0)
    expect(res.skippedLocked).toBe(1)
  })

  it('locks the whole mandate after an authorization denial and never replays the draft', async () => {
    const outbox = new VisitOutboxEngine(createMemoryOutboxStorage())
    const personId = '10000000-1111-4222-8333-000000000008'
    const mandateId = '32000000-1111-4222-8333-000000000022'

    const draft = await outbox.enqueueDraft({
      personId,
      mandateId,
      woId: '90000000-1111-4222-8333-000000000010',
      assignmentId: '91000000-1111-4222-8333-000000000010',
      baseRevision: 3,
      arrivedAt: '2026-12-27T12:00:00Z',
      worklog: 'Draf mandat dicabut'
    })

    let calls = 0
    const denied = Object.assign(new Error('Mandat dicabut'), { status: 403, code: 'MANDATE_REVOKED' })
    const first = await outbox.syncAll(personId, mandateId, {
      async saveVisit() {
        calls++
        throw denied
      }
    })

    expect(calls).toBe(1)
    expect(first.attempted).toBe(1)
    expect(first.skippedLocked).toBe(1)
    expect((await outbox.listScoped(personId, mandateId))[0]).toMatchObject({
      id: draft.id,
      deviceOp: draft.deviceOp,
      status: 'mandate_revoked_locked'
    })

    const second = await outbox.syncAll(personId, mandateId, {
      async saveVisit() {
        calls++
        return { id: crypto.randomUUID(), wo_id: draft.woId, device_op: draft.deviceOp, revision: 4, state: 'recorded' }
      }
    })
    expect(calls).toBe(1)
    expect(second.attempted).toBe(0)
    expect(second.skippedLocked).toBe(1)
  })
})