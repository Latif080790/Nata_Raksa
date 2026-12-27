// Adaptor Kontrak OpenAPI v1.0.0 Tahap 1 (Sprint 1: Clients, Assets, Service & SLA).
// Menjaga web/src/api/contract.ts dan web/src/api/client.ts tetap utuh 100%.
import { ApiFailure } from './client.ts'
import type { Problem, Record as ResultRecord, Ticket } from './contract.ts'

export const sprint1Operations = {
  // Clients: KLI01, KLI02, KLI03
  sites: {
    method: 'GET',
    path: '/api/v1/sites',
    status: 200,
    headers: ['X-Mandate-Id']
  },
  createSite: {
    method: 'POST',
    path: '/api/v1/sites',
    status: 201,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  verifySite: {
    method: 'POST',
    path: '/api/v1/sites/{siteId}/verification',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  contractTerms: {
    method: 'GET',
    path: '/api/v1/contracts/{contractId}/versions',
    status: 200,
    headers: ['X-Mandate-Id']
  },
  createTerms: {
    method: 'POST',
    path: '/api/v1/contracts/{contractId}/versions',
    status: 201,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  signTerms: {
    method: 'POST',
    path: '/api/v1/terms/{termsId}/signatures',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  createOrder: {
    method: 'POST',
    path: '/api/v1/orders',
    status: 201,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  acceptOrder: {
    method: 'POST',
    path: '/api/v1/orders/{orderId}/acceptance',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },

  // Assets: AUD01–AUD05 & AST01–AST04
  survey: {
    method: 'POST',
    path: '/api/v1/surveys',
    status: 201,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  addFinding: {
    method: 'POST',
    path: '/api/v1/surveys/{surveyId}/findings',
    status: 201,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  releaseSurvey: {
    method: 'POST',
    path: '/api/v1/surveys/{surveyId}/release',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  retest: {
    method: 'POST',
    path: '/api/v1/findings/{findingId}/retests',
    status: 201,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  inspectRetest: {
    method: 'POST',
    path: '/api/v1/retests/{retestId}/decision',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  handover: {
    method: 'POST',
    path: '/api/v1/handovers',
    status: 201,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  signHandover: {
    method: 'POST',
    path: '/api/v1/handovers/{handoverId}/signatures',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  startCoverage: {
    method: 'POST',
    path: '/api/v1/coverage/{coverageId}/activation',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  assetList: {
    method: 'GET',
    path: '/api/v1/assets',
    status: 200,
    headers: ['X-Mandate-Id']
  },
  createAsset: {
    method: 'POST',
    path: '/api/v1/assets',
    status: 201,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  scanAsset: {
    method: 'GET',
    path: '/api/v1/asset-lookup',
    status: 200,
    headers: ['X-Mandate-Id']
  },
  schedule: {
    method: 'POST',
    path: '/api/v1/schedules',
    status: 201,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  confirmSchedule: {
    method: 'POST',
    path: '/api/v1/schedules/{scheduleId}/approval',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  maintenance: {
    method: 'POST',
    path: '/api/v1/schedules/{scheduleId}/checks',
    status: 201,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  reviewMaintenance: {
    method: 'POST',
    path: '/api/v1/schedules/{scheduleId}/decisions',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },

  // Service & SLA: TIK02–TIK05 & SLA01–SLA05
  pendingMessages: {
    method: 'GET',
    path: '/api/v1/inbox',
    status: 200,
    headers: ['X-Mandate-Id']
  },
  verifySender: {
    method: 'POST',
    path: '/api/v1/inbox/{messageId}/verification',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  mergeTickets: {
    method: 'POST',
    path: '/api/v1/tickets/{ticketId}/merges',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  retryMessage: {
    method: 'POST',
    path: '/api/v1/outbox/{eventId}/retries',
    status: 202,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  triage: {
    method: 'POST',
    path: '/api/v1/tickets/{ticketId}/triage',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  resolveTicket: {
    method: 'POST',
    path: '/api/v1/tickets/{ticketId}/closure',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  approveSla: {
    method: 'POST',
    path: '/api/v1/terms/{termsId}/sla-decisions',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  recordTime: {
    method: 'POST',
    path: '/api/v1/tickets/{ticketId}/timeline',
    status: 201,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  timeline: {
    method: 'GET',
    path: '/api/v1/tickets/{ticketId}/timeline',
    status: 200,
    headers: ['X-Mandate-Id']
  },
  pause: {
    method: 'POST',
    path: '/api/v1/tickets/{ticketId}/pauses',
    status: 201,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  reviewPause: {
    method: 'POST',
    path: '/api/v1/pauses/{pauseId}/decision',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  escalate: {
    method: 'POST',
    path: '/api/v1/tickets/{ticketId}/escalations',
    status: 202,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  claimWarranty: {
    method: 'POST',
    path: '/api/v1/tickets/{ticketId}/warranty-claims',
    status: 201,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  },
  warrantyDecision: {
    method: 'POST',
    path: '/api/v1/warranty-claims/{claimId}/decision',
    status: 200,
    headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key']
  }
} as const

export type Site = {
  id: string
  name: string
  zone: string
  timezone: string
  locale: 'id_ID' | 'en_US'
  revision?: number
}

export type SitePage = {
  items: Site[]
  next_cursor?: string
}

export type CreateSiteInput = {
  client_id: string
  branch_id: string
  name: string
  code: string
  address: string
  zone: string
  timezone: string
  locale: 'id_ID' | 'en_US'
  contact: { channel: 'email' | 'whatsapp'; value: string }
  access_hours: string
}

export type Terms = {
  id: string
  revision: number
  starts_on: string
  ends_on?: string
  state: string
}

export type TermsPage = {
  items: Terms[]
  next_cursor?: string
}

export type Asset = {
  id: string
  site_id: string
  code: string
  kind: string
  area?: string
  state: string
}

export type AssetPage = {
  items: Asset[]
  next_cursor?: string
}

export type CreateAssetInput = {
  site_id: string
  code: string
  kind: string
  area?: string
  serial_number?: string
  photo_id?: string
  replaces_id?: string
}

export type InboxItem = {
  id: string
  state: string
  sent_at: string
}

export type InboxPage = {
  items: InboxItem[]
  next_cursor?: string
}

export type TriageInput = {
  base_revision: number
  priority: 'P1' | 'P2' | 'P3'
  pic_id: string
  reason: string
  inspection_needed: boolean
}

export type ResolveTicketInput = {
  base_revision: number
  reason: string
}

export type RecordTimeInput = {
  event: 'response' | 'arrival' | 'restoration' | 'follow_up'
  occurred_at: string
  note?: string
}

export type TimelineItem = {
  id: string
  event: string
  occurred_at: string
}

export type TimelinePage = {
  items: TimelineItem[]
  next_cursor?: string
}

export type PauseInput = {
  clock: 'response' | 'completion'
  started_at: string
  ended_at?: string
  reason: string
  proof_id: string
}

export type TaskResult = {
  job_id: string
  state: 'queued' | 'processing' | 'completed' | 'failed'
}

export type ClaimResult = {
  id: string
  state: string
  revision: number
}

type Sprint1Op = keyof typeof sprint1Operations
type CallOptions = {
  id?: string
  mandate: string
  key?: string
  body?: object
  query?: string
}

const assertUuid = (value?: string): string => {
  if (!value || !/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i.test(value)) {
    throw new Error('UUID diperlukan')
  }
  return value
}

function readCookieToken(): string | undefined {
  return document.cookie
    .split(/;\s*/)
    .find((item) => item.startsWith('XSRF-TOKEN='))
    ?.slice(11)
}

export function sprint1Client(
  send: typeof fetch = globalThis.fetch.bind(globalThis),
  readToken: () => string | undefined = readCookieToken
) {
  let generation = 0
  const reset = () => {
    generation++
  }

  async function call<T>(name: Sprint1Op, opt: CallOptions): Promise<T> {
    const start = generation
    const spec = sprint1Operations[name]
    const path =
      spec.path.replace(/\{\w+\}/g, () => assertUuid(opt.id)) + (opt.query ? '?' + opt.query : '')
    const headers = new Headers({
      Accept: 'application/json, application/problem+json'
    })

    for (const h of spec.headers) {
      if (h === 'X-XSRF-TOKEN') {
        const value = readToken()
        if (!value) throw new Error('Ambil cookie CSRF dahulu')
        headers.set(h, decodeURIComponent(value))
      } else {
        headers.set(h, assertUuid(h === 'X-Mandate-Id' ? opt.mandate : opt.key))
      }
    }

    let body: BodyInit | undefined
    if (opt.body) {
      headers.set('Content-Type', 'application/json')
      body = JSON.stringify(opt.body)
    }

    const response = await send(path, {
      method: spec.method,
      mode: 'same-origin',
      credentials: 'same-origin',
      redirect: 'error',
      cache: 'no-store',
      headers,
      body
    })

    const check = () => {
      if (generation !== start) throw new Error('Konteks telah berganti')
    }
    check()

    const mime = response.headers.get('content-type')?.split(';')[0].trim().toLowerCase()
    if (response.status !== spec.status) {
      const problem: Partial<Problem> =
        mime === 'application/problem+json' ? await response.json().catch(() => ({})) : {}
      check()
      if (response.status === 401) reset()
      throw new ApiFailure(response.status, problem)
    }

    if (mime !== 'application/json') throw new ApiFailure(response.status)
    const result = await response.json()
    check()
    return result as T
  }

  return {
    reset,
    sites: (mandate: string, cursor?: string, limit?: number) => {
      const p = new URLSearchParams()
      if (cursor) p.set('cursor', cursor)
      if (limit !== undefined) p.set('limit', String(limit))
      return call<SitePage>('sites', { mandate, query: p.toString() || undefined })
    },
    createSite: (mandate: string, key: string, body: CreateSiteInput) =>
      call<Site>('createSite', { mandate, key, body }),
    verifySite: (mandate: string, key: string, siteId: string, proofId: string) =>
      call<ResultRecord>('verifySite', { mandate, key, id: siteId, body: { proof_id: proofId } }),
    contractTerms: (mandate: string, contractId: string, cursor?: string) => {
      const p = new URLSearchParams()
      if (cursor) p.set('cursor', cursor)
      return call<TermsPage>('contractTerms', {
        mandate,
        id: contractId,
        query: p.toString() || undefined
      })
    },
    assetList: (mandate: string, siteId: string, cursor?: string, limit?: number) => {
      const p = new URLSearchParams({ site_id: assertUuid(siteId) })
      if (cursor) p.set('cursor', cursor)
      if (limit !== undefined) p.set('limit', String(limit))
      return call<AssetPage>('assetList', { mandate, query: p.toString() })
    },
    createAsset: (mandate: string, key: string, body: CreateAssetInput) =>
      call<Asset>('createAsset', { mandate, key, body }),
    scanAsset: (mandate: string, siteId: string, code: string) => {
      if (!code.trim()) throw new Error('Kode/QR aset wajib diisi')
      const p = new URLSearchParams({ site_id: assertUuid(siteId), code: code.trim() })
      return call<Asset>('scanAsset', { mandate, query: p.toString() })
    },
    pendingMessages: (mandate: string, cursor?: string) => {
      const p = new URLSearchParams()
      if (cursor) p.set('cursor', cursor)
      return call<InboxPage>('pendingMessages', { mandate, query: p.toString() || undefined })
    },
    verifySender: (
      mandate: string,
      key: string,
      messageId: string,
      body: { site_id: string; contact_id: string; evidence_id: string }
    ) => call<ResultRecord>('verifySender', { mandate, key, id: messageId, body }),
    triage: (mandate: string, key: string, ticketId: string, body: TriageInput) =>
      call<Ticket>('triage', { mandate, key, id: ticketId, body }),
    resolveTicket: (mandate: string, key: string, ticketId: string, body: ResolveTicketInput) =>
      call<Ticket>('resolveTicket', { mandate, key, id: ticketId, body }),
    recordTime: (mandate: string, key: string, ticketId: string, body: RecordTimeInput) =>
      call<TimelineItem>('recordTime', { mandate, key, id: ticketId, body }),
    timeline: (mandate: string, ticketId: string, cursor?: string) => {
      const p = new URLSearchParams()
      if (cursor) p.set('cursor', cursor)
      return call<TimelinePage>('timeline', {
        mandate,
        id: ticketId,
        query: p.toString() || undefined
      })
    },
    pause: (mandate: string, key: string, ticketId: string, body: PauseInput) =>
      call<ResultRecord>('pause', { mandate, key, id: ticketId, body }),
    escalate: (mandate: string, key: string, ticketId: string, reason: string) =>
      call<TaskResult>('escalate', { mandate, key, id: ticketId, body: { reason } })
  }
}
