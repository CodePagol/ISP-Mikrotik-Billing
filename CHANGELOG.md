# Changelog

All notable changes to the **ISP Mikrotik Billing** project will be documented in this file.

---

## [v3.0.2] - 2026-12-30 - Configurable Customer Search Statuses, Server-Side Customer List Performance & Avatar Polish

### 🔍 Configurable Per-Page Customer Search Status Filter
- **Independent Site Settings Control (`Billing & Invoice`):** Added per-module **Customer Search Status Filter** settings allowing admins to choose different searchable customer statuses (`Active`, `Pending`, `Disabled`, `Free`, `Inactive`, and `Deleted / Archived` for Summary) separately for each search page with global and per-row quick presets.
- **Supported Search Pages:** Independently configurable for **Payment Collection**, **Pay Edit (`CollectionEdit`)**, **Payment Invoice**, **Customer Summary** (including optional trashed/historical deleted records), and **SMS Customer Search**.
- **Search Scope & Reseller Isolation Fix:** Wrapped `CustomersInfo::scopeSearch()` `OR` predicates in a grouped query and fixed the address field typo (`input_type_text`) and status badges in the shared customer search dropdown.

### ⚡ Customer List Performance, Filter Reliability & Avatar Polish
- **True Server-Side Pagination & Fast Joins:** Enabled `serverSide: true`, `deferRender: true`, and `searchDelay: 350` on both Admin and Reseller Customer Lists, replacing `whereHas` subqueries with indexed `LEFT JOIN` queries, precomputed row permissions, single-pass ID encryption, lean JSON payloads, and a single SQL aggregate query for accurate footer **Grand Totals**.
- **Database Performance Indexes:** Added an idempotent migration indexing `customers_infos` (`status`, `deleted_at`, `customer_name`, `mobile`), `p_p_p_secrets` (`router_name`, `status`, `username`), and `billing_infos` (`paid_amount`, `auto_disable_date`).
- **Eliminated Tab + Router Switching Bugs:** Aborts stale in-flight AJAX requests with sequence guards, removes redundant `table.clear().draw()` reloads, adds `defaultContent` + flat non-null fields for nullable PPPoE/billing relations, preserves filter bar state across Livewire updates (`wire:ignore`), and prevents duplicate SPA navigation listeners.
- **Circular Responsive Avatars:** Enforced `1:1` circular aspect ratio (`flex-shrink-0`, `aspect-ratio: 1/1`, `object-fit: cover`, responsive `clamp()` sizing) so customer avatars never stretch or squish on narrow viewports.

### 🛠️ MikroTik Hotspot & UI Polish
- **Hotspot Manager Profile & SSH Parser Fix:** Fixed `Cannot access offset of type string on string` crash in Hotspot Manager by removing invalid `show-sensitive` flags on `/ip/hotspot/user/profile`, prioritizing RouterOS terse parsing over `Flags:` colon lines, supporting default (`*`) and extended flags, detecting multi-line CLI errors, and guarding non-array items in `MikrotikController::getItems()`.
- **Error Modal Controls:** Added iframe-aware Close and Reload buttons to the global error layout for cleaner Livewire error recovery.

---

## [v3.0.1] - 2026-12-27 - Security Hardening, Billing Reliability & UI Enhancements

### 🛡️ Security Hardening & Audit Fixes
- **Authorization & Access Protection:** Hardened admin and reseller access boundaries across backups, payment callbacks, reseller operations, and collection management (preventing cross-reseller delete access).
- **MikroTik API & SSH Stability:** Improved error trap detection, stateless SSH index handling, and terse output parsing for more reliable router management.

### 💳 Billing & Payment Reliability
- **Resilient Payment Commits:** Payments are now safely committed and deduplicated even if a router is temporarily unreachable, with renewal date overflow bugs fixed.
- **Payment Endpoint & Verification Fixes:** Updated live payment gateway endpoint configuration and tightened callback/webhook validation.
- **Reseller Improvements:** Fixed upfront voucher cancellation refunds to return the exact discounted cost and allowed independent resellers to create custom packages with matching names.

### 🔌 Plugin Manager & Marketplace
- **Improved Plugin Management:** Streamlined Plugin Manager activation and Marketplace experience while keeping standalone plugins isolated under `/plugins/`.

