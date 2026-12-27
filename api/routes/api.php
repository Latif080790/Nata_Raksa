<?php

declare(strict_types=1);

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

        // Tiket Layanan (TIK01, TIK05)
        Route::post('/v1/tickets', [TicketController::class, 'createTicket']);
        Route::get('/v1/tickets', [TicketController::class, 'listTickets']);
        Route::get('/v1/tickets/{ticketId}', [TicketController::class, 'getTicket']);
        Route::get('/v1/tickets/{ticketId}/attachments', [FileController::class, 'listTicketAttachments']);

        // Lampiran & Bukti Privat (INT01 + ADR-001)
        Route::post('/v1/files', [FileController::class, 'upload']);
        Route::get('/v1/files/{fileId}', [FileController::class, 'fileStatus']);
        Route::get('/v1/files/{fileId}/content', [FileController::class, 'openEvidence']);
    });
});
