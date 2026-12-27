<?php

declare(strict_types=1);

use App\Modules\Assets\Http\AssetController;
use App\Modules\Clients\Http\ClientController;
use App\Modules\Costs\Http\CostController;
use App\Modules\Delivery\Http\FileController;
use App\Modules\Field\Http\FieldController;
use App\Modules\Finance\Http\FinanceController;
use App\Modules\Identity\Http\AuthController;
use App\Modules\Identity\Http\AuthenticateSessionMiddleware;
use App\Modules\Identity\Http\VerifyCsrfHeaderMiddleware;
use App\Modules\Service\Http\TicketController;
use Illuminate\Support\Facades\Route;

Route::middleware([VerifyCsrfHeaderMiddleware::class])->group(function (): void {
    // 1. Bootstrap Autentikasi & MFA (AKS01)
    Route::post('/v1/auth/login', [AuthController::class, 'login']);
    Route::post('/v1/auth/mfa', [AuthController::class, 'challenge']);

    // 2. Operasi Terautentikasi Sesi Penuh
    Route::middleware([AuthenticateSessionMiddleware::class])->group(function (): void {
        Route::get('/v1/me', [AuthController::class, 'me']);
        Route::post('/v1/auth/logout', [AuthController::class, 'logout']);

        // Pencabutan sesi (AD - AKS01) & penarikan mandat (OW/PK - AKS04)
        Route::post('/v1/accounts/{accountId}/revocations', [AuthController::class, 'revokeSession']);
        Route::post('/v1/mandates/{mandateId}/revocations', [AuthController::class, 'withdrawMandate']);

        // Modul Clients: KLI01 (Outlet), KLI02 (Kontrak Berversi), KLI03 (Pesanan Insidental)
        Route::get('/v1/sites', [ClientController::class, 'sites']);
        Route::post('/v1/sites', [ClientController::class, 'createSite']);
        Route::post('/v1/sites/{siteId}/verification', [ClientController::class, 'verifySite']);
        Route::get('/v1/contracts/{contractId}/versions', [ClientController::class, 'contractTerms']);
        Route::post('/v1/contracts/{contractId}/versions', [ClientController::class, 'createTerms']);
        Route::post('/v1/terms/{termsId}/signatures', [ClientController::class, 'signTerms']);
        Route::post('/v1/orders', [ClientController::class, 'createOrder']);
        Route::post('/v1/orders/{orderId}/acceptance', [ClientController::class, 'acceptOrder']);

        // Modul Assets: AUD01–AUD05 (Audit Teknis, Uji Ulang, BAST, Aktivasi K05) & AST01–AST04 (Aset, QR, Pemeliharaan)
        Route::post('/v1/surveys', [AssetController::class, 'survey']);
        Route::post('/v1/surveys/{surveyId}/findings', [AssetController::class, 'addFinding']);
        Route::post('/v1/surveys/{surveyId}/release', [AssetController::class, 'releaseSurvey']);
        Route::post('/v1/findings/{findingId}/retests', [AssetController::class, 'retest']);
        Route::post('/v1/retests/{retestId}/decision', [AssetController::class, 'inspectRetest']);
        Route::post('/v1/handovers', [AssetController::class, 'handover']);
        Route::post('/v1/handovers/{handoverId}/signatures', [AssetController::class, 'signHandover']);
        Route::post('/v1/coverage/{coverageId}/activation', [AssetController::class, 'startCoverage']);
        Route::get('/v1/assets', [AssetController::class, 'assetList']);
        Route::post('/v1/assets', [AssetController::class, 'createAsset']);
        Route::get('/v1/asset-lookup', [AssetController::class, 'scanAsset']);
        Route::post('/v1/schedules', [AssetController::class, 'schedule']);
        Route::post('/v1/schedules/{scheduleId}/approval', [AssetController::class, 'confirmSchedule']);
        Route::post('/v1/schedules/{scheduleId}/checks', [AssetController::class, 'maintenance']);
        Route::post('/v1/schedules/{scheduleId}/decisions', [AssetController::class, 'reviewMaintenance']);

        // Modul Service: TIK01–TIK05 (Tiket, Karantina WA, Gabung, Outbox, Triase) & SLA01–SLA05 (SLA, Jeda, Eskalasi, Garansi)
        Route::post('/v1/tickets', [TicketController::class, 'createTicket']);
        Route::get('/v1/tickets', [TicketController::class, 'listTickets']);
        Route::get('/v1/tickets/{ticketId}', [TicketController::class, 'getTicket']);
        Route::get('/v1/tickets/{ticketId}/attachments', [FileController::class, 'listTicketAttachments']);
        Route::get('/v1/inbox', [TicketController::class, 'pendingMessages']);
        Route::post('/v1/inbox/{messageId}/verification', [TicketController::class, 'verifySender']);
        Route::post('/v1/tickets/{ticketId}/merges', [TicketController::class, 'mergeTickets']);
        Route::post('/v1/outbox/{eventId}/retries', [TicketController::class, 'retryMessage']);
        Route::post('/v1/tickets/{ticketId}/triage', [TicketController::class, 'triage']);
        Route::post('/v1/tickets/{ticketId}/closure', [TicketController::class, 'resolveTicket']);
        Route::post('/v1/terms/{termsId}/sla-decisions', [TicketController::class, 'approveSla']);
        Route::post('/v1/tickets/{ticketId}/timeline', [TicketController::class, 'recordTime']);
        Route::get('/v1/tickets/{ticketId}/timeline', [TicketController::class, 'timeline']);
        Route::post('/v1/tickets/{ticketId}/pauses', [TicketController::class, 'pause']);
        Route::post('/v1/pauses/{pauseId}/decision', [TicketController::class, 'reviewPause']);
        Route::post('/v1/tickets/{ticketId}/escalations', [TicketController::class, 'escalate']);
        Route::post('/v1/tickets/{ticketId}/warranty-claims', [TicketController::class, 'claimWarranty']);
        Route::post('/v1/warranty-claims/{claimId}/decision', [TicketController::class, 'warrantyDecision']);

        // Modul Field: WO01–WO05 & POR02 syncPull (14 operasi)
        Route::get('/v1/work-orders', [FieldController::class, 'workQueue']);
        Route::post('/v1/work-orders', [FieldController::class, 'createWork']);
        Route::get('/v1/work-orders/{woId}', [FieldController::class, 'getWork']);
        Route::post('/v1/work-orders/{woId}/issue', [FieldController::class, 'issueWork']);
        Route::post('/v1/work-orders/{woId}/assignments', [FieldController::class, 'assign']);
        Route::get('/v1/offers', [FieldController::class, 'myOffers']);
        Route::post('/v1/offers/{offerId}/answer', [FieldController::class, 'answerOffer']);
        Route::get('/v1/field/sync', [FieldController::class, 'syncPull']);
        Route::post('/v1/work-orders/{woId}/visits', [FieldController::class, 'saveVisit']);
        Route::post('/v1/work-orders/{woId}/reschedule', [FieldController::class, 'resumeVisit']);
        Route::post('/v1/work-orders/{woId}/qc-submissions', [FieldController::class, 'submitQc']);
        Route::post('/v1/work-orders/{woId}/quality-checks', [FieldController::class, 'decideQc']);
        Route::get('/v1/work-orders/{woId}/latest-qc', [FieldController::class, 'latestQc']);
        Route::post('/v1/work-orders/{woId}/acceptances', [FieldController::class, 'receiveWork']);

        // Modul Costs: RAB01–RAB05 & BEL01–BEL03 (14 operasi)
        Route::post('/v1/work-orders/{woId}/cost-classification', [CostController::class, 'classify']);
        Route::post('/v1/work-orders/{woId}/quotes', [CostController::class, 'draftQuote']);
        Route::get('/v1/quotes/{quoteId}', [CostController::class, 'getQuote']);
        Route::post('/v1/quotes/{quoteId}/release', [CostController::class, 'sendQuote']);
        Route::post('/v1/quotes/{quoteId}/client-decisions', [CostController::class, 'clientDecision']);
        Route::post('/v1/quotes/{quoteId}/approval-evidence', [CostController::class, 'externalProof']);
        Route::post('/v1/quotes/{quoteId}/verification', [CostController::class, 'verifyDecision']);
        Route::post('/v1/quotes/{quoteId}/revisions', [CostController::class, 'reviseQuote']);
        Route::post('/v1/quotes/{quoteId}/revision-reviews', [CostController::class, 'reviewRevision']);
        Route::post('/v1/work-orders/{woId}/materials', [CostController::class, 'materials']);
        Route::post('/v1/materials/{materialId}/stock-check', [CostController::class, 'checkStock']);
        Route::post('/v1/work-orders/{woId}/purchases', [CostController::class, 'purchase']);
        Route::post('/v1/purchases/{purchaseId}/decision', [CostController::class, 'spendDecision']);
        Route::post('/v1/work-orders/{woId}/stock-events', [CostController::class, 'stockMovement']);

        // Modul Finance: DEP01–DEP05 & KEU01–KEU04 (21 operasi)
        Route::get('/v1/wallets/{walletId}', [FinanceController::class, 'walletSummary']);
        Route::get('/v1/wallets/{walletId}/entries', [FinanceController::class, 'walletEntries']);
        Route::post('/v1/wallets/{walletId}/credits', [FinanceController::class, 'topup']);
        Route::post('/v1/credits/{creditId}/verification', [FinanceController::class, 'confirmTopup']);
        Route::post('/v1/wallets/{walletId}/reservations', [FinanceController::class, 'reserveFunds']);
        Route::post('/v1/work-orders/{woId}/funding-decisions', [FinanceController::class, 'changeFunding']);
        Route::post('/v1/receipts/{receiptId}/verification', [FinanceController::class, 'verifyReceipt']);
        Route::post('/v1/wallets/{walletId}/settlements', [FinanceController::class, 'settleFunds']);
        Route::post('/v1/invoices', [FinanceController::class, 'prepareInvoice']);
        Route::post('/v1/invoices/{invoiceId}/verification', [FinanceController::class, 'releaseInvoice']);
        Route::get('/v1/invoices/{invoiceId}', [FinanceController::class, 'getInvoice']);
        Route::post('/v1/advances', [FinanceController::class, 'advance']);
        Route::post('/v1/advances/{advanceId}/decision', [FinanceController::class, 'approveAdvance']);
        Route::post('/v1/quotes/{quoteId}/receipts', [FinanceController::class, 'receipt']);
        Route::post('/v1/receipts/{receiptId}/exception-review', [FinanceController::class, 'receiptException']);
        Route::post('/v1/payments', [FinanceController::class, 'payment']);
        Route::post('/v1/payments/{paymentId}/decision', [FinanceController::class, 'paymentDecision']);
        Route::post('/v1/entries/{entryId}/corrections', [FinanceController::class, 'correction']);
        Route::post('/v1/corrections/{correctionId}/decision', [FinanceController::class, 'correctionDecision']);
        Route::post('/v1/reconciliations', [FinanceController::class, 'reconcile']);
        Route::post('/v1/reconciliations/{reconciliationId}/close', [FinanceController::class, 'closePeriod']);

        // Lampiran & Bukti Privat (INT01 + ADR-001)
        Route::post('/v1/files', [FileController::class, 'upload']);
        Route::get('/v1/files/{fileId}', [FileController::class, 'fileStatus']);
        Route::get('/v1/files/{fileId}/content', [FileController::class, 'openEvidence']);
    });
});
