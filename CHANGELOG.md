# Changelog

All notable changes to the **ISP Mikrotik Billing** project will be documented in this file.

---

## [v3.0.3] - 2026-12-30 - Monthly & Advance Billing Fixes, Extra Days Activation Modal, Full Static IP Support & Free Customer Automation

### 💳 Monthly & Advance Billing Reliability
- **Fixed Inactive Customer Phantom Billing:** `ScheduledTasksController::createMonthlyBill()` no longer charges recurring monthly rent for unbilled `inactive`, `disable`, `pending`, or `free` customers without `continue_bill`, while preserving idempotent mid-month deactivation settlement and skipping soft-deleted customers.
- **Fixed Advance Double-Charging & Negative Dues:** `generateBillForActivation()` now preserves opening advance credit cleanly across month-end reconciliation, preserves pre-activation current-month collections and discounts, subtracts missed-month collections during disabled backfill, and clamps `total_amount`/`due_amount` to `>= 0` across billing forms.
- **Fixed Unpaid Scope & Address Property Crash:** Updated `BillingInfo::scopeUnpaid()` to check `due_amount > 0` (covering partial payments cleanly) and fixed the `Undefined property: stdClass::$input_type_test` crash across Customer Summary, Payment Collection, and Collection Edit views.

### ⚡ Enable Customer & Extra Days Bill Modal (Admin & Reseller)
- **Pro-Rata Extra Days Billing (`ProRataBridgeService`):** Added plain-language activation billing options (**Normal Enable**, **Extra Days Only**, and **Extra + Full Month**) so customers returning mid-cycle can be billed accurately for gap days while keeping their fixed billing cycle day intact with zero double-billing on the 1st of the month.
- **Compact Native Bootstrap 5 Modal (`HandlesEnableCustomerModal`):** Built a single-screen, scroll-free native modal with Bootstrap `btn-check` toggle buttons, live-editable **Auto Disable Date**, **Auto Disable Month**, **Auto Disable** On/Off toggle, **Package** selector with auto-fill + custom editable **Monthly Bill**, two-way synced **Extra Days Charge / Total**, and optional **Collect Cash Now**.
- **Unified Pending Workflow & Permission-Based Reseller Activation:** Assigning PPPoE or Static IP in `Edit Customer` now creates disabled router entries and moves customers to `pending` (preserving existing fixed cycle dates), removes the direct `Active` status bypass from `Edit Customer`, and gives Resellers the Enable button/modal strictly based on `enable-customer` / `enable-pending-customer` permissions.

### 🌐 Static IP End-to-End Bug Fixes & Free Customer Automation
- **Fixed Static IP Lifecycle Everywhere:** Fixed the broken pipe-delimited `bandwidth` regex (`(M|K)` → array rule `[KMGkmg]`) that crashed Static IP forms in `EditCustomer` and `NewCustomer`, added service-aware MikroTik helpers (`enableCustomerConnection`, `disableCustomerConnection`, `removeCustomerConnection`) so Static IP customers always use `/queue simple` instead of `/ppp secret`, fixed NULL password DB errors, linked `ppp_user_id`, fixed Static inline edits (`target`, `max-limit`, `name`, `comment`), and fixed `Profile / Interface` dropdown loading.
- **Free Customer Auto Rules:** Marking a customer as `free` automatically resets `monthly_rent` to `0` (recalculating totals and syncing current-month `PaymentSummary`); adding a positive `monthly_rent` to a `free` customer via Bill Update or Edit Customer automatically converts them back to `active` and syncs their current-month bill.

