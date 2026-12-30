<?php

namespace App\Services;

use Exception;
use ZipArchive;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

class UpdateManagerService
{
    protected string $userAgent = 'ISP-Mikrotik-Billing-UpdateEngine/2.0';

    /**
     * Get the current Core version from version.json (fallback: 2.0.0)
     */
    public function getCoreCurrentVersion(): string
    {
        $versionFile = base_path('version.json');
        if (file_exists($versionFile)) {
            $data = json_decode(file_get_contents($versionFile), true);
            if (!empty($data['version'])) {
                return ltrim(trim($data['version']), 'v');
            }
        }

        return config('app.version', '2.0.0');
    }

    /**
     * Get the core GitHub repository slug
     */
    public function getCoreRepository(): string
    {
        return 'CodePagol/ISP-Mikrotik-Billing';
    }

    /**
     * Check if a core system update is available on GitHub
     */
    public function checkCoreUpdate(bool $force = false): array
    {
        $cacheKey = 'core_system_update_check';
        if ($force) {
            Cache::forget($cacheKey);
        }

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $currentVersion = $this->getCoreCurrentVersion();
        $repo = $this->getCoreRepository();
        $result = $this->fetchGitHubReleaseInfo($repo, $currentVersion);

        // Avoid caching transient GitHub/network failures for 6 hours
        $ttl = !empty($result['error']) ? now()->addMinutes(2) : now()->addHours(6);
        Cache::put($cacheKey, $result, $ttl);

        return $result;
    }

    /**
     * Check if an update is available for a specific plugin
     */
    public function checkPluginUpdate(string $slug, bool $force = false): array
    {
        $cacheKey = "plugin_update_check_{$slug}";
        if ($force) {
            Cache::forget($cacheKey);
        }

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $dir = base_path("plugins/{$slug}");
        $metaFile = "{$dir}/plugin.json";

        if (!file_exists($metaFile)) {
            return [
                'has_update'      => false,
                'current_version' => '1.0.0',
                'error'           => 'plugin.json not found',
            ];
        }

        $meta = json_decode(file_get_contents($metaFile), true) ?? [];
        $currentVersion = ltrim(trim($meta['version'] ?? '1.0.0'), 'v');

        // Find repository URL
        $repoUrl = $meta['repository'] ?? null;
        if (!$repoUrl && is_dir("{$dir}/.git")) {
            try {
                $gitUrlResult = Process::path($dir)->run('git config --get remote.origin.url');
                $repoUrl = trim($gitUrlResult->output());
            } catch (\Throwable $e) {
                $repoUrl = null;
            }
        }

        if (!$repoUrl) {
            return [
                'has_update'      => false,
                'current_version' => $currentVersion,
                'latest_version'  => $currentVersion,
                'error'           => 'No repository URL configured',
            ];
        }

        $repoSlug = $this->extractRepoSlug($repoUrl);
        if (!$repoSlug) {
            return [
                'has_update'      => false,
                'current_version' => $currentVersion,
                'latest_version'  => $currentVersion,
                'error'           => 'Not a valid GitHub repository URL',
            ];
        }

        $result = $this->fetchGitHubReleaseInfo($repoSlug, $currentVersion);
        $ttl = !empty($result['error']) ? now()->addMinutes(2) : now()->addMinutes(15);
        Cache::put($cacheKey, $result, $ttl);

        return $result;
    }

    /**
     * Check updates for all installed plugins
     */
    public function checkAllPluginsUpdate(bool $force = false): array
    {
        $pluginsDir = base_path('plugins');
        if (!is_dir($pluginsDir)) {
            return [];
        }

        $results = [];
        $folders = File::directories($pluginsDir);
        foreach ($folders as $folder) {
            $slug = basename($folder);
            $results[$slug] = $this->checkPluginUpdate($slug, $force);
        }

        return $results;
    }

