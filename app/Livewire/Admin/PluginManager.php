<?php

namespace App\Livewire\Admin;

use App\Contracts\PluginContract;
use App\Services\UpdateManagerService;
use App\Support\PluginManager as PluginManagerService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Livewire\Component;
use Livewire\WithFileUploads;
use ZipArchive;

class PluginManager extends Component
{
    use WithFileUploads;

    public string $activeTab = 'installed'; // 'installed' | 'marketplace' | 'install' | 'docs'
    public string $installMethod = 'zip';   // 'zip' | 'git' | 'composer'

    // Marketplace state
    public string $marketplaceSearch = '';
    public string $marketplaceCategory = 'all';
    public ?string $installingPluginId = null;

    // Premium Marketplace Activation & Auto-Download Modal state
    public bool $showPremiumInstallModal = false;
    public ?array $premiumPluginTarget = null;
    public string $premiumAuthMode = 'credentials'; // 'credentials' | 'license_key'
    public string $premiumEmail = '';
    public string $premiumPassword = '';
    public string $premiumLicenseKey = '';
    public string $premiumAccessToken = '';

    // 1. Upload ZIP state
    public $zipFile = null;
    public string $uploadLicenseKey = '';

    // 2. Git / GitHub state
    public string $gitUrl = '';
    public string $gitBranch = '';
    public string $gitLicenseKey = '';

    // 3. Composer package state
    public string $composerPackage = '';

    // Console output logger
    public ?string $consoleOutput = null;

    // License modal state
    public string $selectedPluginSlug = '';
    public string $licenseKeyInput = '';

    // Update & Changelog Engine state
    public array $coreUpdateInfo = [];
    public bool $showChangelogModal = false;
    public ?array $activeChangelog = null;
    public bool $isApplyingUpdate = false;

    protected function authorizePluginAction(bool $requireSuperAdmin = false): void
    {
        $user = auth()->user();
        if (! $user) {
            abort(403, 'Unauthorized access to Plugin Manager.');
        }

        if ($requireSuperAdmin) {
            if (! $user->hasRole('Super Admin')) {
                abort(403, 'Super Admin role is required for this action.');
            }

            return;
        }

        if (! hasAccess(['Super Admin'], ['plugin-manager', 'site-setup'])) {
            abort(403, 'Unauthorized access to Plugin Manager.');
        }
    }

    public function mount(): void
    {
        $this->authorizePluginAction();

        $this->checkUpdates(false);
    }

    public function checkUpdates(bool $force = true): void
    {
        $this->authorizePluginAction();

        $updateService = app(UpdateManagerService::class);
        $this->coreUpdateInfo = $updateService->checkCoreUpdate($force);
        $updateService->checkAllPluginsUpdate($force);

        if ($force) {
            flash()->success(__('Checked for updates successfully.'));
        }
    }