### 💳 মাসিক ও অ্যাডভান্স বিলিং ফিক্স (Monthly & Advance Billing Reliability)
- **Inactive কাস্টমারের অযথা বিল বন্ধ:** `ScheduledTasksController::createMonthlyBill()` এখন `continue_bill` বন্ধ থাকা `inactive`, `disable`, `pending` বা `free` কাস্টমারদের ওপর নতুন মাসিক ভাড়া চার্জ করবে না; মাসের মাঝখানে বন্ধ হওয়া কাস্টমারদের হিসাব একবারই সঠিকভাবে সেটেল হবে এবং ডিলিট করা কাস্টমার স্কিপ হবে।
- **অ্যাডভান্স ডাবল-চার্জ ও নেগেটিভ ডিউ ফিক্স:** `generateBillForActivation()` এখন ওপেনিং অ্যাডভান্স ব্যালেন্স ঠিক রেখে মাস শেষে ডাবল-চার্জ রোধ করে, অ্যাক্টিভেশনের আগের চলতি মাসের কালেকশন ও ডিসকাউন্ট সংরক্ষণ করে, এবং `total_amount` / `due_amount` শূন্যের নিচে নামতে দেয় না।
- **আংশিক পেমেন্ট স্কোপ ও ঠিকানা এরর ফিক্স:** `BillingInfo::scopeUnpaid()` এখন `due_amount > 0` অনুযায়ী চেক করে এবং Customer Summary, Payment Collection ও Collection Edit ভিউতে `Undefined property: stdClass::$input_type_test` এরর সমাধান করা হয়েছে।

### ⚡ Enable Customer ও Extra Days বিল মোডাল (অ্যাডমিন ও রিসেলার)
- **বাড়তি দিনের বিলিং (`ProRataBridgeService`):** সহজ ভাষায় ৩টি অ্যাক্টিভেশন অপশন (**Normal Enable**, **Extra Days Only**, **Extra + Full Month**) যুক্ত করা হয়েছে, যাতে মাসের মাঝখানে বা শেষে ফিরে আসা কাস্টমারদের বাড়তি দিনের চার্জ নিয়ে ফিক্সড সাইকেল ডেট ঠিক রাখা যায় এবং মাসের ১ তারিখে ডাবল বিল না হয়।
- **কমপ্যাক্ট নেটিভ Bootstrap 5 মোডাল (`HandlesEnableCustomerModal`):** স্ক্রল-মুক্ত এক স্ক্রিনের ক্লিন মোডালে Bootstrap `btn-check` বাটন, লাইভ এডিটেবল **Auto Disable Date**, **Auto Disable Month**, **Auto Disable (On/Off)**, **Package** সিলেকশনসহ ম্যানুয়ালি এডিটেবল **Monthly Bill**, ২-ওয়ে সিঙ্কড **Extra Days Charge / Total** এবং **Collect Cash Now** সুবিধা যুক্ত করা হয়েছে।
- **ইউনিফায়েড Pending ফ্লো ও রিসেলার পারমিশন:** `Edit Customer` থেকে PPPoE বা Static IP সেভ করলে রাউটারে `disabled=yes` হয়ে কাস্টমার `pending`-এ চলে যাবে (পুরোনো সাইকেল ডেট অক্ষুণ্ণ রেখে), `Edit Customer` থেকে সরাসরি `Active` অপশন সরানো হয়েছে, এবং রিসেলাররা `enable-customer` / `enable-pending-customer` পারমিশনের ভিত্তিতেই Enable বাটন ব্যবহার করতে পারবেন।

### 🌐 Static IP সম্পূর্ণ বাগ ফিক্স ও Free কাস্টমার অটোমেশন
- **Static IP-এর সকল বাগ সমাধান:** `EditCustomer` ও `NewCustomer`-এ `bandwidth` ভ্যালিডেশন রেজেক্স ক্র্যাশ (`(M|K)` → অ্যারে রুল `[KMGkmg]`), NULL পাসওয়ার্ড DB এরর ও `ppp_user_id` লিংক ফিক্স করা হয়েছে। সার্ভিস-অ্যাওয়্যার MikroTik হেল্পারের মাধ্যমে Static IP কাস্টমারের এনাবল, ডিজেবল, এডিট ও ডিলিট সব জায়গায় `/queue simple` সঠিকভাবে কাজ করবে এবং `Profile / Interface` ড্রপডাউন বাগ ঠিক করা হয়েছে।
- **Free কাস্টমার অটো রুল:** কোনো কাস্টমারকে `free` করলে তার `monthly_rent` স্বয়ংক্রিয়ভাবে `0` হয়ে যাবে; আর কোনো `free` কাস্টমারের মাসিক বিল (`monthly_rent > 0`) যোগ করলে (Bill Update বা Edit Customer থেকে) কাস্টমার স্বয়ংক্রিয়ভাবে `active` হয়ে চলতি মাসের বিল সিঙ্ক হয়ে যাবে।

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