    /**
     * Check if Git CLI is installed and operable
     */
    public function isGitAvailable(): bool
    {
        try {
            $check = Process::run('git --version');
            return $check->successful();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Perform Core System Update
     * Dual Mode: Uses Git pull (diff-only) if available, or cPanel Safe ZIP package merge fallback
     */
    public function performCoreUpdate(): array
    {
        $outputLogs = [];
        $baseDir = base_path();
        $repoSlug = $this->getCoreRepository();

        $updateInfo = $this->checkCoreUpdate(true);
        $latestTag = ltrim(trim($updateInfo['latest_version'] ?? 'main'), 'v') ?: 'main';

        $usedMode = 'git';
        $canUseGit = is_dir("{$baseDir}/.git") && $this->isGitAvailable();

        if ($canUseGit) {
            try {
                $gitPull = Process::path($baseDir)->timeout(180)->run('git -c core.fileMode=false pull origin main 2>&1');
                $outputLogs[] = "=== Git Pull [Core System] ===\n" . $gitPull->output();

                if (!$gitPull->successful()) {
                    $outputLogs[] = "Git pull failed, falling back to direct ZIP package update...";
                    $canUseGit = false;
                } else {
                    clearstatcache(true);
                    $pulledVersion = $this->getCoreCurrentVersion();
                    if ($latestTag !== 'main' && version_compare($pulledVersion, $latestTag, '<')) {
                        $outputLogs[] = "Git pull left core at v{$pulledVersion} (expected v{$latestTag}); falling back to direct ZIP package update...";
                        $canUseGit = false;
                    }
                }
            } catch (\Throwable $ge) {
                $outputLogs[] = "Git execution failed ({$ge->getMessage()}), falling back to direct ZIP package update...";
                $canUseGit = false;
            }
        }

        // If not Git or Git pull failed: Use ZIP Fallback (cPanel / Shared Hosting mode)
        if (!$canUseGit) {
            $usedMode = 'zip';
            // Exclude user-specific files during core overwrite:
            $excludes = [
                '.env',
                'storage',
                'plugins',
                'public/storage',
                '.git',
                'node_modules',
            ];
            $zipSuccess = $this->downloadAndExtractGitHubZip($repoSlug, $latestTag, $baseDir, $outputLogs, $excludes, 'version.json');
            if (!$zipSuccess) {
                return [
                    'success' => false,
                    'output'  => implode("\n\n", $outputLogs),
                    'message' => 'Core system update via ZIP failed.',
                ];
            }
        }

        clearstatcache(true);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        try {
            // Self-healing: if payment_gateway_settings table already exists, mark migration as done to avoid 1050 error
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('payment_gateway_settings')) {
                    \Illuminate\Support\Facades\DB::table('migrations')->insertOrIgnore([
                        'migration' => '2026_01_01_000000_create_payment_gateway_settings_table',
                        'batch'     => 1,
                    ]);
                }
            } catch (\Throwable $ignored) {
                // Ignore DB error if migrations table doesn't exist yet
            }

            // Run Database Migrations
            Artisan::call('migrate', ['--force' => true]);
            $outputLogs[] = "=== Migrations ===\n" . Artisan::output();

            // Clear Caches
            Artisan::call('optimize:clear');
            $outputLogs[] = "=== Cache Clear ===\n" . Artisan::output();

            // Clear update check cache
            Cache::forget('core_system_update_check');

            clearstatcache(true);
            $newVersion = $this->getCoreCurrentVersion();

            if ($latestTag !== 'main' && version_compare($newVersion, $latestTag, '<')) {
                $outputLogs[] = "Error: Expected v{$latestTag} after update, but version.json is still at v{$newVersion}. Check GitHub release tag or directory write permissions.";
                return [
                    'success'     => false,
                    'output'      => implode("\n\n", $outputLogs),
                    'new_version' => $newVersion,
                    'mode'        => $usedMode,
                    'message'     => "Update downloaded, but local version is still v{$newVersion} instead of v{$latestTag}. Please check file permissions or console output.",
                ];
            }

            return [
                'success'     => true,
                'output'      => implode("\n\n", $outputLogs),
                'new_version' => $newVersion,
                'mode'        => $usedMode,
                'message'     => "System updated successfully to v{$newVersion} (" . ($usedMode === 'git' ? 'Git Diff' : 'cPanel Safe ZIP Merge') . ")!",
            ];
        } catch (\Throwable $e) {
            Log::error("[UpdateManagerService] Core post-update error: {$e->getMessage()}");
            return [
                'success' => false,
                'output'  => implode("\n\n", $outputLogs) . "\n\nError: " . $e->getMessage(),
                'message' => 'Post-update steps failed: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Perform Plugin Update
     * Dual Mode: Uses Git pull (diff-only) if available, or cPanel Direct ZIP package update fallback
     */
    public function performPluginUpdate(string $slug): array
    {
        $outputLogs = [];
        $dir = base_path("plugins/{$slug}");

        if (!is_dir($dir)) {
            return [
                'success' => false,
                'output'  => "Error: Directory plugins/{$slug} not found.",
                'message' => "Plugin directory not found.",
            ];
        }

        $metaFile = "{$dir}/plugin.json";
        $meta = file_exists($metaFile) ? (json_decode(file_get_contents($metaFile), true) ?: []) : [];
        $repoUrl = $meta['repository'] ?? null;
        $repoSlug = $repoUrl ? $this->extractRepoSlug($repoUrl) : null;

        $updateInfo = $this->checkPluginUpdate($slug, true);
        $latestTag = ltrim(trim($updateInfo['latest_version'] ?? 'main'), 'v') ?: 'main';

        $usedMode = 'git';
        $canUseGit = is_dir("{$dir}/.git") && $this->isGitAvailable();

        if ($canUseGit) {
            try {
                $gitPull = Process::path($dir)->timeout(180)->run('git -c core.fileMode=false pull origin main 2>&1');
                $outputLogs[] = "=== Git Pull [{$slug}] ===\n" . $gitPull->output();

                if (!$gitPull->successful()) {
                    $outputLogs[] = "Git pull failed, falling back to direct ZIP package update...";
                    $canUseGit = false;
                }
            } catch (\Throwable $ge) {
                $outputLogs[] = "Git execution failed ({$ge->getMessage()}), falling back to direct ZIP package update...";
                $canUseGit = false;
            }
        }

        // If not Git or Git pull failed: Use ZIP Fallback (cPanel / Shared Hosting mode)
        if (!$canUseGit) {
            $usedMode = 'zip';
            if (!$repoSlug) {
                return [
                    'success' => false,
                    'output'  => implode("\n\n", $outputLogs) . "\nNo valid repository URL configured in plugin.json to download ZIP archive.",
                    'message' => 'No repository URL configured for download.',
                ];
            }

            $zipSuccess = $this->downloadAndExtractGitHubZip($repoSlug, $latestTag, $dir, $outputLogs, [], 'plugin.json');
            if (!$zipSuccess) {
                return [
                    'success' => false,
                    'output'  => implode("\n\n", $outputLogs),
                    'message' => 'ZIP package update failed for plugin.',
                ];
            }
        }

        clearstatcache(true);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        try {
            // Run plugin database migrations if present
            if (is_dir("{$dir}/database/migrations")) {
                Artisan::call('migrate', [
                    '--path'  => "plugins/{$slug}/database/migrations",
                    '--force' => true,
                ]);
                $outputLogs[] = "=== Migrations ===\n" . Artisan::output();
            }

            // Clear caches
            Artisan::call('view:clear');
            Artisan::call('cache:clear');
            Cache::forget("plugin_update_check_{$slug}");

            // Read new version from plugin.json
            $newVersion = '1.0.0';
            if (file_exists($metaFile)) {
                $freshMeta = json_decode(file_get_contents($metaFile), true) ?: [];
                $newVersion = $freshMeta['version'] ?? '1.0.0';
            }

            return [
                'success'     => true,
                'output'      => implode("\n\n", $outputLogs),
                'new_version' => $newVersion,
                'mode'        => $usedMode,
                'message'     => "Plugin [{$slug}] updated successfully to v{$newVersion} (" . ($usedMode === 'git' ? 'Git Diff' : 'cPanel ZIP Package') . ")!",
            ];
        } catch (Exception $e) {
            Log::error("[UpdateManagerService] Plugin update error for [{$slug}]: {$e->getMessage()}");
            return [
                'success' => false,
                'output'  => implode("\n\n", $outputLogs) . "\n\nError: " . $e->getMessage(),
                'message' => 'Update failed: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Download release ZIP archive from GitHub and extract/merge to target directory
     */
    protected function downloadAndExtractGitHubZip(
        string $repoSlug,
        string $tag,
        string $targetDir,
        array &$outputLogs,
        array $excludes = [],
        ?string $manifestFile = null
    ): bool {
        $tempZip = storage_path('app/temp_update_' . uniqid() . '.zip');
        $tempExtractDir = storage_path('app/temp_extract_' . uniqid());
        $expectedVersion = ltrim(trim($tag), 'v');

        try {
            $candidateUrls = [];
            if ($expectedVersion !== '' && $expectedVersion !== 'main') {
                $candidateUrls[] = "https://github.com/{$repoSlug}/archive/refs/tags/v{$expectedVersion}.zip";
                $candidateUrls[] = "https://github.com/{$repoSlug}/archive/refs/tags/{$expectedVersion}.zip";
            }
            $candidateUrls[] = "https://github.com/{$repoSlug}/archive/refs/heads/main.zip";

            $sourceDir = null;
            $outputLogs[] = "=== Downloading ZIP Package from GitHub [{$repoSlug}] ===";

            foreach ($candidateUrls as $url) {
                $outputLogs[] = "Trying package URL: {$url}";
                $response = Http::withHeaders(['User-Agent' => $this->userAgent])
                    ->timeout(180)
                    ->get($url);

                $body = $response->body();
                if (!$response->successful() || strlen($body) < 100 || !str_starts_with($body, 'PK')) {
                    $outputLogs[] = "Skipped URL (HTTP {$response->status()} or non-ZIP payload).";
                    continue;
                }

                File::ensureDirectoryExists(dirname($tempZip));
                file_put_contents($tempZip, $body);
                $outputLogs[] = "Downloaded package successfully (" . round(strlen($body) / 1024, 1) . " KB).";

                // Extract with ZipArchive
                $zip = new ZipArchive();
                if ($zip->open($tempZip) !== true) {
                    $outputLogs[] = "Warning: Could not open downloaded ZIP archive, trying next source...";
                    @unlink($tempZip);
                    continue;
                }

                if (is_dir($tempExtractDir)) {
                    File::deleteDirectory($tempExtractDir);
                }
                File::ensureDirectoryExists($tempExtractDir);
                $zip->extractTo($tempExtractDir);
                $zip->close();
                @unlink($tempZip);

                // GitHub ZIP archives always contain a root directory (e.g. repo-3.0.2 or repo-main)
                $subDirs = File::directories($tempExtractDir);
                $candidateSource = !empty($subDirs) ? $subDirs[0] : $tempExtractDir;

                // Protect against stale release tags pointing to an older commit than $expectedVersion
                if (
                    $manifestFile
                    && $expectedVersion !== ''
                    && $expectedVersion !== 'main'
                    && str_contains($url, '/refs/tags/')
                    && file_exists($candidateSource . DIRECTORY_SEPARATOR . $manifestFile)
                ) {
                    $archiveManifest = json_decode(file_get_contents($candidateSource . DIRECTORY_SEPARATOR . $manifestFile), true) ?: [];
                    $archiveVersion = ltrim(trim((string) ($archiveManifest['version'] ?? '')), 'v');
                    if ($archiveVersion !== '' && version_compare($archiveVersion, $expectedVersion, '<')) {
                        $outputLogs[] = "Warning: Tag archive contains stale v{$archiveVersion} (expected v{$expectedVersion}); falling back to next source...";
                        File::deleteDirectory($tempExtractDir);
                        continue;
                    }
                }

                $sourceDir = $candidateSource;
                break;
            }

            if (!$sourceDir || !is_dir($sourceDir)) {
                $outputLogs[] = "Error: Failed to download a valid release ZIP from GitHub.";
                return false;
            }

            $outputLogs[] = "=== Extracting and Applying Update Files ===";
            $this->mergeDirectory($sourceDir, $targetDir, $excludes);

            // Clean up temp directory
            File::deleteDirectory($tempExtractDir);
            $outputLogs[] = "Update files applied successfully.";

            return true;
        } catch (\Throwable $e) {
            $outputLogs[] = "Error during ZIP update: " . $e->getMessage();
            @unlink($tempZip);
            if (is_dir($tempExtractDir)) {
                File::deleteDirectory($tempExtractDir);
            }
            return false;
        }
    }

    /**
     * Recursively merge files from source to destination directory with exclusions
     */
    protected function mergeDirectory(string $src, string $dst, array $excludes = [], string $relativePrefix = ''): void
    {
        File::ensureDirectoryExists($dst);
        $items = scandir($src);

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $relativePath = $relativePrefix === '' ? $item : ($relativePrefix . '/' . $item);

            // Check relative path (e.g. "public/storage") or root-level excluded entry (e.g. ".env", "storage", "plugins")
            if (
                in_array($relativePath, $excludes, true)
                || ($relativePrefix === '' && in_array($item, $excludes, true))
            ) {
                continue;
            }

            $srcPath = $src . DIRECTORY_SEPARATOR . $item;
            $dstPath = $dst . DIRECTORY_SEPARATOR . $item;

            if (is_dir($srcPath)) {
                $this->mergeDirectory($srcPath, $dstPath, $excludes, $relativePath);
            } else {
                File::ensureDirectoryExists(dirname($dstPath));
                if (!@copy($srcPath, $dstPath)) {
                    throw new Exception("Failed to write updated file [{$relativePath}]. Check directory/file permissions.");
                }
            }
        }
    }

    /**
     * Fetch release or tag info from GitHub API
     */
    protected function fetchGitHubReleaseInfo(string $repoSlug, string $currentVersion): array
    {
        try {
            $headers = ['User-Agent' => $this->userAgent];
            $token = config('services.github.token') ?? env('GITHUB_TOKEN');
            if (!empty($token)) {
                $headers['Authorization'] = 'Bearer ' . $token;
            }

            // 1. Check GitHub Releases (ignore drafts/prereleases and pick highest semver)
            $releaseData = null;
            $releaseTag = '0.0.0';
            $releasesResponse = Http::withHeaders($headers)
                ->timeout(10)
                ->get("https://api.github.com/repos/{$repoSlug}/releases");

            if ($releasesResponse->successful()) {
                $releases = $releasesResponse->json();
                if (!empty($releases) && is_array($releases)) {
                    $publishedReleases = array_values(array_filter($releases, function ($rel) {
                        return is_array($rel)
                            && empty($rel['draft'])
                            && empty($rel['prerelease'])
                            && !empty($rel['tag_name']);
                    }));

                    usort($publishedReleases, function ($a, $b) {
                        return version_compare(
                            ltrim(trim((string) ($b['tag_name'] ?? '0.0.0')), 'v'),
                            ltrim(trim((string) ($a['tag_name'] ?? '0.0.0')), 'v')
                        );
                    });

                    if (!empty($publishedReleases)) {
                        $releaseData = $publishedReleases[0];
                        $releaseTag = ltrim(trim((string) ($releaseData['tag_name'] ?? '0.0.0')), 'v');
                    }
                }
            }

            // 2. Check GitHub Tags as well (to detect newly pushed tags that may not have a Release object yet)
            $latestTagFromTags = '0.0.0';
            $latestTagName = '';
            $tagsResponse = Http::withHeaders($headers)
                ->timeout(10)
                ->get("https://api.github.com/repos/{$repoSlug}/tags");

            if ($tagsResponse->successful()) {
                $tags = $tagsResponse->json();
                if (!empty($tags) && is_array($tags)) {
                    $tagNames = array_column($tags, 'name');
                    usort($tagNames, function ($a, $b) {
                        return version_compare(ltrim($b, 'v'), ltrim($a, 'v'));
                    });
                    $latestTagName = $tagNames[0];
                    $latestTagFromTags = ltrim(trim($latestTagName), 'v');
                }
            }

            // 3. Compare which one is truly the latest version
            if ($releaseData && version_compare($releaseTag, $latestTagFromTags, '>=')) {
                $hasUpdate = version_compare($releaseTag, $currentVersion, '>');

                return [
                    'has_update'      => $hasUpdate,
                    'current_version' => $currentVersion,
                    'latest_version'  => $releaseTag ?: $currentVersion,
                    'release_name'    => $releaseData['name'] ?? "Release v{$releaseTag}",
                    'release_date'    => !empty($releaseData['published_at']) ? date('d M, Y', strtotime($releaseData['published_at'])) : '-',
                    'changelog_raw'   => $releaseData['body'] ?? 'No release notes provided.',
                    'changelog_html'  => Str::markdown($releaseData['body'] ?? 'No release notes provided.'),
                    'html_url'        => $releaseData['html_url'] ?? "https://github.com/{$repoSlug}",
                    'checked_at'      => now()->format('d M, Y h:i A'),
                ];
            } elseif (!empty($latestTagName)) {
                $hasUpdate = version_compare($latestTagFromTags, $currentVersion, '>');

                // Attempt to fetch CHANGELOG.md from raw.githubusercontent.com (using tag or cache-busting param)
                $changelogRaw = "New release tag v{$latestTagFromTags} is available on GitHub.";
                try {
                    $rawChangelog = Http::timeout(6)->get("https://raw.githubusercontent.com/{$repoSlug}/{$latestTagName}/CHANGELOG.md");
                    if (!$rawChangelog->successful()) {
                        $rawChangelog = Http::timeout(6)->get("https://raw.githubusercontent.com/{$repoSlug}/main/CHANGELOG.md?t=" . time());
                    }
                    if ($rawChangelog->successful() && !empty($rawChangelog->body())) {
                        $changelogRaw = $rawChangelog->body();
                    }
                } catch (Exception $ce) {
                    // ignore and use fallback message
                }

                return [
                    'has_update'      => $hasUpdate,
                    'current_version' => $currentVersion,
                    'latest_version'  => $latestTagFromTags ?: $currentVersion,
                    'release_name'    => "v{$latestTagFromTags}",
                    'release_date'    => 'Latest Tag',
                    'changelog_raw'   => $changelogRaw,
                    'changelog_html'  => Str::markdown($changelogRaw),
                    'html_url'        => "https://github.com/{$repoSlug}/releases/tag/{$latestTagName}",
                    'checked_at'      => now()->format('d M, Y h:i A'),
                ];
            }

            // 4. Rate-Limit Immune CDN Manifest Fallback (via raw.githubusercontent.com)
            // If GitHub REST API is rate-limited (403) or blocked, fetch version directly from raw manifest!
            $manifestFiles = ['version.json', 'plugin.json'];
            foreach ($manifestFiles as $mFile) {
                try {
                    $rawManifest = Http::timeout(6)->get("https://raw.githubusercontent.com/{$repoSlug}/main/{$mFile}?t=" . time());
                    if ($rawManifest->successful() && !empty($rawManifest->json('version'))) {
                        $manifestVer = ltrim(trim($rawManifest->json('version')), 'v');
                        $hasUpdate = version_compare($manifestVer, $currentVersion, '>');

                        $changelogRaw = "New release v{$manifestVer} is available on GitHub.";
                        try {
                            $rawChangelog = Http::timeout(6)->get("https://raw.githubusercontent.com/{$repoSlug}/main/CHANGELOG.md?t=" . time());
                            if ($rawChangelog->successful() && !empty($rawChangelog->body())) {
                                $changelogRaw = $rawChangelog->body();
                            }
                        } catch (Exception $ce) {
                            // ignore
                        }

                        return [
                            'has_update'      => $hasUpdate,
                            'current_version' => $currentVersion,
                            'latest_version'  => $manifestVer,
                            'release_name'    => "v{$manifestVer}",
                            'release_date'    => $rawManifest->json('release_date') ?? 'Latest Release',
                            'changelog_raw'   => $changelogRaw,
                            'changelog_html'  => Str::markdown($changelogRaw),
                            'html_url'        => "https://github.com/{$repoSlug}/releases/tag/v{$manifestVer}",
                            'checked_at'      => now()->format('d M, Y h:i A'),
                        ];
                    }
                } catch (Exception $me) {
                    // continue to next manifest file
                }
            }

            return [
                'has_update'      => false,
                'current_version' => $currentVersion,
                'latest_version'  => $currentVersion,
                'checked_at'      => now()->format('d M, Y h:i A'),
            ];

        } catch (Exception $e) {
            Log::warning("[UpdateManagerService] GitHub check failed for [{$repoSlug}]: {$e->getMessage()}");
            return [
                'has_update'      => false,
                'current_version' => $currentVersion,
                'latest_version'  => $currentVersion,
                'error'           => $e->getMessage(),
                'checked_at'      => now()->format('d M, Y h:i A'),
            ];
        }
    }

    /**
     * Extract owner/repo from GitHub URL
     */
    protected function extractRepoSlug(string $url): ?string
    {
        $url = trim($url);
        // Match https://github.com/owner/repo or git@github.com:owner/repo
        if (preg_match('#github\.com[:/]([a-zA-Z0-9_\-\.]+)/([a-zA-Z0-9_\-\.]+)#', $url, $matches)) {
            $owner = $matches[1];
            $repo  = preg_replace('/\.git$/', '', $matches[2]);
            return "{$owner}/{$repo}";
        }

        return null;
    }
}