    public function getPluginsProperty(): array
    {
        /** @var PluginManagerService $manager */
        $manager = app(PluginManagerService::class);
        /** @var UpdateManagerService $updateService */
        $updateService = app(UpdateManagerService::class);

        $plugins = [];
        foreach ($manager->all() as $plugin) {
            $slug = $plugin->getId();
            $metaPath = base_path("plugins/{$slug}/plugin.json");
            $meta = file_exists($metaPath) ? (json_decode(file_get_contents($metaPath), true) ?: []) : [];

            $requiresLicense = $plugin->requiresLicense();
            $licenseValid = $manager->validateLicense($plugin);
            $licenseInfo = null;
            if ($requiresLicense) {
                $publicKey = config($slug . '.public_key');
                if (! empty($publicKey)) {
                    $licenseInfo = app(\App\Services\PluginLicenseService::class)->verifySignedKey(
                        $plugin->getLicenseKey(),
                        $slug,
                        (string) $publicKey
                    );
                }
            }
            $updateInfo = $updateService->checkPluginUpdate($slug);

            $plugins[] = [
                'id'               => $slug,
                'name'             => $plugin->getName(),
                'version'          => $plugin->getVersion(),
                'description'      => $plugin->getDescription(),
                'author'           => $plugin->getAuthor(),
                'author_url'       => $meta['author_url'] ?? null,
                'requires_license' => $requiresLicense,
                'license_valid'    => $licenseValid,
                'license_info'     => $licenseInfo,
                'license_key'      => $plugin->getLicenseKey(),
                'has_migrations'   => is_dir(base_path("plugins/{$slug}/database/migrations")),
                'has_views'        => ! empty($plugin->getViewNamespaces()),
                'has_routes'       => ! empty($plugin->getRouteFiles()),
                'is_git_repo'      => is_dir(base_path("plugins/{$slug}/.git")),
                'filament_pages'   => count($plugin->getFilamentPages()),
                'update_info'      => $updateInfo,
            ];
        }

        return $plugins;
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Marketplace & Catalog Engine
    // ──────────────────────────────────────────────────────────────────────────
    public function getMarketplacePluginsProperty(): array
    {
        $catalog = Cache::remember('marketplace_catalog_feed', now()->addMinutes(30), function () {
            $url = config('services.marketplace.url', 'https://raw.githubusercontent.com/CodePagol/ISP-Mikrotik-Billing/main/marketplace.json');
            try {
                $response = Http::timeout(10)->get($url . '?v=' . time());
                if ($response->successful() && is_array($response->json())) {
                    return $response->json();
                }
            } catch (\Throwable $e) {
                Log::warning("[PluginManager] Remote marketplace feed error: {$e->getMessage()}");
            }

            // Fallback to local catalog if present
            $localPath = base_path('marketplace.json');
            if (file_exists($localPath)) {
                return json_decode(file_get_contents($localPath), true) ?: [];
            }

            return [];
        });

        $enriched = [];
        foreach ($catalog as $item) {
            $slug = $item['id'] ?? '';
            if (empty($slug)) {
                continue;
            }

            $localMetaPath = base_path("plugins/{$slug}/plugin.json");
            $isInstalled = file_exists($localMetaPath);
            $installedVersion = null;
            $updateAvailable = false;

            if ($isInstalled) {
                $meta = json_decode(file_get_contents($localMetaPath), true) ?: [];
                $installedVersion = $meta['version'] ?? '1.0.0';
                $catalogVersion = $item['version'] ?? '1.0.0';
                if (version_compare($catalogVersion, $installedVersion, '>')) {
                    $updateAvailable = true;
                }
            }

            $item['is_installed'] = $isInstalled;
            $item['installed_version'] = $installedVersion;
            $item['update_available'] = $updateAvailable;

            // Search filter
            if (! empty($this->marketplaceSearch)) {
                $q = strtolower(trim($this->marketplaceSearch));
                $matchName = str_contains(strtolower($item['name'] ?? ''), $q);
                $matchDesc = str_contains(strtolower($item['description'] ?? ''), $q);
                $matchTags = in_array($q, array_map('strtolower', $item['tags'] ?? []));
                if (! $matchName && ! $matchDesc && ! $matchTags) {
                    continue;
                }
            }

            // Category filter
            if ($this->marketplaceCategory !== 'all') {
                if (empty($item['category']) || strtolower($item['category']) !== strtolower($this->marketplaceCategory)) {
                    continue;
                }
            }

            $enriched[] = $item;
        }

        return $enriched;
    }

    public function refreshMarketplace(): void
    {
        Cache::forget('marketplace_catalog_feed');
        flash()->success(__('Marketplace catalog refreshed successfully.'));
    }

    public function openPremiumInstallModal(string $pluginId): void
    {
        $this->authorizePluginAction(true);

        $target = null;
        foreach ($this->marketplacePlugins as $item) {
            if (($item['id'] ?? '') === $pluginId) {
                $target = $item;
                break;
            }
        }

        if (! $target) {
            flash()->error("Plugin [{$pluginId}] not found in marketplace catalog.");
            return;
        }

        $this->premiumPluginTarget = $target;
        $this->premiumAuthMode = 'credentials';
        $this->premiumEmail = auth()->user()?->email ?? '';
        $this->premiumPassword = '';
        $this->premiumLicenseKey = '';
        $this->premiumAccessToken = '';
        $this->showPremiumInstallModal = true;
    }

    public function closePremiumInstallModal(): void
    {
        $this->showPremiumInstallModal = false;
        $this->premiumPluginTarget = null;
        $this->premiumAuthMode = 'credentials';
        $this->premiumEmail = '';
        $this->premiumPassword = '';
        $this->premiumLicenseKey = '';
        $this->premiumAccessToken = '';
    }

    public function installPremiumPlugin(): void
    {
        $this->authorizePluginAction(true);

        if ($this->premiumAuthMode === 'credentials') {
            $this->validate([
                'premiumEmail'    => 'required|email',
                'premiumPassword' => 'required|string|min:4',
            ]);
        } else {
            $this->validate([
                'premiumLicenseKey'  => 'required|string|min:10',
                'premiumEmail'       => 'nullable|email',
                'premiumAccessToken' => 'nullable|string',
            ]);
        }

        if (empty($this->premiumPluginTarget)) {
            flash()->error('No premium plugin selected.');
            return;
        }

        $target      = $this->premiumPluginTarget;
        $pluginId    = $target['id'] ?? '';
        $pluginName  = $target['name'] ?? $pluginId;
        $downloadUrl = $target['download_url'] ?? '';
        $endpoint    = config('services.marketplace.license_download_url') ?: ($target['license_download_endpoint'] ?? '');
        $licenseKey  = trim($this->premiumLicenseKey);
        $email       = trim($this->premiumEmail);
        $accessToken = trim($this->premiumAccessToken);
        $domain      = app(\App\Services\PluginLicenseService::class)->getCurrentDomain();

        $this->installingPluginId = $pluginId;

        try {
            $tempZip = storage_path('app/temp-plugins/' . uniqid('premium_') . '.zip');
            if (! is_dir(dirname($tempZip))) {
                mkdir(dirname($tempZip), 0755, true);
            }

            if ($this->premiumAuthMode === 'credentials') {
                // Email + Password activation via License Server / Cloudflare Worker
                if (empty($endpoint)) {
                    flash()->error('No license activation server configured. Set MARKETPLACE_LICENSE_DOWNLOAD_URL in .env or switch to License Key / GitHub mode.');
                    return;
                }

                $response = Http::timeout(180)->withHeaders([
                    'User-Agent' => 'ISP-Mikrotik-Billing-Premium-Installer',
                ])->post($endpoint, [
                    'plugin'   => $pluginId,
                    'email'    => $email,
                    'password' => $this->premiumPassword,
                    'domain'   => $domain,
                    'version'  => $target['version'] ?? '1.0.0',
                ]);
            } elseif (! empty($accessToken)) {
                // Direct download from private GitHub repository release/archive using PAT
                if (empty($downloadUrl)) {
                    flash()->error("Download URL is missing for plugin [{$pluginId}].");
                    return;
                }

                $response = Http::timeout(180)->withHeaders([
                    'User-Agent'    => 'ISP-Mikrotik-Billing-Premium-Installer',
                    'Authorization' => 'Bearer ' . $accessToken,
                    'Accept'        => 'application/octet-stream, application/vnd.github+json',
                ])->get($downloadUrl);
            } else {
                // Download via vendor license server endpoint using license key
                if (empty($endpoint)) {
                    flash()->error('No license download server configured for this plugin. Please enter a Private Repository Token or upload the ZIP manually.');
                    return;
                }

                $response = Http::timeout(180)->withHeaders([
                    'User-Agent' => 'ISP-Mikrotik-Billing-Premium-Installer',
                ])->post($endpoint, [
                    'plugin'      => $pluginId,
                    'email'       => $email,
                    'license_key' => $licenseKey,
                    'domain'      => $domain,
                    'version'     => $target['version'] ?? '1.0.0',
                ]);
            }

            if (! $response->successful()) {
                $serverMsg = $response->json('message') ?? $response->json('error') ?? ("HTTP " . $response->status());
                flash()->error("Premium activation/download failed: {$serverMsg}");
                return;
            }

            $body = $response->body();
            // Verify response is actually a ZIP archive (magic bytes PK)
            if (strlen($body) < 100 || ! str_starts_with($body, 'PK')) {
                flash()->error('Invalid package received from server. Verify your email, password, license key, or access token.');
                return;
            }

            // Use auto-issued domain-locked license key from header if returned (never store password)
            $issuedKey = trim((string) $response->header('X-License-Key'));
            $keyToStore = $issuedKey !== '' ? $issuedKey : $licenseKey;

            file_put_contents($tempZip, $body);

            [$success, $message] = $this->extractAndInstallZip($tempZip, $keyToStore ?: null);

            if (file_exists($tempZip)) {
                @unlink($tempZip);
            }

            if ($success) {
                Cache::forget('marketplace_catalog_feed');
                flash()->success("Premium plugin [{$pluginName}] activated and installed successfully for domain [{$domain}]!");
                $this->closePremiumInstallModal();
                $this->activeTab = 'installed';
            } else {
                flash()->error($message);
            }
        } catch (\Throwable $e) {
            Log::error("[PluginManager] Premium plugin installation error [{$pluginId}]: {$e->getMessage()}");
            flash()->error("Premium installation failed: " . $e->getMessage());
        } finally {
            $this->premiumPassword = '';
            $this->installingPluginId = null;
        }
    }

    public function installFromMarketplace(string $pluginId): void
    {
        $this->authorizePluginAction(true);

        $this->installingPluginId = $pluginId;

        $target = null;
        foreach ($this->marketplacePlugins as $item) {
            if (($item['id'] ?? '') === $pluginId) {
                $target = $item;
                break;
            }
        }

        if (! $target) {
            flash()->error("Plugin [{$pluginId}] not found in marketplace catalog.");
            $this->installingPluginId = null;
            return;
        }

        $downloadUrl = $target['download_url'] ?? null;
        if (empty($downloadUrl)) {
            flash()->error("Direct download URL not available for plugin [{$pluginId}].");
            $this->installingPluginId = null;
            return;
        }

        try {
            $tempZip = storage_path('app/temp-plugins/' . uniqid('marketplace_') . '.zip');
            if (! is_dir(dirname($tempZip))) {
                mkdir(dirname($tempZip), 0755, true);
            }

            // Download ZIP package
            $response = Http::timeout(180)->withHeaders([
                'User-Agent' => 'ISP-Mikrotik-Billing-Marketplace-Installer',
            ])->get($downloadUrl);

            if (! $response->successful()) {
                flash()->error("Failed to download plugin package: HTTP " . $response->status());
                $this->installingPluginId = null;
                return;
            }

            file_put_contents($tempZip, $response->body());

            // Extract and install using native safe extractor
            [$success, $message] = $this->extractAndInstallZip($tempZip, null);

            if (file_exists($tempZip)) {
                @unlink($tempZip);
            }

            if ($success) {
                Cache::forget('marketplace_catalog_feed');
                $pluginName = $target['name'] ?? $pluginId;
                flash()->success("Plugin [{$pluginName}] installed and activated successfully from Marketplace!");
            } else {
                flash()->error($message);
            }
        } catch (\Throwable $e) {
            Log::error("[PluginManager] Marketplace installation error [{$pluginId}]: {$e->getMessage()}");
            flash()->error("Installation failed: " . $e->getMessage());
        } finally {
            $this->installingPluginId = null;
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // 1. Install via ZIP
    // ──────────────────────────────────────────────────────────────────────────
    public function installZip(): void
    {
        $this->authorizePluginAction(true);

        $this->validate([
            'zipFile' => 'required|file|mimes:zip|max:20480',
        ]);

        $realPath = $this->zipFile->getRealPath();
        [$success, $message] = $this->extractAndInstallZip($realPath, $this->uploadLicenseKey ?: null);

        if ($success) {
            flash()->success($message);
            $this->reset(['zipFile', 'uploadLicenseKey']);
            $this->activeTab = 'installed';
        } else {
            flash()->error($message);
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // 2. Install via Git / GitHub Clone
    // ──────────────────────────────────────────────────────────────────────────
    public function installFromGit(): void
    {
        $this->authorizePluginAction(true);

        $this->validate([
            'gitUrl' => 'required|string',
        ]);

        $this->consoleOutput = null;

        $url = trim($this->gitUrl);

        // Basic security check on URL to prevent command injection
        if (! preg_match('/^(https?:\/\/|git@)[\w\.\-\/@:]+(\.git)?$/', $url)) {
            flash()->error('Invalid Git URL format. Must be a valid HTTP(S) or Git repository URL.');
            return;
        }

        $branch = trim($this->gitBranch);
        if ($branch && ! preg_match('/^[a-zA-Z0-9_\-\.\/]+$/', $branch)) {
            flash()->error('Invalid branch name.');
            return;
        }

        $tempDir = storage_path('app/temp-plugins/' . uniqid('git_'));
        if (! is_dir(dirname($tempDir))) {
            mkdir(dirname($tempDir), 0755, true);
        }

        $branchCmd = $branch ? " -b " . escapeshellarg($branch) : "";
        $cmd = "git clone --depth=1 {$branchCmd} " . escapeshellarg($url) . " " . escapeshellarg($tempDir) . " 2>&1";

        $result = Process::path(base_path())->timeout(180)->run($cmd);
        $output = $result->output();
        $this->consoleOutput = $output;

        if (! $result->successful() || ! is_dir($tempDir)) {
            flash()->error("Git clone failed: " . ($output ?: 'Unknown error. Check Git URL and permissions.'));
            File::deleteDirectory($tempDir);
            return;
        }

        // Validate plugin structure
        $hasPlugin = file_exists($tempDir . '/Plugin.php');
        $hasMeta   = file_exists($tempDir . '/plugin.json');

        if (! $hasPlugin || ! $hasMeta) {
            File::deleteDirectory($tempDir);
            flash()->error('Invalid plugin repository! The repository root must contain both "Plugin.php" and "plugin.json".');
            return;
        }

        $meta = json_decode(file_get_contents($tempDir . '/plugin.json'), true);
        if (empty($meta['id'])) {
            File::deleteDirectory($tempDir);
            flash()->error('plugin.json is missing the required "id" field.');
            return;
        }

        $slug        = $meta['id'];
        $destination = base_path("plugins/{$slug}");

        if (is_dir($destination)) {
            File::deleteDirectory($destination);
        }

        // Move cloned folder to destination
        File::moveDirectory($tempDir, $destination);

        // Store license key if provided
        if (! empty($this->gitLicenseKey)) {
            $this->storeLicenseKey($slug, trim($this->gitLicenseKey));
        }

        // Run migrations if present
        $migrationsPath = $destination . '/database/migrations';
        if (is_dir($migrationsPath)) {
            try {
                Artisan::call('migrate', [
                    '--path'  => "plugins/{$slug}/database/migrations",
                    '--force' => true,
                ]);
            } catch (\Throwable $e) {
                Log::error("[PluginManager] Migration error after git clone [{$slug}]: {$e->getMessage()}");
            }
        }

        $pluginName    = $meta['name'] ?? $slug;
        $pluginVersion = $meta['version'] ?? '1.0.0';

        flash()->success("Plugin [{$pluginName}] v{$pluginVersion} successfully cloned and installed from Git!");
        $this->reset(['gitUrl', 'gitBranch', 'gitLicenseKey']);
        $this->activeTab = 'installed';
    }

    // ──────────────────────────────────────────────────────────────────────────
    // 3. Install via Composer Require
    // ──────────────────────────────────────────────────────────────────────────
    public function installFromComposer(): void
    {
        $this->authorizePluginAction(true);

        $this->validate([
            'composerPackage' => 'required|string',
        ]);

        $this->consoleOutput = null;

        $package = trim($this->composerPackage);

        // Validate package name (vendor/package or vendor/package:^1.0)
        if (! preg_match('/^[a-z0-9\-_.]+\/[a-z0-9\-_.]+(:\S+)?$/i', $package)) {
            flash()->error('Invalid Composer package format. Example: vendor/package or vendor/package:^1.0');
            return;
        }

        // Run composer require
        $cmd = "composer require " . escapeshellarg($package) . " --no-interaction 2>&1";
        $result = Process::path(base_path())->timeout(300)->run($cmd);
        $output = $result->output();
        $this->consoleOutput = $output;

        if ($result->successful()) {
            flash()->success("Composer package [{$package}] installed successfully!");
            $this->reset(['composerPackage']);
            $this->activeTab = 'installed';
        } else {
            flash()->error("Composer require failed. Please check the console output below.");
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // 4. Git Pull / Update existing plugin
    // ──────────────────────────────────────────────────────────────────────────
    public function pullGitUpdate(string $slug): void
    {
        $this->authorizePluginAction(true);

        $this->consoleOutput = null;

        $dir = base_path("plugins/{$slug}");
        if (! is_dir($dir . '/.git')) {
            flash()->error("Plugin [{$slug}] is not a Git repository.");
            return;
        }

        $result = Process::path($dir)->timeout(120)->run('git pull 2>&1');
        $output = $result->output();
        $this->consoleOutput = $output;

        if ($result->successful()) {
            // Run migrations if updated
            if (is_dir($dir . '/database/migrations')) {
                Artisan::call('migrate', [
                    '--path'  => "plugins/{$slug}/database/migrations",
                    '--force' => true,
                ]);
            }
            flash()->success("Git update completed for [{$slug}]: " . trim($output));
        } else {
            flash()->error("Git pull failed: " . trim($output));
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // 5. GitHub Release & Changelog Update Engine
    // ──────────────────────────────────────────────────────────────────────────
    public function openPluginChangelog(string $slug): void
    {
        $updateService = app(UpdateManagerService::class);
        $updateInfo = $updateService->checkPluginUpdate($slug);

        $manager = app(PluginManagerService::class);
        $plugin  = $manager->get($slug);

        $this->activeChangelog = [
            'type'            => 'plugin',
            'slug'            => $slug,
            'name'            => $plugin ? $plugin->getName() : $slug,
            'current_version' => $updateInfo['current_version'] ?? '1.0.0',
            'latest_version'  => $updateInfo['latest_version'] ?? '1.0.0',
            'release_name'    => $updateInfo['release_name'] ?? 'Latest Release',
            'release_date'    => $updateInfo['release_date'] ?? '-',
            'changelog_html'  => $updateInfo['changelog_html'] ?? '<p>No changelog details provided.</p>',
            'html_url'        => $updateInfo['html_url'] ?? '',
        ];

        $this->showChangelogModal = true;
    }

    public function openCoreChangelog(): void
    {
        $updateService = app(UpdateManagerService::class);
        $updateInfo = $this->coreUpdateInfo ?: $updateService->checkCoreUpdate();

        $this->activeChangelog = [
            'type'            => 'core',
            'slug'            => 'core',
            'name'            => 'ISP Mikrotik Billing Core',
            'current_version' => $updateInfo['current_version'] ?? '2.0.0',
            'latest_version'  => $updateInfo['latest_version'] ?? '2.0.0',
            'release_name'    => $updateInfo['release_name'] ?? 'Latest Release',
            'release_date'    => $updateInfo['release_date'] ?? '-',
            'changelog_html'  => $updateInfo['changelog_html'] ?? '<p>No changelog details provided.</p>',
            'html_url'        => $updateInfo['html_url'] ?? '',
        ];

        $this->showChangelogModal = true;
    }

    public function closeChangelogModal(): void
    {
        $this->showChangelogModal = false;
        $this->activeChangelog = null;
        $this->isApplyingUpdate = false;
    }

    public function applyUpdate(): void
    {
        $this->authorizePluginAction(true);

        if (empty($this->activeChangelog)) {
            return;
        }

        $this->isApplyingUpdate = true;
        $updateService = app(UpdateManagerService::class);

        if ($this->activeChangelog['type'] === 'core') {
            $result = $updateService->performCoreUpdate();
            $this->consoleOutput = $result['output'] ?? '';

            if ($result['success']) {
                flash()->success($result['message']);
                $this->checkUpdates(true);
                $this->closeChangelogModal();

                $redirectUrl = request()->header('Referer')
                    ?: (\Illuminate\Support\Facades\Route::has('admin.plugins') ? route('admin.plugins') : route('site-settings'));
                $this->redirect($redirectUrl, navigate: false);
                return;
            } else {
                flash()->error($result['message']);
            }
        } elseif ($this->activeChangelog['type'] === 'plugin') {
            $slug = $this->activeChangelog['slug'];
            $result = $updateService->performPluginUpdate($slug);
            $this->consoleOutput = $result['output'] ?? '';

            if ($result['success']) {
                flash()->success($result['message']);
                $this->checkUpdates(true);
            } else {
                flash()->error($result['message']);
            }
        }

        $this->closeChangelogModal();
    }

    // ──────────────────────────────────────────────────────────────────────────
    // License Key Management
    // ──────────────────────────────────────────────────────────────────────────
    public function openLicenseModal(string $slug): void
    {
        $this->authorizePluginAction();

        $this->selectedPluginSlug = $slug;
        $manager = app(PluginManagerService::class);
        $plugin  = $manager->get($slug);
        $this->licenseKeyInput = $plugin ? ($plugin->getLicenseKey() ?? '') : '';
    }

    public function saveLicenseKey(): void
    {
        $this->authorizePluginAction();

        if (empty($this->selectedPluginSlug)) {
            return;
        }

        $slug = $this->selectedPluginSlug;
        $key  = trim($this->licenseKeyInput);
        $this->storeLicenseKey($slug, $key);

        cache()->forget('plugin_license_' . $slug . '_' . md5($key));

        $manager = app(PluginManagerService::class);
        $plugin  = $manager->get($slug);

        if ($plugin && $manager->validateLicense($plugin)) {
            flash()->success("License key for [{$slug}] verified and activated!");
        } else {
            $publicKey = config($slug . '.public_key');
            $reason = 'Invalid license key.';
            if (! empty($publicKey)) {
                $check = app(\App\Services\PluginLicenseService::class)->verifySignedKey($key, $slug, (string) $publicKey);
                $reason = $check['reason'] ?? $reason;
            }
            flash()->error("License saved, but verification failed for [{$slug}]: {$reason}");
        }

        $this->selectedPluginSlug = '';
        $this->licenseKeyInput = '';
    }

    public function runMigrations(string $slug): void
    {
        $this->authorizePluginAction(true);

        $path = "plugins/{$slug}/database/migrations";
        if (! is_dir(base_path($path))) {
            flash()->error("No database migrations found for [{$slug}].");
            return;
        }

        try {
            Artisan::call('migrate', [
                '--path'  => $path,
                '--force' => true,
            ]);
            $output = trim(Artisan::output());
            flash()->success("Migrations for [{$slug}] completed: " . ($output ?: 'Nothing to migrate.'));
        } catch (\Throwable $e) {
            flash()->error("Migration failed: " . $e->getMessage());
        }
    }

    public function uninstallPlugin(string $slug): void
    {
        $this->authorizePluginAction(true);

        /** @var PluginManagerService $manager */
        $manager = app(PluginManagerService::class);
        $plugin = $manager->get($slug);

        if ($plugin) {
            try {
                $plugin->uninstall();
            } catch (\Throwable $e) {
                Log::warning("[PluginManager] Uninstall callback failed for [{$slug}]: {$e->getMessage()}");
            }
        }

        $dir = base_path("plugins/{$slug}");
        if (is_dir($dir)) {
            File::deleteDirectory($dir);
            flash()->success("Plugin [{$slug}] has been removed successfully.");
        } else {
            flash()->error("Plugin directory for [{$slug}] not found.");
        }
    }

    protected function extractAndInstallZip(string $zipPath, ?string $licenseKey = null): array
    {
        if (! class_exists(ZipArchive::class)) {
            return [false, 'PHP ZipArchive extension is not installed on this server.'];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return [false, 'Could not open ZIP file. It may be corrupted.'];
        }

        $hasPlugin = false;
        $hasMeta = false;
        $pluginJsonRaw = null;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_ends_with($name, '/Plugin.php') || $name === 'Plugin.php') {
                $hasPlugin = true;
            }
            if (str_ends_with($name, '/plugin.json') || $name === 'plugin.json') {
                $hasMeta = true;
                $pluginJsonRaw = $zip->getFromIndex($i);
            }
        }

        if (! $hasPlugin || ! $hasMeta) {
            $zip->close();
            return [false, 'Invalid plugin package. The ZIP must contain Plugin.php and plugin.json.'];
        }

        $meta = json_decode($pluginJsonRaw, true);
        if (empty($meta['id'])) {
            $zip->close();
            return [false, 'plugin.json is missing the required "id" field.'];
        }

        $slug = preg_replace('/[^a-zA-Z0-9_\-]/', '', $meta['id']);
        if (empty($slug)) {
            $zip->close();
            return [false, 'plugin.json has an invalid "id" format.'];
        }

        $destination = base_path("plugins/{$slug}");

        $topLevelFolder = '';
        $firstName = $zip->getNameIndex(0);
        if (str_contains($firstName, '/')) {
            $topLevelFolder = explode('/', $firstName)[0] . '/';
        }

        if (! is_dir($destination)) {
            mkdir($destination, 0755, true);
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $relativePath = $topLevelFolder ? substr($name, strlen($topLevelFolder)) : $name;

            // Prevent Zip Slip / path traversal
            if (str_contains($relativePath, '..') || str_starts_with($relativePath, '/') || str_starts_with($relativePath, '\\')) {
                continue;
            }

            if ($relativePath === '' || str_ends_with($relativePath, '/')) {
                $dir = $destination . '/' . $relativePath;
                if (! is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }
                continue;
            }

            $targetPath = $destination . '/' . $relativePath;
            $targetDir  = dirname($targetPath);
            if (! is_dir($targetDir)) {
                mkdir($targetDir, 0755, true);
            }

            file_put_contents($targetPath, $zip->getFromIndex($i));
        }

        $zip->close();

        if ($licenseKey) {
            $this->storeLicenseKey($slug, $licenseKey);
        }

        $migrationsPath = $destination . '/database/migrations';
        if (is_dir($migrationsPath)) {
            try {
                Artisan::call('migrate', [
                    '--path'  => "plugins/{$slug}/database/migrations",
                    '--force' => true,
                ]);
            } catch (\Throwable $e) {
                Log::error("[PluginManager] Migration error for [{$slug}]: {$e->getMessage()}");
            }
        }

        $pluginName    = $meta['name'] ?? $slug;
        $pluginVersion = $meta['version'] ?? '1.0.0';

        return [true, "Plugin [{$pluginName}] v{$pluginVersion} installed successfully!"];
    }

    protected function storeLicenseKey(string $slug, string $key): void
    {
        $envKey  = 'PLUGIN_LICENSE_' . strtoupper(str_replace('-', '_', $slug));
        $envPath = base_path('.env');

        if (! file_exists($envPath)) {
            return;
        }

        // Strip newlines / control chars and escape quotes/backslashes to prevent .env injection
        $cleanKey = preg_replace('/[\r\n\0]/', '', trim($key));
        $safeQuoted = '"' . str_replace(['\\', '"'], ['\\\\', '\"'], $cleanKey) . '"';

        $content = file_get_contents($envPath);
        $escaped = preg_quote($envKey, '/');

        if (preg_match("/^{$escaped}=.*/m", $content)) {
            $content = preg_replace_callback(
                "/^{$escaped}=.*/m",
                fn () => "{$envKey}={$safeQuoted}",
                $content
            );
        } else {
            $content .= "\n{$envKey}={$safeQuoted}\n";
        }

        file_put_contents($envPath, $content);

        // Immediately reflect the saved key in the current runtime request
        putenv("{$envKey}={$cleanKey}");
        $_ENV[$envKey] = $cleanKey;
        $_SERVER[$envKey] = $cleanKey;
        config()->set("plugins.licenses.{$slug}", $cleanKey);
    }

    public function render()
    {
        return view('livewire.admin.plugin-manager', [
            'plugins' => $this->plugins,
        ])->layout('layouts.app');
    }
}