### 🛠️ MikroTik Hotspot, Live Updater & UI Polish
- **Hotspot Manager Profile & SSH Parser Fix:** Fixed `Cannot access offset of type string on string` crash in Hotspot Manager by removing invalid `show-sensitive` flags on `/ip/hotspot/user/profile`, prioritizing RouterOS terse parsing over `Flags:` colon lines, supporting default (`*`) and extended flags, detecting multi-line CLI errors, and guarding non-array items in `MikrotikController::getItems()`.
- **Live Core Updater Hardening:** Added stale tag archive detection (automatically falls back to `main.zip` if a release tag ZIP contains an older `version.json`), ZIP signature (`PK`) verification, post-update version verification, `git -c core.fileMode=false` handling, OPcache reset, semver release sorting, and short error-cache TTL.
- **Error Modal Controls:** Added iframe-aware Close and Reload buttons to the global error layout for cleaner Livewire error recovery.

### 🔍 পেজ-ভিত্তিক কাস্টমার সার্চ স্ট্যাটাস ফিল্টার (Configurable Per-Page Customer Search Status Filter)
- **স্বতন্ত্র সাইট সেটিংস কন্ট্রোল (`Billing & Invoice`):** প্রতিটি সার্চ পেজের জন্য আলাদা আলাদা **Customer Search Status Filter** সেটিংস যুক্ত করা হয়েছে, যাতে অ্যাডমিনরা প্রতি পেজের জন্য পৃথকভাবে কাস্টমার স্ট্যাটাস (`Active`, `Pending`, `Disabled`, `Free`, `Inactive` এবং Summary-এর জন্য `Deleted / Archived`) নির্ধারণ করতে পারেন। সাথে গ্লোবাল ও প্রতি-সারির কুইক প্রিসেট বাটনও দেওয়া হয়েছে।
- **সমর্থিত সার্চ পেজসমূহ:** **Payment Collection**, **Pay Edit (`CollectionEdit`)**, **Payment Invoice**, **Customer Summary** (আর্কাইভ/ডিলিটেড রেকর্ডসহ) এবং **SMS Customer Search** — প্রতিটি পেজের জন্য আলাদা স্ট্যাটাস কনফিগার করা যাবে।
- **সার্চ স্কোপ ও রিসেলার আইসোলেশন ফিক্স:** `CustomersInfo::scopeSearch()`-এর `OR` কন্ডিশনগুলোকে গ্রুপড কুয়েরিতে আবদ্ধ করা হয়েছে এবং শেয়ার্ড কাস্টমার সার্চ ড্রপডাউনে ঠিকানা ফিল্ডের টাইপো (`input_type_text`) ও স্ট্যাটাস ব্যাজ ফিক্স করা হয়েছে।

