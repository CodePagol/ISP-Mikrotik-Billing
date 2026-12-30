<?php

namespace App\Livewire\Concerns;

use App\Events\PackagePurchased;
use App\Http\Controllers\MikrotikController;
use App\Models\BillingInfo;
use App\Models\CustomersInfo;
use App\Models\PackageList;
use App\Models\PPPSecrets;
use App\Models\Reseller;
use App\Services\ProRataBridgeService;
use Carbon\Carbon;
use Livewire\Attributes\On;

trait HandlesEnableCustomerModal
{
    public $enablingCustomerId = null;

    public array $enablePreview = [];

    public string $enableBridgeMode = ProRataBridgeService::MODE_SKIP;

    public $enableBridgeAmount = 0;

    public $enableTotalAmount = 0;

    public bool $enableCollectNow = false;

    public string $enableAutoDisableDate = '';

    public $enableAutoDisableMonth = 1;

    public bool $enableAutoDisable = true;

    public array $enablePackages = [];

    public $enablePackageId = '';

    public $enableMonthlyRent = 0;

    abstract protected function canEnableCustomers(): bool;

    abstract protected function findCustomerForEnable(string $uniqueId): ?CustomersInfo;

    protected function inactiveEnableWarningMessage(): string
    {
        return 'Inactive customers must be assigned an IP/PPPoE user via Edit Customer first.';
    }

    protected function loadEnablePackagesForCustomer(CustomersInfo $customer): array
    {
        $query = PackageList::query()->select('id', 'package', 'price')->orderBy('package');

        if ($customer->reseller_id) {
            $reseller = Reseller::find($customer->reseller_id);
            if ($reseller) {
                $assignedIds = $reseller->assignedPackages()->pluck('package_lists.id');
                $query->where(function ($q) use ($assignedIds, $reseller) {
                    $q->whereIn('id', $assignedIds)
                        ->orWhere('reseller_id', $reseller->id);
                });
            }
        } elseif (! empty($customer->pppUser?->router_name)) {
            $routerPackages = (clone $query)->where('router_name', $customer->pppUser->router_name)->get();
            if ($routerPackages->isNotEmpty()) {
                $packages = $routerPackages;
            }
        }

        if (! isset($packages)) {
            $packages = $query->get();
        }

        if ($customer->package_id && ! $packages->contains('id', $customer->package_id)) {
            $currentPkg = PackageList::select('id', 'package', 'price')->find($customer->package_id);
            if ($currentPkg) {
                $packages->push($currentPkg);
            }
        }

        return $packages->map(fn ($pkg) => [
            'id' => (int) $pkg->id,
            'package' => (string) $pkg->package,
            'price' => (float) $pkg->price,
        ])->values()->all();
    }

    #[On('open-enable-modal')]
    public function openEnableModal($id): void
    {
        $id = is_array($id) ? $id['id'] ?? $id : $id;

        if (! $this->canEnableCustomers()) {
            flash()->addError('Unauthorized action.');
            $this->dispatch('customer-action-done');

            return;
        }

        try {
            $uniqueId = decrypt($id);
        } catch (\Throwable $e) {
            flash()->addError('Invalid customer reference.');
            $this->dispatch('customer-action-done');

            return;
        }

        $customer = $this->findCustomerForEnable($uniqueId);

        if (! $customer || ! $customer->billing) {
            flash()->addError('Customer or billing information not found.');
            $this->dispatch('customer-action-done');

            return;
        }

        if ($customer->status === 'inactive') {
            flash()->addWarning($this->inactiveEnableWarningMessage());
            $this->dispatch('customer-action-done');

            return;
        }

        $this->enablePackages = $this->loadEnablePackagesForCustomer($customer);
        $this->enablePackageId = $customer->package_id ? (string) $customer->package_id : '';
        $this->enableMonthlyRent = (float) ($customer->billing->monthly_rent ?? 0);

        $preview = app(ProRataBridgeService::class)->calculatePreview($customer);

        $this->enablingCustomerId = $id;
        $this->enablePreview = array_merge($preview, [
            'customer_unique_id' => $customer->customer_unique_id,
            'customer_name' => $customer->customer_name,
            'username' => $customer->pppUser?->username ?? 'N/A',
            'router_name' => $customer->pppUser?->router_name ?? null,
            'profile' => $customer->pppUser?->profile ?? $customer->package_name ?? null,
            'status' => $customer->status,
            'has_ppp' => (bool) ($customer->pppUser && ! empty($customer->pppUser->router_name) && ! empty($customer->pppUser->username)),
        ]);

        $this->enableAutoDisableDate = (string) ($preview['next_cycle_date'] ?? Carbon::today()->addMonthNoOverflow()->toDateString());
        $this->enableAutoDisableMonth = (int) ($customer->billing->auto_disable_month ?? 1);
        $this->enableAutoDisable = (bool) ($customer->billing->auto_disable ?? true);

        $this->enableBridgeMode = $preview['can_bridge']
            ? ProRataBridgeService::MODE_BRIDGE_ONLY
            : ProRataBridgeService::MODE_SKIP;
        $this->enableBridgeAmount = $preview['bridge_amount'];
        $this->enableCollectNow = false;
        $this->syncEnableTotalAmount();
        $this->resetValidation();
    }

