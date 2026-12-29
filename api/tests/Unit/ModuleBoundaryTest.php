<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Menegakkan batas arsitektur Modular Monolith (NR-DOC-007 & NR-DOC-011):
 * - Domain bebas dari ketergantungan HTTP dan Eloquent ORM.
 * - Modul tidak boleh mengimpor kelas Infrastructure (model penyimpanan) milik modul lain.
 */
final class ModuleBoundaryTest extends TestCase
{
    private const MODULES = [
        'Identity',
        'Clients',
        'Assets',
        'Service',
        'Field',
        'Costs',
        'Finance',
        'Projects',
        'Delivery',
        'Integration',
    ];

    public function test_all_ten_business_module_boundaries_exist(): void
    {
        $base = dirname(__DIR__, 2).'/app/Modules';
        foreach (self::MODULES as $module) {
            foreach (['Domain', 'Application', 'Infrastructure', 'Http'] as $layer) {
                $this->assertDirectoryExists(
                    "{$base}/{$module}/{$layer}",
                    "Missing Modular Monolith directory: app/Modules/{$module}/{$layer}"
                );
            }
        }
    }

    public function test_modules_never_import_other_modules_infrastructure_or_http_in_domain(): void
    {
        $base = dirname(__DIR__, 2).'/app/Modules';
        if (! is_dir($base)) {
            $this->fail('app/Modules directory is missing.');
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $normalized = str_replace('\\', '/', $file->getPathname());
            if (! preg_match('#/app/Modules/([^/]+)/([^/]+)/#', $normalized, $matches)) {
                continue;
            }

            [, $currentModule, $currentLayer] = $matches;
            $contents = (string) file_get_contents($file->getPathname());

            if ($currentLayer === 'Domain') {
                $this->assertDoesNotMatchRegularExpression(
                    '/^\s*use\s+Illuminate\\\\(Http|Database\\\\Eloquent)\\\\/m',
                    $contents,
                    "Domain file {$normalized} must remain free of HTTP and Eloquent ORM imports."
                );
            }

            if (preg_match_all('/^\s*use\s+App\\\\Modules\\\\([^\\\\]+)\\\\Infrastructure\\\\/m', $contents, $infraImports)) {
                foreach ($infraImports[1] as $importedModule) {
                    $this->assertSame(
                        $currentModule,
                        $importedModule,
                        "Module {$currentModule} ({$normalized}) must not import Infrastructure from {$importedModule}."
                    );
                }
            }
        }
    }


    public function test_non_field_modules_never_query_field_work_orders_directly(): void
    {
        $base = dirname(__DIR__, 2).'/app/Modules';
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $normalized = str_replace('\\', '/', $file->getPathname());
            if (! preg_match('#/app/Modules/([^/]+)/#', $normalized, $matches) || $matches[1] === 'Field') {
                continue;
            }

            $this->assertStringNotContainsString(
                'field.wo',
                (string) file_get_contents($file->getPathname()),
                "Module {$matches[1]} must access WO through FieldWorkPort, not field.wo directly."
            );
        }
    }
}