### ⚡ কাস্টমার লিস্ট পারফরম্যান্স, ফিল্টার নির্ভরযোগ্যতা ও অ্যাভাটার উন্নয়ন (Customer List Performance, Filter Reliability & Avatar Polish)
- **সার্ভার-সাইড পেজিনেশন ও দ্রুত জয়েন কুয়েরি:** অ্যাডমিন এবং রিসেলার উভয় কাস্টমার লিস্টে `serverSide: true`, `deferRender: true` এবং `searchDelay: 350` চালু করা হয়েছে। ধীরগতির `whereHas` সাবকুয়েরির বদলে ইনডেক্সড `LEFT JOIN`, প্রি-কম্পিউটেড পারমিশন, সিঙ্গেল-পাস আইডি এনক্রিপশন, হালকা JSON পেলোড এবং ফুটার **Grand Totals**-এর জন্য একটিমাত্র SQL অ্যাগ্রিগেট কুয়েরি ব্যবহার করা হয়েছে।
- **ডাটাবেস পারফরম্যান্স ইনডেক্স:** `customers_infos` (`status`, `deleted_at`, `customer_name`, `mobile`), `p_p_p_secrets` (`router_name`, `status`, `username`) এবং `billing_infos` (`paid_amount`, `auto_disable_date`) টেবিলের জন্য নিরাপদ (idempotent) ইনডেক্স মাইগ্রেশন যোগ করা হয়েছে।
- **ট্যাব ও রাউটার সুইচিং বাগ সমাধান:** পুরোনো ইন-ফ্লাইট AJAX রিকোয়েস্ট স্বয়ংক্রিয়ভাবে বাতিল (abort) করার সিকোয়েন্স গার্ড যোগ করা হয়েছে, অপ্রয়োজনীয় `table.clear().draw()` রিলোড সরানো হয়েছে, নাল PPPoE/বিলিং রিলেশনের জন্য `defaultContent` ও নন-নাল ফিল্ড যোগ করা হয়েছে, Livewire আপডেটে ফিল্টার বারের অবস্থা সংরক্ষণ (`wire:ignore`) এবং ডুপ্লিকেট SPA ন্যাভিগেশন লিসেনার প্রতিরোধ করা হয়েছে।
- **নিখুঁত গোলাকার রেসপন্সিভ অ্যাভাটার:** কাস্টমার অ্যাভাটারের জন্য `1:1` গোলাকার অ্যাসপেক্ট রেশিও (`flex-shrink-0`, `aspect-ratio: 1/1`, `object-fit: cover`, রেসপন্সিভ `clamp()` সাইজিং) নিশ্চিত করা হয়েছে যাতে ছোট স্ক্রিনেও ছবি চ্যাপ্টা বা বিকৃত না হয়।

### 🛠️ মাইক্রোটিক হটস্পট, লাইভ আপডেটার ও ইউআই উন্নয়ন (MikroTik Hotspot, Live Updater & UI Polish)
- **Hotspot Manager প্রোফাইল ও SSH পার্সার ফিক্স:** `/ip/hotspot/user/profile`-এ অবৈধ `show-sensitive` ফ্ল্যাগ অপসারণ, `Flags:` কোলন লাইনের আগে RouterOS terse পার্সিংকে অগ্রাধিকার দেওয়া, ডিফল্ট (`*`) ও অতিরিক্ত ফ্ল্যাগ সাপোর্ট, মাল্টি-লাইন CLI এরর শনাক্তকরণ এবং `MikrotikController::getItems()`-এ নন-অ্যারে আইটেম ফিল্টার করার মাধ্যমে `Cannot access offset of type string on string` ক্র্যাশ সমাধান করা হয়েছে।
- **লাইভ কোর আপডেটার আরও শক্তিশালী করা হয়েছে:** পুরোনো ট্যাগ আর্কাইভ শনাক্ত করে স্বয়ংক্রিয়ভাবে `main.zip` থেকে আপডেট নেওয়ার সুরক্ষা, ZIP সিগনেচার (`PK`) যাচাই, আপডেট-পরবর্তী ভার্সন ভেরিফিকেশন, `git -c core.fileMode=false` সাপোর্ট, OPcache রিসেট, সেমভার অনুযায়ী রিলিজ বাছাই এবং এরর ক্যাশ TTL কমানো হয়েছে।
- **এরর মোডাল কন্ট্রোল:** Livewire এরর রিকভারি আরও সহজ করতে গ্লোবাল এরর লেআউটে iframe-সচেতন Close ও Reload বাটন যোগ করা হয়েছে।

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

