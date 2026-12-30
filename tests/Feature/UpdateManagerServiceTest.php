<?php

namespace Tests\Feature;

use App\Services\UpdateManagerService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use ZipArchive;

class UpdateManagerServiceTest extends TestCase
{
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }
        parent::tearDown();
    }

    private function createZipBytes(string $rootFolder, array $files): string
    {
        $tmpZip = tempnam(sys_get_temp_dir(), 'upd_test_') . '.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);

        foreach ($files as $relativePath => $content) {
            $zip->addFromString("{$rootFolder}/{$relativePath}", $content);
        }

        $zip->close();
        $bytes = file_get_contents($tmpZip);
        @unlink($tmpZip);

        return $bytes;
    }

    public function test_stale_tag_zip_falls_back_to_main_zip_and_preserves_excluded_paths(): void
    {
        $targetDir = storage_path('app/test_updater_target_' . uniqid());
        $this->tempDirs[] = $targetDir;

        File::ensureDirectoryExists($targetDir . '/storage');
        File::ensureDirectoryExists($targetDir . '/plugins/demo');
        File::ensureDirectoryExists($targetDir . '/public/storage');
        file_put_contents($targetDir . '/.env', 'APP_ENV=production');
        file_put_contents($targetDir . '/storage/keep.txt', 'keep-storage');
        file_put_contents($targetDir . '/plugins/demo/plugin.json', '{"version":"1.0.0"}');
        file_put_contents($targetDir . '/public/storage/link.txt', 'keep-public-storage');
        file_put_contents($targetDir . '/version.json', json_encode(['version' => '3.0.1']));

        $staleTagZip = $this->createZipBytes('ISP-Mikrotik-Billing-3.0.2', [
            'version.json' => json_encode(['version' => '3.0.1']),
            'app/marker.txt' => 'old-3.0.1',
        ]);

        $freshMainZip = $this->createZipBytes('ISP-Mikrotik-Billing-main', [
            'version.json' => json_encode(['version' => '3.0.2']),
            'app/marker.txt' => 'fresh-3.0.2',
            '.env' => 'SHOULD_NOT_OVERWRITE',
            'storage/keep.txt' => 'SHOULD_NOT_OVERWRITE',
            'plugins/demo/plugin.json' => '{"version":"9.9.9"}',
            'public/storage/link.txt' => 'SHOULD_NOT_OVERWRITE',
        ]);

        Http::fake([
            'https://github.com/CodePagol/ISP-Mikrotik-Billing/archive/refs/tags/v3.0.2.zip' => Http::response($staleTagZip, 200),
            'https://github.com/CodePagol/ISP-Mikrotik-Billing/archive/refs/tags/3.0.2.zip' => Http::response('Not Found', 404),
            'https://github.com/CodePagol/ISP-Mikrotik-Billing/archive/refs/heads/main.zip' => Http::response($freshMainZip, 200),
        ]);

        $service = new class extends UpdateManagerService
        {
            public function runZip(string $repo, string $tag, string $target, array &$logs, array $excludes, ?string $manifest): bool
            {
                return $this->downloadAndExtractGitHubZip($repo, $tag, $target, $logs, $excludes, $manifest);
            }
        };

        $logs = [];
        $ok = $service->runZip(
            'CodePagol/ISP-Mikrotik-Billing',
            '3.0.2',
            $targetDir,
            $logs,
            ['.env', 'storage', 'plugins', 'public/storage', '.git', 'node_modules'],
            'version.json'
        );

        $this->assertTrue($ok);
        $this->assertSame('3.0.2', json_decode(file_get_contents($targetDir . '/version.json'), true)['version']);
        $this->assertSame('fresh-3.0.2', file_get_contents($targetDir . '/app/marker.txt'));
        $this->assertSame('APP_ENV=production', file_get_contents($targetDir . '/.env'));
        $this->assertSame('keep-storage', file_get_contents($targetDir . '/storage/keep.txt'));
        $this->assertSame('{"version":"1.0.0"}', file_get_contents($targetDir . '/plugins/demo/plugin.json'));
        $this->assertSame('keep-public-storage', file_get_contents($targetDir . '/public/storage/link.txt'));
        $this->assertStringContainsString('stale v3.0.1', implode("\n", $logs));
    }

    public function test_fetch_github_release_info_ignores_drafts_and_picks_highest_semver(): void
    {
        Http::fake([
            'https://api.github.com/repos/CodePagol/ISP-Mikrotik-Billing/releases' => Http::response([
                ['tag_name' => 'v3.0.5', 'draft' => true, 'prerelease' => false, 'name' => 'Draft', 'body' => 'draft'],
                ['tag_name' => 'v3.0.4-rc1', 'draft' => false, 'prerelease' => true, 'name' => 'RC', 'body' => 'rc'],
                ['tag_name' => 'v3.0.1', 'draft' => false, 'prerelease' => false, 'name' => 'v3.0.1', 'body' => 'old', 'published_at' => '2026-12-27T00:00:00Z'],
                ['tag_name' => 'v3.0.2', 'draft' => false, 'prerelease' => false, 'name' => 'v3.0.2', 'body' => 'new', 'published_at' => '2026-12-30T00:00:00Z'],
            ], 200),
            'https://api.github.com/repos/CodePagol/ISP-Mikrotik-Billing/tags' => Http::response([
                ['name' => 'v3.0.2'],
                ['name' => 'v3.0.1'],
            ], 200),
        ]);

        $service = new class extends UpdateManagerService
        {
            public function fetch(string $repo, string $curr): array
            {
                return $this->fetchGitHubReleaseInfo($repo, $curr);
            }
        };

        $info = $service->fetch('CodePagol/ISP-Mikrotik-Billing', '3.0.1');

        $this->assertTrue($info['has_update']);
        $this->assertSame('3.0.2', $info['latest_version']);
        $this->assertSame('v3.0.2', $info['release_name']);
    }
}
