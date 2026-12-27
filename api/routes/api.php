<?php

declare(strict_types=1);

use App\Modules\Assets\Http\AssetController;
use App\Modules\Clients\Http\ClientController;
use App\Modules\Delivery\Http\FileController;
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

        // Lampiran & Bukti Privat (INT01 + ADR-001)
        Route::post('/v1/files', [FileController::class, 'upload']);
        Route::get('/v1/files/{fileId}', [FileController::class, 'fileStatus']);
        Route::get('/v1/files/{fileId}/content', [FileController::class, 'openEvidence']);
    });
});