### 🛡️ নিরাপত্তা ও অডিট ফিক্স (Security Hardening & Audit Fixes)
- **অথরাইজেশন ও অ্যাক্সেস সুরক্ষা:** ব্যাকআপ, পেমেন্ট কলব্যাক, রিসেলার অপারেশন এবং কালেকশন ম্যানেজমেন্টে অ্যাডমিন ও রিসেলার অ্যাক্সেস সীমা আরও সুরক্ষিত করা হয়েছে (এক রিসেলারের কালেকশন অন্য রিসেলার যেন ডিলিট করতে না পারে তা প্রতিরোধ করা হয়েছে)।
- **মাইক্রোটিক API ও SSH স্থিতিশীলতা:** আরও নির্ভরযোগ্য রাউটার ম্যানেজমেন্টের জন্য এরর ট্র্যাপ ডিটেকশন, স্টেটলেস SSH ইনডেক্স হ্যান্ডলিং এবং terse আউটপুট পার্সিং উন্নত করা হয়েছে।

### 💳 বিলিং ও পেমেন্ট নির্ভরযোগ্যতা (Billing & Payment Reliability)
- **নির্ভরযোগ্য পেমেন্ট কমিট:** রাউটার সাময়িকভাবে আনরিচেবল থাকলেও পেমেন্ট নিরাপদে সেভ ও ডুপ্লিকেট-মুক্তভাবে সংরক্ষিত হবে এবং রিনিউয়াল তারিখের মাস ওভারফ্লো বাগ সমাধান করা হয়েছে।
- **পেমেন্ট এন্ডপয়েন্ট ও ভেরিফিকেশন ফিক্স:** লাইভ পেমেন্ট গেটওয়ে এন্ডপয়েন্ট কনফিগারেশন আপডেট করা হয়েছে এবং কলব্যাক/ওয়েবহুক ভ্যালিডেশন আরও কঠোর করা হয়েছে।
- **রিসেলার উন্নয়ন:** অগ্রিম ভাউচার বাতিল করলে সঠিকভাবে ডিসকাউন্টেড মূল্য রিফান্ড হওয়ার ব্যবস্থা করা হয়েছে এবং ভিন্ন রিসেলারদের একই নামে নিজস্ব কাস্টম প্যাকেজ তৈরির সুবিধা দেওয়া হয়েছে।

### 🔌 প্লাগইন ম্যানেজার ও মার্কেটপ্লেস (Plugin Manager & Marketplace)
- **উন্নত প্লাগইন ম্যানেজমেন্ট:** `/plugins/` ফোল্ডারে স্ট্যান্ডঅ্যালোন প্লাগইনগুলো আলাদা রেখে প্লাগইন অ্যাক্টিভেশন এবং মার্কেটপ্লেস ব্যবহারের অভিজ্ঞতা আরও সহজ ও মসৃণ করা হয়েছে।

### 🎨 ইউআই / ইউএক্স উন্নয়ন (UI / UX Improvements)
- **Main Site Setup ও মিডিয়া আপলোড:** Brand Assets, Invoice Media, Terms এবং Log Router সেটিংসগুলোকে পূর্ণাঙ্গ Filament ফর্মে আপগ্রেড করা হয়েছে—যেখানে নেটিভ ইমেজ প্রিভিউ, ফিক্সড-রেশিও ইমেজ এডিটর এবং সেভ করার পর নির্ভরযোগ্য প্রিভিউ পুনরুদ্ধার সুবিধা রয়েছে।
- **রেসপন্সিভ ইমেজ এডিটর ও লোডিং ওভারলে:** Filament ইমেজ এডিটর মোডালের পজিশনিং ও ছোট স্ক্রিনের লেআউট স্টিকি Save/Cancel ফুটারসহ ঠিক করা হয়েছে এবং গ্লোবাল Save লোডিং ওভারলেকে সাইডবার ও ন্যাভবারের ওপরে আনা হয়েছে।
- **ইউজার প্রোফাইল ড্যাশবোর্ড আপডেট:** ইউজার প্রোফাইল কার্ড, রেসপন্সিভ ১/২/৩/৪-কলাম পারমিশন গ্রিড, এক-লাইনের হরিজন্টাল ফর্ম ফিল্ড, কমপ্যাক্ট ব্রাউজার সেশন তালিকা এবং ট্যাবযুক্ত হেডার ডিজাইন আরও সুন্দর করা হয়েছে।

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

