<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Identity\Http\AuthController;
use App\Modules\Identity\Http\AuthenticateSessionMiddleware;
use App\Modules\Identity\Http\ProblemResponseFactory;
use App\Modules\Identity\Http\VerifyCsrfHeaderMiddleware;
use App\Modules\Service\Http\WhatsAppWebhookController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware([EncryptCookies::class])
                ->get('/sanctum/csrf-cookie', [AuthController::class, 'csrfCookie']);

            // TIK02: Webhook eksternal WhatsApp Cloud API (tanpa sesi browser, diverifikasi HMAC)
            Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'waVerify']);
            Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'waReceive']);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: [
            VerifyCsrfHeaderMiddleware::COOKIE_NAME,
            AuthenticateSessionMiddleware::SESSION_COOKIE,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isApiLike = static fn (Request $request): bool => $request->is('api/*')
            || $request->is('sanctum/*')
            || $request->is('webhooks/*')
            || $request->expectsJson();

        $exceptions->shouldRenderJsonWhen($isApiLike);

        $exceptions->render(function (ProblemException $e, Request $request) use ($isApiLike) {
            if ($isApiLike($request)) {
                return ProblemResponseFactory::fromException($e);
            }

            return null;
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($isApiLike) {
            if ($isApiLike($request)) {
                $status = $e->getStatusCode();
                $problem = new ProblemException(
                    httpStatus: $status,
                    problemCode: $status === 404 ? 'NOT_FOUND' : 'HTTP_ERROR',
                    title: $status === 404 ? 'Tidak ditemukan' : 'Permintaan ditolak',
                    detail: $status === 404 ? 'Rute atau sumber daya tidak ditemukan.' : ($e->getMessage() ?: 'Permintaan gagal.'),
                );

                return ProblemResponseFactory::fromException($problem);
            }

            return null;
        });

        $exceptions->render(function (Throwable $e, Request $request) use ($isApiLike) {
            if ($isApiLike($request)) {
                return ProblemResponseFactory::internalError();
            }

            return null;
        });
    })->create();