    public function closeEnableModal(): void
    {
        $this->resetEnableModalState();
        $this->dispatch('customer-action-done');
    }

    protected function resetEnableModalState(): void
    {
        $this->enablingCustomerId = null;
        $this->enablePreview = [];
        $this->enableBridgeMode = ProRataBridgeService::MODE_SKIP;
        $this->enableBridgeAmount = 0;
        $this->enableTotalAmount = 0;
        $this->enableCollectNow = false;
        $this->enableAutoDisableDate = '';
        $this->enableAutoDisableMonth = 1;
        $this->enableAutoDisable = true;
        $this->enablePackages = [];
        $this->enablePackageId = '';
        $this->enableMonthlyRent = 0;
        $this->resetValidation();
    }

    protected function refreshEnablePreview(): void
    {
        if (! $this->enablingCustomerId) {
            return;
        }

        try {
            $uniqueId = decrypt($this->enablingCustomerId);
        } catch (\Throwable $e) {
            return;
        }

        $customer = $this->findCustomerForEnable($uniqueId);
        if (! $customer || ! $customer->billing) {
            return;
        }

        $customDate = null;
        if (! empty($this->enableAutoDisableDate)) {
            try {
                $customDate = Carbon::parse($this->enableAutoDisableDate)->startOfDay();
            } catch (\Throwable $e) {
                $customDate = null;
            }
        }

        $overrideRent = max(0.0, (float) ($this->enableMonthlyRent ?: 0));
        $preview = app(ProRataBridgeService::class)->calculatePreview($customer, null, $customDate, $overrideRent);

        $this->enablePreview = array_merge($this->enablePreview, $preview);
        $this->enableBridgeAmount = $preview['bridge_amount'];

        if (! $preview['can_bridge'] && $this->enableBridgeMode !== ProRataBridgeService::MODE_SKIP) {
            $this->enableBridgeMode = ProRataBridgeService::MODE_SKIP;
        }

        $this->syncEnableTotalAmount();
    }

    public function updatedEnableAutoDisableDate(): void
    {
        $this->refreshEnablePreview();
    }

    public function updatedEnablePackageId(): void
    {
        if (! empty($this->enablePackageId)) {
            $selected = collect($this->enablePackages)->firstWhere('id', (int) $this->enablePackageId);
            if ($selected !== null) {
                $this->enableMonthlyRent = (float) $selected['price'];
            } else {
                $pkg = PackageList::select('id', 'price')->find((int) $this->enablePackageId);
                if ($pkg) {
                    $this->enableMonthlyRent = (float) $pkg->price;
                }
            }
        }

        $this->refreshEnablePreview();
    }

    public function updatedEnableMonthlyRent(): void
    {
        $this->refreshEnablePreview();
    }

    public function updatedEnableBridgeMode(): void
    {
        $this->syncEnableTotalAmount();
    }

