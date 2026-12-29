<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Delivery\Application\PrivateFileService;
use App\Modules\Delivery\Domain\EvidenceFileVerifierPort;
use App\Modules\Identity\Application\TransactionalMandateRunner;

use App\Modules\Field\Domain\FieldWorkPort;
use App\Modules\Identity\Domain\IdentityGatewayPort;
use App\Modules\Service\Application\ServiceOperationsService;
use App\Modules\Service\Domain\AttachmentVerifierPort;
use App\Modules\Service\Domain\CorrectiveTicketPort;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        config(['sanctum.routes' => false]);
        Fortify::ignoreRoutes();

        $this->app->singleton(FieldWorkPort::class, \App\Modules\Field\Infrastructure\PgFieldRepository::class);
        $this->app->singleton(IdentityGatewayPort::class, TransactionalMandateRunner::class);

        $this->app->singleton(AttachmentVerifierPort::class, PrivateFileService::class);
        $this->app->singleton(EvidenceFileVerifierPort::class, PrivateFileService::class);
        $this->app->singleton(CorrectiveTicketPort::class, ServiceOperationsService::class);
    }

    public function boot(): void
    {
        //
    }
}