### 🎨 UI / UX Improvements
- **Main Site Setup & Media Uploads:** Upgraded Brand Assets, Invoice Media, Terms, and Log Router settings to full Filament forms with native image previews, fixed-ratio Image Editor, and reliable post-save preview restoration.
- **Responsive Image Editor & Loading Overlay:** Fixed the Filament Image Editor modal positioning and small-screen layout with a sticky Save/Cancel footer, and raised the global Save loading overlay above the sidebar and navbar.
- **User Profile Dashboard Refresh:** Polished the user profile cards, responsive 1/2/3/4-column permissions grid, 1-line horizontal form fields, compact browser session list, and tabbed header design.

---

## [v3.0.0] - 2026-11-14 - Developer Plugin Architecture, Smart Dual-Engine Updater & UI Responsiveness

### 🌟 Major Release Highlights

- **🔌 Extensible Developer Plugin Architecture & Ecosystem:**
  - **Modular Decoupled Design:** Developers can now build, publish, and monetize custom extensions independently inside `plugins/{slug}/` without modifying core system files.
  - **Standardized Plugin Manifest & Lifecycle:** Support for standard `plugin.json` (metadata, author, version, dependencies, license requirement, GitHub repository) and `Plugin.php` (hooks for `boot()`, `register()`, and `uninstall()`).
  - **Autonomous Database & Routing:** Plugins support their own database migrations (`plugins/{slug}/database/migrations`), dedicated routes (`web.php`, `api.php`), and Blade views.
  - **3 Modular Installation Methods for Admins & Developers:**
    1. **ZIP Archive Upload:** Upload pre-packaged plugins directly via admin UI.
    2. **GitHub / Git URL Clone:** Instant 1-click clone from any public or private Git repository with custom branch selection.
    3. **Composer Package Installation:** Install official or third-party extensions directly through Composer.
  - **In-App Developer Guide:** Embedded documentation tab inside **Plugin Manager &rarr; Developer Guide** with starter templates, directory hierarchy, and hook references.
  - **Commercial Licensing Guard:** Built-in licensing validation system for developers to safeguard commercial and proprietary extensions.
  - **Independent Plugin Versioning & 1-Click Updates:** Plugins in standalone repositories (e.g., `ISP-Billing-inventory-manager`) can be versioned and updated independently via the update engine without requiring a core system redeployment.

- **Smart Dual-Engine Update System:**
  - Automated detection of Git vs cPanel / Shared Hosting environments.
  - **Git Mode:** Ultra-fast, bandwidth-saving diff-only update via `git pull origin main`.
  - **cPanel Safe ZIP Fallback Mode:** Seamless 1-click update without Git CLI using native PHP `ZipArchive`.
  - **Zero-Loss Data Protection:** Strictly guards `.env`, `storage/` (customer files, logs, backups), `plugins/`, and database configurations during core updates.
- **Auto-Updating Super Admin Notification Engine:**
  - Real-time notification badge in the header navbar alerting Super Admins when new versions are published on GitHub.
  - Interactive popup modal displaying release notes and changelog before updating.
- **Dependency Clean & Vendor Optimization:**
  - Removed dead/unused packages (`laravel/socialite`, `laravel/pennant`, `laravel/scout`, `phpoffice/phpspreadsheet`, `spatie/laravel-backup-server`, `pestphp/pest-plugin`, and orphaned `Plugins` namespace).
  - Cleaned `composer.lock` achieving 0 warnings on `composer validate`.
- **100% Responsive Adaptive UI Across All Modals:**
  - Pin-fixed header & sticky footer architecture with smooth scrolling bodies (`min-height: 0`, `overflow-y: auto`).
  - Dynamic viewport height support (`100dvh`) eliminating overflow and zoom issues on mobile/tablet devices.

---

## [v2.0.0] - 2026-10-01 - Pay-Bridge Integration, Security Hardening & Bug Fixes

### 🚀 New Features
- **Pay-Bridge Payment Gateway Integration:** Integrated modern `codepagol/pay-bridge` payment driver package.
- **Universal Storage Symlink Manager:** Dynamic symbolic link manager for VPS, cPanel primary domain, Addon domains, and subdomains.
- **Standalone cPanel Helper:** Added `scripts/cpanel-storage-link.php`.

### 🛡️ Security Hardening
- **bKash IPN Forgery Mitigation:** 6-layer security gate with HMAC-SHA256 signature verification and Query Payment API validation.
- **Eliminated Obfuscated Code (`eval`):** Replaced legacy `eval()` with transparent Attribution Guard under AGPL-3.0 compliance.

### 🐛 Bug Fixes
- **Console Scheduler Fix:** Resolved scheduler `withoutOverlapping` name exception.
- **Hotspot Analytics Date Bug:** Fixed Carbon object mutation in `HotspotManager`.
