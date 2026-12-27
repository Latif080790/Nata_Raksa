// Snapshot NR-DOC-009. Validasi runtime tetap menjadi tanggung jawab server.
export const operations = {
  "csrfCookie": {
    "method": "GET",
    "path": "/sanctum/csrf-cookie",
    "status": 204,
    "headers": []
  },
  "login": {
    "method": "POST",
    "path": "/api/v1/auth/login",
    "status": 200,
    "headers": [
      "X-XSRF-TOKEN"
    ]
  },
  "challenge": {
    "method": "POST",
    "path": "/api/v1/auth/mfa",
    "status": 200,
    "headers": [
      "X-XSRF-TOKEN"
    ]
  },
  "me": {
    "method": "GET",
    "path": "/api/v1/me",
    "status": 200,
    "headers": []
  },
  "logout": {
    "method": "POST",
    "path": "/api/v1/auth/logout",
    "status": 204,
    "headers": [
      "X-XSRF-TOKEN"
    ]
  },
  "revokeSession": {
    "method": "POST",
    "path": "/api/v1/accounts/{accountId}/revocations",
    "status": 200,
    "headers": [
      "X-Mandate-Id",
      "X-XSRF-TOKEN",
      "Idempotency-Key"
    ]
  },
  "withdrawMandate": {
    "method": "POST",
    "path": "/api/v1/mandates/{mandateId}/revocations",
    "status": 200,
    "headers": [
      "X-Mandate-Id",
      "X-XSRF-TOKEN",
      "Idempotency-Key"
    ]
  },
  "createTicket": {
    "method": "POST",
    "path": "/api/v1/tickets",
    "status": 201,
    "headers": [
      "X-Mandate-Id",
      "X-XSRF-TOKEN",
      "Idempotency-Key"
    ]
  },
  "listTickets": {
    "method": "GET",
    "path": "/api/v1/tickets",
    "status": 200,
    "headers": [
      "X-Mandate-Id"
    ]
  },
  "getTicket": {
    "method": "GET",
    "path": "/api/v1/tickets/{ticketId}",
    "status": 200,
    "headers": [
      "X-Mandate-Id"
    ]
  },
  "upload": {
    "method": "POST",
    "path": "/api/v1/files",
    "status": 201,
    "headers": [
      "X-Mandate-Id",
      "X-XSRF-TOKEN",
      "Idempotency-Key"
    ]
  },
  "fileStatus": {
    "method": "GET",
    "path": "/api/v1/files/{fileId}",
    "status": 200,
    "headers": [
      "X-Mandate-Id"
    ]
  },
  "openEvidence": {
    "method": "GET",
    "path": "/api/v1/files/{fileId}/content",
    "status": 200,
    "headers": [
      "X-Mandate-Id"
    ]
  }
} as const

export type LoginInput = {
  login: string
  password: string
}

export type ChallengeInput = {
  challenge_id: string
  code: string
}

export type Role = {
  mandate_id: string
  code: string
  action: string
  site_id: string
  expires_at: string
}

export type Me = {
  person_id: string
  name: string
  roles: Array<Role>
}

export type Record = {
  id: string
  state: string
  revision: number
}

export type RevokeSessionInput = {
  reason: string
}

export type WithdrawMandateInput = {
  base_revision: number
  reason: string
}

export type FileUpload = {
  site_id: string
  purpose: "ticket" | "visit" | "qc" | "receipt" | "project" | "document"
  sha256: string
  file: Blob
  source?: {
  kind: "ticket" | "visit" | "wo" | "quote" | "project" | "receipt" | "document"
  id: string
}
}

export type File = {
  id: string
  state: "quarantine" | "verified" | "withdrawn"
}

export type CreateTicketInput = {
  site_id: string
  symptom: string
  impact: string
  asset_id?: string
  attachment_ids?: Array<string>
  observed_at?: string
}

export type Ticket = {
  id: string
  number: string
  site_id: string
  state: "reported" | "triaged" | "active" | "restored" | "closed" | "merged"
  revision: number
  first_report_at: string
  priority?: "P1" | "P2" | "P3"
  symptom: string
  impact: string
}

export type TicketPage = {
  items: Array<Ticket>
  next_cursor?: string
}

export type Violation = {
  field: string
  message: string
}

export type Problem = {
  type: string
  title: string
  status: number
  code: string
  detail: string
  trace_id: string
  retryable: boolean
  current_revision?: number
  review_id?: string
  violations?: Array<Violation>
}

export type Login = {state:"authenticated"} | {state:"mfa_required",challenge_id:string}