    public function updatedEnableBridgeAmount(): void
    {
        $this->syncEnableTotalAmount();
    }

    public function updatedEnableTotalAmount(): void
    {
        $total = max(0.0, (float) ($this->enableTotalAmount ?: 0));
        $monthlyTotal = (float) ($this->enablePreview['monthly_total'] ?? $this->enablePreview['monthly_rent'] ?? 0);

        if ($this->enableBridgeMode === ProRataBridgeService::MODE_BRIDGE_PLUS_MONTH) {
            $this->enableBridgeAmount = max(0.0, round($total - $monthlyTotal, 2));
        } elseif ($this->enableBridgeMode === ProRataBridgeService::MODE_BRIDGE_ONLY) {
            $this->enableBridgeAmount = round($total, 2);
        }
    }

    protected function syncEnableTotalAmount(): void
    {
        $bridge = max(0.0, (float) ($this->enableBridgeAmount ?: 0));
        $monthlyTotal = (float) ($this->enablePreview['monthly_total'] ?? $this->enablePreview['monthly_rent'] ?? 0);

        if ($this->enableBridgeMode === ProRataBridgeService::MODE_BRIDGE_PLUS_MONTH) {
            $this->enableTotalAmount = round($bridge + $monthlyTotal, 2);
        } elseif ($this->enableBridgeMode === ProRataBridgeService::MODE_BRIDGE_ONLY) {
            $this->enableTotalAmount = round($bridge, 2);
        } else {
            $this->enableTotalAmount = round($monthlyTotal, 2);
        }
    }

    public function resetEnableBridgeAmount(): void
    {
        if (isset($this->enablePreview['bridge_amount'])) {
            $this->enableBridgeAmount = $this->enablePreview['bridge_amount'];
            $this->syncEnableTotalAmount();
        }
    }

    public function confirmEnableWithBridge(): void
    {
        if (! $this->enablingCustomerId) {
            return;
        }

        if ($this->enablePackageId === '') {
            $this->enablePackageId = null;
        }

        $this->validate([
            'enableBridgeMode' => 'required|in:skip,bridge_only,bridge_plus_month',
            'enableBridgeAmount' => 'nullable|numeric|min:0',
            'enableTotalAmount' => 'nullable|numeric|min:0',
            'enableCollectNow' => 'boolean',
            'enableAutoDisableDate' => 'nullable|date',
            'enableAutoDisableMonth' => 'required|integer|min:0|max:12',
            'enableAutoDisable' => 'boolean',
            'enablePackageId' => 'nullable|integer|exists:package_lists,id',
            'enableMonthlyRent' => 'required|numeric|min:0',
        ]);

        $encryptedId = $this->enablingCustomerId;
        $mode = $this->enableBridgeMode;
        $customBridge = $mode === ProRataBridgeService::MODE_SKIP
            ? null
            : (float) ($this->enableBridgeAmount ?: 0);
        $collectNow = $mode !== ProRataBridgeService::MODE_SKIP && $this->enableCollectNow;
        $customCycleDate = ! empty($this->enableAutoDisableDate)
            ? Carbon::parse($this->enableAutoDisableDate)->startOfDay()
            : null;
        $autoDisable = (bool) $this->enableAutoDisable;
        $autoDisableMonth = (int) $this->enableAutoDisableMonth;
        $packageId = ! empty($this->enablePackageId) ? (int) $this->enablePackageId : null;
        $monthlyRent = round(max(0.0, (float) $this->enableMonthlyRent), 2);

        $ok = $this->performEnableCustomer(
            $encryptedId,
            $mode,
            $customBridge,
            $collectNow,
            $customCycleDate,
            $autoDisable,
            $autoDisableMonth,
            $packageId,
            $monthlyRent
        );

        if ($ok) {
            $this->resetEnableModalState();
        }
    }

    #[On('enable-customer')]
    public function enableCustomer($id): void
    {
        $id = is_array($id) ? $id['id'] ?? $id : $id;
        $this->performEnableCustomer($id, ProRataBridgeService::MODE_SKIP, null, false);
    }