### 🌟 মূল রিলিজ হাইলাইটস (Major Release Highlights)

- **🔌 এক্সটেনসিবল ডেভেলপার প্লাগইন আর্কিটেকচার ও ইকোসিস্টেম:**
  - **মডুলার ও স্বাধীন ডিজাইন:** ডেভেলপাররা এখন মূল সিস্টেমের কোনো ফাইল পরিবর্তন না করেই `plugins/{slug}/` ফোল্ডারের ভেতরে স্বাধীনভাবে কাস্টম এক্সটেনশন তৈরি, প্রকাশ এবং বিক্রি করতে পারবেন।
  - **স্ট্যান্ডার্ড প্লাগইন ম্যানিফেস্ট ও লাইফসাইকল:** `plugin.json` (মেটাডাটা, ডেভেলপার, ভার্সন, ডিপেন্ডেন্সি, লাইসেন্স, GitHub রিপোজিটরি) এবং `Plugin.php` (`boot()`, `register()`, `uninstall()` হুক) সমর্থন যুক্ত করা হয়েছে।
  - **স্বতন্ত্র ডাটাবেস ও রাউটিং:** প্রতিটি প্লাগইনের নিজস্ব ডাটাবেস মাইগ্রেশন (`plugins/{slug}/database/migrations`), আলাদা রাউট (`web.php`, `api.php`) এবং Blade ভিউ সমর্থন করে।
  - **অ্যাডমিন ও ডেভেলপারদের জন্য ৩টি ইনস্টলেশন পদ্ধতি:**
    1. **ZIP আর্কাইভ আপলোড:** অ্যাডমিন ইউআই থেকে সরাসরি প্যাকেজড প্লাগইন ZIP আপলোড করুন।
    2. **GitHub / Git URL ক্লোন:** পাবলিক বা প্রাইভেট Git রিপোজিটরি থেকে কাস্টম ব্রাঞ্চ সিলেক্ট করে এক ক্লিকেই ক্লোন করুন।
    3. **Composer প্যাকেজ ইনস্টলেশন:** Composer-এর মাধ্যমে সরাসরি অফিসিয়াল বা থার্ড-পার্টি এক্সটেনশন ইনস্টল করুন।
  - **ইন-অ্যাপ ডেভেলপার গাইড:** **Plugin Manager &rarr; Developer Guide** ট্যাবের ভেতরে স্টার্টার টেমপ্লেট, ফোল্ডার স্ট্রাকচার ও হুক রেফারেন্সসহ সম্পূর্ণ ডকুমেন্টেশন যুক্ত করা হয়েছে।
  - **কমার্শিয়াল লাইসেন্সিং গার্ড:** ডেভেলপারদের পেইড ও প্রোপ্রাইটারি এক্সটেনশন সুরক্ষিত রাখতে বিল্ট-ইন লাইসেন্সিং ভ্যালিডেশন সিস্টেম যুক্ত করা হয়েছে।
  - **স্বতন্ত্র প্লাগইন ভার্সনিং ও ১-ক্লিক আপডেট:** আলাদা রিপোজিটরিতে থাকা প্লাগইনগুলো (যেমন: `ISP-Billing-inventory-manager`) মূল সিস্টেম পুনরায় ডিপ্লয় না করেই আলাদাভাবে ভার্সন ও আপডেট করা যাবে।

