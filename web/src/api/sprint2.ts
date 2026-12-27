// Adaptor Kontrak OpenAPI v1.0.0 Tahap 2 (Sprint 2: Field, Costs & Finance — 49 operasi).
// Menjaga web/src/api/contract.ts dan web/src/api/client.ts tetap utuh 100%.
import { ApiFailure } from './client.ts'
import type { Problem, Record as ResultRecord } from './contract.ts'

export type WorkState =
  | 'draft'
  | 'issued'
  | 'assigned'
  | 'in_progress'
  | 'blocked'
  | 'qc_pending'
  | 'correction'
  | 'awaiting_acceptance'
  | 'accepted'
  | 'disputed'
  | 'cancelled'

export type Work = {
  id: string
  number: string
  site_id: string
  state: WorkState
  revision: number
  scope: string
  criteria: string
  ticket_id?: string
  project_id?: string
  schedule_id?: string
  finding_id?: string
}

export type WorkPage = {
  items: Work[]
  next_cursor?: string
}

export type Offer = {
  id: string
  wo_id: string
  scope: string
  own_fee_idr: number
  expires_at: string
  revision: number
  state: string
}

export type OfferPage = {
  items: Offer[]
  next_cursor?: string
}

export type SyncPayload = {
  synced_at: string
  tasks: Work[]
  revoked_ids: string[]
  next_cursor?: string
}

export type Visit = {
  id: string
  wo_id: string
  device_op: string
  revision: number
  state: 'recorded' | 'pending_review'
}

export type SaveVisitInput = {
  base_revision: number
  assignment_id: string
  device_op: string
  arrived_at: string
  departed_at?: string
  worklog: string
  checks?: Array<{ item: string; result: string; note?: string }>
  proof_ids?: string[]
  position?: { latitude: number; longitude: number; notice_at: string }
}

export type QuoteState =
  | 'draft'
  | 'review'
  | 'awaiting_client'
  | 'awaiting_internal'
  | 'cleared'
  | 'rejected'
  | 'superseded'

export type Quote = {
  id: string
  wo_id: string
  revision: number
  state: QuoteState
  basis_idr: number
  fee_idr: number
  amount_idr: number
}

export type Approval = {
  id: string
  quote_id: string
  decision: 'approved' | 'rejected' | 'clarify'
  revision: number
}

export type Wallet = {
  id: string
  currency: string
  book_idr: number
  held_idr: number
  available_idr: number
  as_of: string
}

export type Entry = {
  id: string
  kind: 'credit' | 'debit' | 'reversal'
  amount_idr: number
  direction: 'in' | 'out'
  posted_on: string
  reference: string
}

export type EntryPage = {
  items: Entry[]
  next_cursor?: string
}

export type Proof = {
  proof_id: string
  quote_id: string
  wallet_id: string
  amount_idr: number
  operation: 'reserve' | 'settle'
}

export type Invoice = {
  id: string
  number: string
  kind: string
  due_on: string
  total_idr: number
  state: string
}

export type Receipt = {
  id: string
  state: string
  revision: number
}

