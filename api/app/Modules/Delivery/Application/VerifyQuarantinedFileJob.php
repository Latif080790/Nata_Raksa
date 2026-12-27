<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Application;

use App\Modules\Delivery\Infrastructure\PgFileRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class VerifyQuarantinedFileJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly string $fileId,
    ) {}

    public function handle(PgFileRepository $repository): void
    {
        $repository->transitionVerificationState($this->fileId, 'verified');
    }
}