- **স্মার্ট ডুয়াল-ইঞ্জিন আপডেট সিস্টেম (Smart Dual-Engine Update System):**
  - Git এবং cPanel / Shared Hosting পরিবেশ স্বয়ংক্রিয়ভাবে শনাক্ত করার ক্ষমতা।
  - **Git মোড:** `git pull origin main`-এর মাধ্যমে অত্যন্ত দ্রুত ও কম ব্যান্ডউইথে কেবল পরিবর্তিত ফাইল আপডেট।
  - **cPanel সেফ ZIP ফলব্যাক মোড:** Git CLI না থাকলেও PHP-এর নেটিভ `ZipArchive` ব্যবহার করে ঝামেলাহীন ১-ক্লিক আপডেট।
  - **জিরো-লস ডাটা সুরক্ষা:** কোর আপডেটের সময় `.env`, `storage/` (কাস্টমার ফাইল, লগ, ব্যাকআপ), `plugins/` এবং ডাটাবেস কনফিগারেশন সম্পূর্ণ নিরাপদ রাখে।
- **স্বয়ংক্রিয় সুপার অ্যাডমিন নোটিফিকেশন ইঞ্জিন:**
  - GitHub-এ নতুন ভার্সন প্রকাশিত হলেই হেডার ন্যাভবারে রিয়েল-টাইম নোটিফিকেশন ব্যাজ দেখায়।
  - আপডেট করার আগে রিলিজ নোট ও চেঞ্জলগ দেখার জন্য ইন্টারঅ্যাক্টিভ পপআপ মোডাল।
- **ডিপেন্ডেন্সি ক্লিনআপ ও ভেন্ডর অপ্টিমাইজেশন:**
  - অব্যবহৃত প্যাকেজ (`laravel/socialite`, `laravel/pennant`, `laravel/scout`, `phpoffice/phpspreadsheet`, `spatie/laravel-backup-server`, `pestphp/pest-plugin` এবং অপ্রয়োজনীয় `Plugins` নেমস্পেস) অপসারণ করে `composer.lock` পরিষ্কার করা হয়েছে।
- **সব মোডালে ১০০% রেসপন্সিভ অ্যাডাপ্টিভ ইউআই:**
  - পিন-ফিক্সড হেডার ও স্টিকি ফুটারের সাথে মসৃণ স্ক্রলিং বডি (`min-height: 0`, `overflow-y: auto`) এবং `100dvh` সাপোর্ট, যা মোবাইল ও ট্যাবলেটে ওভারফ্লো ও জুম সমস্যা দূর করে।

---

## [v2.0.0] - 2026-10-01 - Pay-Bridge Integration, Security Hardening & Bug Fixes

## 🚀 New Features & Enhancements
- **Pay-Bridge Payment Gateway Integration:** Fully integrated the modern `codepagol/pay-bridge` payment package along with updated configuration structures (`config/payment.php`) and controllers.
- **Universal Storage Symlink Manager:** Enhanced the storage linking action in **Main Site Setup > System Utilities > Storage Link**. It now automatically detects and generates symbolic links across:
  - Standard environments (VPS, Docker, Localhost/Laragon)
  - cPanel primary domain (`public_html/storage`)
  - cPanel Addon domains & Subdomains via dynamic webroot detection (`$_SERVER['DOCUMENT_ROOT']`)
  - Optional custom public webroot input override.
- **Standalone cPanel Helper:** Added `scripts/cpanel-storage-link.php` for seamless initial setup before first admin login on shared hosting.
## 🛡️ Security Hardening
- **bKash IPN Forgery Mitigation:** Closed unauthenticated webhook forgery risks by adding a robust 6-layer security gate:
  - Gateway enabled state validation
  - HMAC-SHA256 signature verification via `X-Bkash-Signature`
  - Strict status validation
  - Collection idempotency pre-check
  - Server-side fallback Query Payment API verification against bKash servers
  - Added API route rate limiting (`throttle:30,1`).