export const sprint2Operations = {
  // Field (14 operasi: WO01–WO05 & POR02)
  workQueue: { method: 'GET', path: '/api/v1/work-orders', status: 200, headers: ['X-Mandate-Id'] },
  createWork: { method: 'POST', path: '/api/v1/work-orders', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  getWork: { method: 'GET', path: '/api/v1/work-orders/{woId}', status: 200, headers: ['X-Mandate-Id'] },
  issueWork: { method: 'POST', path: '/api/v1/work-orders/{woId}/issue', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  assign: { method: 'POST', path: '/api/v1/work-orders/{woId}/assignments', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  myOffers: { method: 'GET', path: '/api/v1/offers', status: 200, headers: ['X-Mandate-Id'] },
  answerOffer: { method: 'POST', path: '/api/v1/offers/{offerId}/answer', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  syncPull: { method: 'GET', path: '/api/v1/field/sync', status: 200, headers: ['X-Mandate-Id'] },
  saveVisit: { method: 'POST', path: '/api/v1/work-orders/{woId}/visits', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  resumeVisit: { method: 'POST', path: '/api/v1/work-orders/{woId}/reschedule', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  submitQc: { method: 'POST', path: '/api/v1/work-orders/{woId}/qc-submissions', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  decideQc: { method: 'POST', path: '/api/v1/work-orders/{woId}/quality-checks', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  latestQc: { method: 'GET', path: '/api/v1/work-orders/{woId}/latest-qc', status: 200, headers: ['X-Mandate-Id'] },
  receiveWork: { method: 'POST', path: '/api/v1/work-orders/{woId}/acceptances', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },

  // Costs (14 operasi: RAB01–RAB05 & BEL01–BEL03)
  classify: { method: 'POST', path: '/api/v1/work-orders/{woId}/cost-classification', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  draftQuote: { method: 'POST', path: '/api/v1/work-orders/{woId}/quotes', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  getQuote: { method: 'GET', path: '/api/v1/quotes/{quoteId}', status: 200, headers: ['X-Mandate-Id'] },
  sendQuote: { method: 'POST', path: '/api/v1/quotes/{quoteId}/release', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  clientDecision: { method: 'POST', path: '/api/v1/quotes/{quoteId}/client-decisions', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  externalProof: { method: 'POST', path: '/api/v1/quotes/{quoteId}/approval-evidence', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  verifyDecision: { method: 'POST', path: '/api/v1/quotes/{quoteId}/verification', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  reviseQuote: { method: 'POST', path: '/api/v1/quotes/{quoteId}/revisions', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  reviewRevision: { method: 'POST', path: '/api/v1/quotes/{quoteId}/revision-reviews', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  materials: { method: 'POST', path: '/api/v1/work-orders/{woId}/materials', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  checkStock: { method: 'POST', path: '/api/v1/materials/{materialId}/stock-check', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  purchase: { method: 'POST', path: '/api/v1/work-orders/{woId}/purchases', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  spendDecision: { method: 'POST', path: '/api/v1/purchases/{purchaseId}/decision', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  stockMovement: { method: 'POST', path: '/api/v1/work-orders/{woId}/stock-events', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },

  // Finance (21 operasi: DEP01–DEP05 & KEU01–KEU04)
  walletSummary: { method: 'GET', path: '/api/v1/wallets/{walletId}', status: 200, headers: ['X-Mandate-Id'] },
  walletEntries: { method: 'GET', path: '/api/v1/wallets/{walletId}/entries', status: 200, headers: ['X-Mandate-Id'] },
  topup: { method: 'POST', path: '/api/v1/wallets/{walletId}/credits', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  confirmTopup: { method: 'POST', path: '/api/v1/credits/{creditId}/verification', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  reserveFunds: { method: 'POST', path: '/api/v1/wallets/{walletId}/reservations', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  changeFunding: { method: 'POST', path: '/api/v1/work-orders/{woId}/funding-decisions', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  verifyReceipt: { method: 'POST', path: '/api/v1/receipts/{receiptId}/verification', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  settleFunds: { method: 'POST', path: '/api/v1/wallets/{walletId}/settlements', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  prepareInvoice: { method: 'POST', path: '/api/v1/invoices', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  releaseInvoice: { method: 'POST', path: '/api/v1/invoices/{invoiceId}/verification', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  getInvoice: { method: 'GET', path: '/api/v1/invoices/{invoiceId}', status: 200, headers: ['X-Mandate-Id'] },
  advance: { method: 'POST', path: '/api/v1/advances', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  approveAdvance: { method: 'POST', path: '/api/v1/advances/{advanceId}/decision', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  receipt: { method: 'POST', path: '/api/v1/quotes/{quoteId}/receipts', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  receiptException: { method: 'POST', path: '/api/v1/receipts/{receiptId}/exception-review', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  payment: { method: 'POST', path: '/api/v1/payments', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  paymentDecision: { method: 'POST', path: '/api/v1/payments/{paymentId}/decision', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  correction: { method: 'POST', path: '/api/v1/entries/{entryId}/corrections', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  correctionDecision: { method: 'POST', path: '/api/v1/corrections/{correctionId}/decision', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  reconcile: { method: 'POST', path: '/api/v1/reconciliations', status: 201, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] },
  closePeriod: { method: 'POST', path: '/api/v1/reconciliations/{reconciliationId}/close', status: 200, headers: ['X-Mandate-Id', 'X-XSRF-TOKEN', 'Idempotency-Key'] }
} as const

type FetchLike = (input: string | URL, init?: RequestInit) => Promise<Response>

function defaultXsrf(): string | undefined {
  if (typeof document === 'undefined') return undefined
  const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)
  return m ? decodeURIComponent(m[1]) : undefined
}

export function sprint2Client(
  fetchImpl: FetchLike = (i, n) => fetch(i, n),
  readXsrf: () => string | undefined = defaultXsrf
) {
  async function send<T>(
    method: 'GET' | 'POST',
    path: string,
    mandateId: string,
    options?: {
      query?: Record<string, string | number | undefined>
      body?: unknown
      idempotencyKey?: string
    }
  ): Promise<T> {
    if (!mandateId.trim()) {
      throw new Error('Header X-Mandate-Id wajib diisi.')
    }
    const qs = new URLSearchParams()
    if (options?.query) {
      for (const [k, v] of Object.entries(options.query)) {
        if (v !== undefined && String(v) !== '') qs.set(k, String(v))
      }
    }
    const url = qs.toString() ? `${path}?${qs.toString()}` : path
    const headers: Record<string, string> = {
      Accept: 'application/json',
      'X-Mandate-Id': mandateId
    }
    if (method === 'POST') {
      const xsrf = readXsrf()
      if (xsrf) headers['X-XSRF-TOKEN'] = xsrf
      if (!options?.idempotencyKey) {
        throw new Error('Header Idempotency-Key wajib diisi untuk permintaan tulis.')
      }
      headers['Idempotency-Key'] = options.idempotencyKey
      headers['Content-Type'] = 'application/json'
    }

    const res = await fetchImpl(url, {
      method,
      headers,
      credentials: 'same-origin',
      body: method === 'POST' ? JSON.stringify(options?.body ?? {}) : undefined
    })
    if (!res.ok) {
      let problem: Problem
      try {
        problem = (await res.json()) as Problem
      } catch {
        problem = {
          type: 'urn:nata-raksa:problem:http',
          title: 'Permintaan gagal',
          status: res.status,
          code: `HTTP_${res.status}`,
          detail: 'Server mengembalikan galat tanpa muatan JSON.',
          trace_id: res.headers.get('X-Trace-Id') ?? '',
          retryable: res.status >= 500
        }
      }
      throw new ApiFailure(res.status, problem)
    }
    return (await res.json()) as T
  }

  return {
    workQueue: (mandateId: string, siteId: string, state?: string, cursor?: string, limit?: number) =>
      send<WorkPage>('GET', '/api/v1/work-orders', mandateId, { query: { site_id: siteId, state, cursor, limit } }),
    getWork: (mandateId: string, woId: string) =>
      send<Work>('GET', `/api/v1/work-orders/${encodeURIComponent(woId)}`, mandateId),
    myOffers: (mandateId: string, cursor?: string, limit?: number) =>
      send<OfferPage>('GET', '/api/v1/offers', mandateId, { query: { cursor, limit } }),
    answerOffer: (
      mandateId: string,
      key: string,
      offerId: string,
      body: { base_revision: number; decision: 'accept' | 'decline'; reason?: string }
    ) => send<ResultRecord>('POST', `/api/v1/offers/${encodeURIComponent(offerId)}/answer`, mandateId, { body, idempotencyKey: key }),
    syncPull: (mandateId: string, cursor?: string) =>
      send<SyncPayload>('GET', '/api/v1/field/sync', mandateId, { query: { cursor } }),
    saveVisit: (mandateId: string, key: string, woId: string, body: SaveVisitInput) =>
      send<Visit>('POST', `/api/v1/work-orders/${encodeURIComponent(woId)}/visits`, mandateId, { body, idempotencyKey: key }),
    getQuote: (mandateId: string, quoteId: string) =>
      send<Quote>('GET', `/api/v1/quotes/${encodeURIComponent(quoteId)}`, mandateId),
    walletSummary: (mandateId: string, walletId: string) =>
      send<Wallet>('GET', `/api/v1/wallets/${encodeURIComponent(walletId)}`, mandateId),
    walletEntries: (mandateId: string, walletId: string, from: string, to: string, cursor?: string, limit?: number) =>
      send<EntryPage>('GET', `/api/v1/wallets/${encodeURIComponent(walletId)}/entries`, mandateId, { query: { from, to, cursor, limit } }),
    getInvoice: (mandateId: string, invoiceId: string) =>
      send<Invoice>('GET', `/api/v1/invoices/${encodeURIComponent(invoiceId)}`, mandateId)
  }
}