    protected function performEnableCustomer(
        $id,
        string $mode = ProRataBridgeService::MODE_SKIP,
        ?float $customBridgeAmount = null,
        bool $collectNow = false,
        ?Carbon $customCycleDate = null,
        ?bool $autoDisable = null,
        ?int $autoDisableMonth = null,
        ?int $packageId = null,
        ?float $monthlyRent = null
    ): bool {
        if (! $this->canEnableCustomers()) {
            flash()->addError('Unauthorized action.');
            $this->dispatch('customer-action-done');

            return false;
        }

        try {
            $unique_id = decrypt($id);
        } catch (\Throwable $e) {
            flash()->addError('Invalid customer reference.');
            $this->dispatch('customer-action-done');

            return false;
        }

        $bill = BillingInfo::where('customer_bill_unique_id', $unique_id)->first();

        if (! $bill) {
            flash()->addError('Billing Information not found.');
            $this->dispatch('customer-action-done');

            return false;
        }

        try {
            \DB::beginTransaction();

            $customer = $this->findCustomerForEnable($unique_id);

            if (! $customer) {
                \DB::rollBack();
                flash()->addError('Customer not found or unauthorized.');
                $this->dispatch('customer-action-done');

                return false;
            }

            if ($customer->status === 'inactive') {
                \DB::rollBack();
                flash()->addWarning($this->inactiveEnableWarningMessage());
                $this->dispatch('customer-action-done');

                return false;
            }

            // Persist chosen package (only if allowed in modal package list) and/or edited monthly bill
            if ($packageId !== null && $customer->package_id !== $packageId) {
                $allowedPkgIds = collect($this->enablePackages)->pluck('id')->all();
                if (in_array($packageId, $allowedPkgIds, true)) {
                    $customer->package_id = $packageId;
                }
            }

            if ($monthlyRent !== null && (float) $bill->monthly_rent !== $monthlyRent) {
                $bill->monthly_rent = $monthlyRent;
                $bill->save();
                $customer->setRelation('billing', $bill);
            }

            $bridgeResult = app(ProRataBridgeService::class)->applyActivationBilling(
                $customer,
                $bill,
                $mode,
                $customBridgeAmount,
                $collectNow,
                auth()->user()?->email ?? 'Admin',
                null,
                $customCycleDate,
                $autoDisable,
                $autoDisableMonth
            );

            if ($bridgeResult['bill_generated']) {
                $bill->refresh();
                if ($bridgeResult['mode'] === ProRataBridgeService::MODE_SKIP) {
                    flash()->addInfo('Customer bill generated successfully.');
                } else {
                    $msg = 'Extra days charge applied (Tk '.number_format($bridgeResult['bridge_amount'], 2).')';
                    if ($bridgeResult['collected_amount'] > 0) {
                        $msg .= ' & collected Tk '.number_format($bridgeResult['collected_amount'], 2);
                    }
                    flash()->addInfo($msg.'.');
                }
            }

            $customer->status = 'active';
            $customer->disable_count = 0;
            $customer->save();

            if ($customer->pppUser) {
                PPPSecrets::where('id', $customer->ppp_user_id)->update(['status' => 'active']);

                if (! empty($customer->pppUser->router_name)) {
                    app(MikrotikController::class)->enableCustomerConnection($unique_id, $customer->pppUser);
                }
            }

            \DB::commit();

            if (($bridgeResult['collected_amount'] ?? 0) > 0) {
                event(new PackagePurchased($customer, (float) $bridgeResult['collected_amount']));
            }

            flash()->addSuccess($customer->pppUser ? 'Customer enabled successfully and MikroTik connection activated.' : 'Customer enabled successfully.');
            $this->dispatch('customer-action-done');

            return true;
        } catch (\Exception $e) {
            \DB::rollBack();
            \Log::error('Failed to enable customer '.$unique_id.': '.$e->getMessage());
            flash()->addError('Failed to enable customer on router: '.$e->getMessage());
            $this->dispatch('customer-action-done');

            return false;
        }
    }
}