- **Eliminated Obfuscated Code (`eval`):** Completely removed all `eval(openssl_decrypt(...))` calls from middleware and service providers, replacing them with a safe, transparent **Attribution Guard** system under AGPL-3.0 compliance.
## 🐛 Bug Fixes & Code Cleanup
- **Console Scheduler Exception Fixed:** Resolved the Laravel scheduler `LogicException: A scheduled event name is required to prevent overlapping` by assigning unique descriptive names (`->name(...)`) to all closure events in `routes/console.php`.
- **Hotspot Analytics Date Bug:** Fixed an issue in `HotspotManager` where multiple calls to Carbon's `subDays()` mutated the base date object, resolving analytics calculation and chart generation errors.
- **Repository Cleanup:**
  - Removed deprecated and unused root `BkashController.php`.
  - Removed orphaned and unreferenced Laravel Telescope assets (~1.9 MB of dead JS/CSS).
  - Removed insecure public script `public/link.php`.
---

## 🚀 নতুন ফিচার (New Features)
- **Pay-Bridge Payment Gateway Integration:** নতুন ও আধুনিক পেমেন্ট গেটওয়ে সিস্টেম `codepagol/pay-bridge` সম্পূর্ণভাবে ইন্টিগ্রেট করা হয়েছে।
- **Universal Storage Symlink Support:** অ্যাডমিন প্যানেলের (`Main Site Setup > System Utilities > Storage Link`) মাধ্যমে এখন সাধারণ VPS, লোকাল সার্ভার এবং cPanel-এর মেইন ডোমেন (`public_html`), Addon Domain ও Subdomain-এর জন্য এক ক্লিকেই স্বয়ংক্রিয়ভাবে সিমলিংক তৈরি করা যাবে। এছাড়াও কাস্টম পাথ স্পেসিফাই করার অপশন যুক্ত করা হয়েছে।
- **Standalone cPanel Utility:** সার্ভারে প্রথমবার ডিপ্লয় করার সুবিধার্থে `scripts/cpanel-storage-link.php` ইউটিলিটি স্ক্রিপ্ট যোগ করা হয়েছে।

## 🛡️ নিরাপত্তা ও লাইসেন্সিং উন্নয়ন (Security & License Improvements)
- **bKash IPN Forgery Vulnerability Resolved:** বিকাশ আইপিএন ওয়েবহুক এন্ডপয়েন্টে HMAC-SHA256 সিগনেচার ভেরিফিকেশন, সার্ভার-টু-সার্ভার Query Payment রি-ভেরিফিকেশন, রেট লিমিটিং (`throttle:30,1`) এবং আইডেমপোটেন্সি চেক যুক্ত করে জাল পেমেন্ট রিকোয়েস্ট তৈরি বন্ধ করা হয়েছে।
- **Legacy eval() Removed:** পূর্বে ব্যবহৃত ক্ষতিকর ও অপ্রচলিত `eval(openssl_decrypt(...))` মেকানিজম সম্পূর্ণরূপে মুছে ফেলে নিরাপদ ও স্বচ্ছ **Attribution Guard** সিস্টেম চালু করা হয়েছে।

## 🐛 ফিক্স ও অপ্টিমাইজেশন (Bug Fixes & Optimizations)
- **Console Scheduler Fix:** `routes/console.php`-এ `withoutOverlapping()` ব্যবহারের কারণে সার্ভারে আসা `LogicException: A scheduled event name is required` সমস্যাটি সব শিডিউল ইভেন্টে ইউনিক নাম যোগ করে সমাধান করা হয়েছে।
- **Hotspot Analytics Date Bug:** `HotspotManager`-এ Carbon অবজেক্ট মিউটেশন সমস্যার কারণে চার্ট ও রেভিনিউ হিসেব সংক্রান্ত ত্রুটি দূর করা হয়েছে।
- **Repo Cleanup:** পূর্বে থাকা অব্যবহৃত ও ডামি `BkashController.php`, প্রায় ১.৯ মেগাবাইটের এতিম (Orphaned) `telescope` অ্যাসেট ফাইলসমূহ এবং অনিরাপদ `public/link.php` মুছে প্রজেক্ট ক্লিন করা হয়েছে।

---

*Developed with ❤️ by [CodePagol](https://codepagol.com)*

