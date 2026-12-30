<?php

namespace Tests\Feature;

use App\Http\Controllers\ScheduledTasksController;
use App\Livewire\CustomerList;
use App\Models\BillingInfo;
use App\Models\CollectionSummary;
use App\Models\CustomersInfo;
use App\Models\OfficialInfo;
use App\Models\PackageList;
use App\Models\PaymentSummary;
use App\Models\User;
use App\Services\ProRataBridgeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProRataBridgeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createSuperAdmin(): User
    {
        $role = Role::firstOrCreate(['name' => 'Super Admin']);
        $admin = User::create([
            'name' => 'Bridge Admin',
            'email' => 'bridge-admin@isp.com',
            'mobile' => '01711112222',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $admin->assignRole($role);

        return $admin;
    }

    private function seedCustomer(string $id, string $status, string $disableDate, array $billingOverrides = []): CustomersInfo
    {
        $customer = CustomersInfo::create([
            'customer_unique_id' => $id,
            'customer_name' => "Customer {$id}",
            'mobile' => '01700000000',
            'status' => $status,
        ]);

        BillingInfo::create(array_merge([
            'customer_bill_unique_id' => $id,
            'monthly_rent' => 500.00,
            'additional_charge' => 0.00,
            'vat' => 0.00,
            'previous_due' => 0.00,
            'discount' => 0.00,
            'advance' => 0.00,
            'total_amount' => 0.00,
            'paid_amount' => 0.00,
            'due_amount' => 0.00,
            'billing_type' => 'prepaid',
            'auto_disable' => true,
            'auto_disable_date' => $disableDate,
            'auto_disable_month' => 1,
        ], $billingOverrides));

        OfficialInfo::create([
            'customer_office_unique_id' => $id,
            'billing_type' => 'prepaid',
            'connection_type' => 'fiber',
            'continue_bill' => false,
        ]);

        return $customer->fresh(['billing']);
    }

    #[Test]
    public function cross_month_bridge_only_paid_and_unpaid_reconcile_cleanly_at_month_end(): void
    {
        // Cycle day = 3rd, customer activates on Jan 25 -> 9 gap days to Feb 3 -> 500/30 * 9 = 150.00
        Carbon::setTestNow(Carbon::create(2027, 1, 25, 11, 0, 0));
        $service = new ProRataBridgeService();

        // 1. Paid bridge only on Jan 25
        $cPaid = $this->seedCustomer('BR-X-PAID', 'inactive', '2027-01-03');
        $preview = $service->calculatePreview($cPaid);
        $this->assertTrue($preview['can_bridge']);
        $this->assertTrue($preview['crosses_month']);
        $this->assertSame(9, $preview['gap_days']);
        $this->assertSame('2027-02-03', $preview['next_cycle_date']);
        $this->assertEquals(150.00, $preview['bridge_amount']);

        $res = $service->applyActivationBilling($cPaid, $cPaid->billing, ProRataBridgeService::MODE_BRIDGE_ONLY, null, true, 'admin@isp.com');
        $cPaid->update(['status' => 'active']);

        $this->assertEquals(150.00, $res['bridge_amount']);
        $this->assertEquals(150.00, $res['collected_amount']);
        $this->assertSame('2027-02-03', $res['auto_disable_date']);

        $bPaid = $cPaid->billing->fresh();
        $this->assertEquals(150.00, (float) $bPaid->total_amount);
        $this->assertEquals(150.00, (float) $bPaid->paid_amount);
        $this->assertEquals(0.00, (float) $bPaid->due_amount);

        // 2. Unpaid bridge only on Jan 25
        $cUnpaid = $this->seedCustomer('BR-X-UNPAID', 'inactive', '2027-01-03');
        $service->applyActivationBilling($cUnpaid, $cUnpaid->billing, ProRataBridgeService::MODE_BRIDGE_ONLY, null, false, 'admin@isp.com');
        $cUnpaid->update(['status' => 'active']);

        $bUnpaid = $cUnpaid->billing->fresh();
        $this->assertEquals(150.00, (float) $bUnpaid->total_amount);
        $this->assertEquals(150.00, (float) $bUnpaid->due_amount);
        $this->assertSame('2027-02-03', Carbon::parse($bUnpaid->auto_disable_date)->toDateString());

        // Jan 31 createMonthlyBill() -> Paid gets clean Feb 500 bill; Unpaid gets 150 prev_due + 500 = 650!
        Carbon::setTestNow(Carbon::create(2027, 1, 31, 23, 45, 0));
        (new ScheduledTasksController())->createMonthlyBill();

        $bPaid->refresh();
        $this->assertEquals(0.00, (float) $bPaid->previous_due);
        $this->assertEquals(500.00, (float) $bPaid->total_amount);
        $this->assertEquals(500.00, (float) $bPaid->due_amount);
        $this->assertEquals(0.00, (float) $bPaid->additional_charge);

        $bUnpaid->refresh();
        $this->assertEquals(150.00, (float) $bUnpaid->previous_due);
        $this->assertEquals(650.00, (float) $bUnpaid->total_amount);
        $this->assertEquals(650.00, (float) $bUnpaid->due_amount);
    }

    #[Test]
    public function cross_month_bridge_plus_month_paid_and_unpaid_never_double_bill_on_first_of_month(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 25, 11, 0, 0));
        $service = new ProRataBridgeService();

        // 1. Paid 650 (150 bridge + 500 Feb) on Jan 25 -> expires Mar 3, Feb 1 auto-covered by 500 advance!
        $cPaid = $this->seedCustomer('BR-XM-PAID', 'inactive', '2027-01-03');
        $res = $service->applyActivationBilling($cPaid, $cPaid->billing, ProRataBridgeService::MODE_BRIDGE_PLUS_MONTH, null, true, 'admin@isp.com');
        $cPaid->update(['status' => 'active']);

        $this->assertEquals(650.00, $res['collected_amount']);
        $this->assertSame('2027-03-03', $res['auto_disable_date']);
        $this->assertEquals(650.00, (float) CollectionSummary::where('customer_collection_unique_id', 'BR-XM-PAID')->sum('collection_amount'));

        // 2. Unpaid 650 on Jan 25 -> expires Feb 3, Jan 31 does NOT create duplicate Feb summary!
        $cUnpaid = $this->seedCustomer('BR-XM-UNPAID', 'inactive', '2027-01-03');
        $service->applyActivationBilling($cUnpaid, $cUnpaid->billing, ProRataBridgeService::MODE_BRIDGE_PLUS_MONTH, null, false, 'admin@isp.com');
        $cUnpaid->update(['status' => 'active']);

        $bUnpaid = $cUnpaid->billing->fresh();
        $this->assertEquals(150.00, (float) $bUnpaid->previous_due);
        $this->assertEquals(650.00, (float) $bUnpaid->total_amount);
        $this->assertEquals(650.00, (float) $bUnpaid->due_amount);

        // Jan 31 month-end billing
        Carbon::setTestNow(Carbon::create(2027, 1, 31, 23, 45, 0));
        (new ScheduledTasksController())->createMonthlyBill();

        // Paid customer: Feb bill 500 fully covered by 500 advance -> due = 0!
        $bPaid = $cPaid->billing->fresh();
        $this->assertEquals(500.00, (float) $bPaid->advance);
        $this->assertEquals(0.00, (float) $bPaid->total_amount);
        $this->assertEquals(0.00, (float) $bPaid->due_amount);

        // Unpaid customer: Feb summary already pre-generated -> NOT double billed! Still 650!
        $bUnpaid->refresh();
        $this->assertSame(2, PaymentSummary::where('customer_payment_unique_id', 'BR-XM-UNPAID')->count());
        $this->assertEquals(650.00, (float) $bUnpaid->total_amount);
        $this->assertEquals(650.00, (float) $bUnpaid->due_amount);

        // Feb 28 month-end billing -> Paid customer finally gets clean 500 Mar bill due Mar 3!
        Carbon::setTestNow(Carbon::create(2027, 2, 28, 23, 45, 0));
        (new ScheduledTasksController())->createMonthlyBill();

        $bPaid->refresh();
        $this->assertEquals(0.00, (float) $bPaid->advance);
        $this->assertEquals(500.00, (float) $bPaid->total_amount);
        $this->assertEquals(500.00, (float) $bPaid->due_amount);
    }

    #[Test]
    public function same_month_bridge_on_3rd_for_10th_cycle_charges_7_days_and_keeps_10th_cycle(): void
    {
        // Cycle day = 10th, customer activates on Jan 3 -> 7 gap days to Jan 10 -> 500/30 * 7 = 116.67
        Carbon::setTestNow(Carbon::create(2027, 1, 3, 10, 0, 0));
        $service = new ProRataBridgeService();

        // 1. Bridge only (paid 116.67 now) -> leaves 500 due for Jan 10!
        $cBridge = $this->seedCustomer('BR-SM-ONLY', 'inactive', '2026-12-10');
        $preview = $service->calculatePreview($cBridge);
        $this->assertFalse($preview['crosses_month']);
        $this->assertSame(7, $preview['gap_days']);
        $this->assertSame('2027-01-10', $preview['next_cycle_date']);
        $this->assertEquals(116.67, $preview['bridge_amount']);

        $res = $service->applyActivationBilling($cBridge, $cBridge->billing, ProRataBridgeService::MODE_BRIDGE_ONLY, null, true, 'admin@isp.com');
        $cBridge->update(['status' => 'active']);

        $this->assertEquals(116.67, $res['collected_amount']);
        $this->assertSame('2027-01-10', $res['auto_disable_date']);
        $bBridge = $cBridge->billing->fresh();
        $this->assertEquals(616.67, (float) $bBridge->total_amount);
        $this->assertEquals(116.67, (float) $bBridge->paid_amount);
        $this->assertEquals(500.00, (float) $bBridge->due_amount);

        // 2. Bridge + Month (paid 616.67 now) -> due 0, expires Feb 10, Jan 31 generates clean 500 Feb bill!
        $cFull = $this->seedCustomer('BR-SM-FULL', 'inactive', '2026-12-10');
        $resFull = $service->applyActivationBilling($cFull, $cFull->billing, ProRataBridgeService::MODE_BRIDGE_PLUS_MONTH, null, true, 'admin@isp.com');
        $cFull->update(['status' => 'active']);

        $this->assertEquals(616.67, $resFull['collected_amount']);
        $this->assertSame('2027-02-10', $resFull['auto_disable_date']);
        $bFull = $cFull->billing->fresh();
        $this->assertEquals(0.00, (float) $bFull->due_amount);

        Carbon::setTestNow(Carbon::create(2027, 1, 31, 23, 45, 0));
        (new ScheduledTasksController())->createMonthlyBill();

        $bFull->refresh();
        $this->assertEquals(0.00, (float) $bFull->previous_due);
        $this->assertEquals(500.00, (float) $bFull->total_amount);
        $this->assertEquals(500.00, (float) $bFull->due_amount);
    }

    #[Test]
    public function admin_can_choose_skip_or_apply_pro_rata_bridge_from_customer_list_modal(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 25, 11, 0, 0));
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        // Customer A (disable): Admin verifies live total sync and chooses SKIP
        $cSkip = $this->seedCustomer('UI-SKIP', 'disable', '2027-01-03');
        Livewire::test(CustomerList::class)
            ->call('openEnableModal', encrypt('UI-SKIP'))
            ->assertSet('enableBridgeMode', ProRataBridgeService::MODE_BRIDGE_ONLY)
            ->assertSet('enableBridgeAmount', 150.00)
            ->assertSet('enableTotalAmount', 150.00)
            // Selecting Extra Days + Full Month immediately updates Total Amount to 650.00!
            ->set('enableBridgeMode', ProRataBridgeService::MODE_BRIDGE_PLUS_MONTH)
            ->assertSet('enableTotalAmount', 650.00)
            // Editing Total Amount to 600.00 updates Extra Days Charge to 100.00!
            ->set('enableTotalAmount', 600.00)
            ->assertSet('enableBridgeAmount', 100.00)
            ->set('enableBridgeMode', ProRataBridgeService::MODE_SKIP)
            ->call('confirmEnableWithBridge');

        $cSkip->refresh();
        $this->assertSame('active', $cSkip->status);
        $this->assertEquals(500.00, (float) $cSkip->billing->total_amount);

        // Customer B (pending): Admin applies custom extra days amount 120 & collects now
        $cTake = $this->seedCustomer('UI-TAKE', 'pending', '2027-01-03');
        Livewire::test(CustomerList::class)
            ->call('openEnableModal', encrypt('UI-TAKE'))
            ->set('enableBridgeMode', ProRataBridgeService::MODE_BRIDGE_ONLY)
            ->set('enableBridgeAmount', 120)
            ->assertSet('enableTotalAmount', 120.00)
            ->set('enableCollectNow', true)
            ->call('confirmEnableWithBridge');

        $cTake->refresh();
        $this->assertSame('active', $cTake->status);
        $this->assertEquals(120.00, (float) $cTake->billing->total_amount);
        $this->assertEquals(120.00, (float) $cTake->billing->paid_amount);
        $this->assertEquals(0.00, (float) $cTake->billing->due_amount);
        $this->assertSame('2027-02-03', Carbon::parse($cTake->billing->auto_disable_date)->toDateString());
    }

    #[Test]
    public function inactive_customer_cannot_be_enabled_directly_from_customer_list_modal(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 25, 11, 0, 0));
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $cInactive = $this->seedCustomer('INACT-BLOCKED', 'inactive', '2027-01-03');

        Livewire::test(CustomerList::class)
            ->call('openEnableModal', encrypt('INACT-BLOCKED'))
            ->assertSet('enablingCustomerId', null);

        $cInactive->refresh();
        $this->assertSame('inactive', $cInactive->status);
    }

    #[Test]
    public function enable_modal_allows_editing_cycle_date_auto_disable_month_and_auto_disable_toggle(): void
    {
        // Today = Jan 25, customer's old cycle day = 3rd (9 extra days to Feb 3 = 150.00)
        Carbon::setTestNow(Carbon::create(2027, 1, 25, 11, 0, 0));
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $customer = $this->seedCustomer('UI-CYCLE-EDIT', 'pending', '2026-12-03', [
            'auto_disable' => true,
            'auto_disable_month' => 1,
        ]);

        Livewire::test(CustomerList::class)
            ->call('openEnableModal', encrypt('UI-CYCLE-EDIT'))
            ->assertSet('enableAutoDisableDate', '2027-02-03')
            ->assertSet('enableAutoDisableMonth', 1)
            ->assertSet('enableAutoDisable', true)
            ->assertSet('enablePreview.gap_days', 9)
            ->assertSet('enableBridgeAmount', 150.00)
            // Change cycle date from Feb 3 to Feb 10 (16 gap days -> round(500/30 * 16, 2) = 266.67)
            ->set('enableAutoDisableDate', '2027-02-10')
            ->assertSet('enablePreview.cycle_day', 10)
            ->assertSet('enablePreview.gap_days', 16)
            ->assertSet('enableBridgeAmount', 266.67)
            ->assertSet('enableTotalAmount', 266.67)
            // Also edit Auto Disable Month -> 2 and Auto Disable -> false
            ->set('enableAutoDisableMonth', 2)
            ->set('enableAutoDisable', false)
            ->set('enableBridgeMode', ProRataBridgeService::MODE_BRIDGE_ONLY)
            ->set('enableCollectNow', true)
            ->call('confirmEnableWithBridge');

        $customer->refresh();
        $billing = $customer->billing->fresh();
        $this->assertSame('active', $customer->status);
        $this->assertSame('2027-02-10', Carbon::parse($billing->auto_disable_date)->toDateString());
        $this->assertSame(2, (int) $billing->auto_disable_month);
        $this->assertFalse((bool) $billing->auto_disable);
        $this->assertEquals(266.67, (float) $billing->paid_amount);
        $this->assertEquals(0.00, (float) $billing->due_amount);
    }

    #[Test]
    public function enable_modal_selects_package_to_fill_monthly_bill_or_accepts_custom_typed_monthly_bill(): void
    {
        // Today = Jan 25, cycle day = 3rd (9 extra days)
        Carbon::setTestNow(Carbon::create(2027, 1, 25, 11, 0, 0));
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $pkg10 = PackageList::create([
            'package' => '10Mbps Home',
            'price' => 600,
        ]);
        $pkg20 = PackageList::create([
            'package' => '20Mbps Plus',
            'price' => 1000,
        ]);

        // Case 1: Select package -> fills monthly bill 1000, recalculates 9d extra = 300, total (extra+month) = 1300
        $c1 = $this->seedCustomer('UI-PKG-SEL', 'pending', '2026-12-03', ['monthly_rent' => 500.00]);
        Livewire::test(CustomerList::class)
            ->call('openEnableModal', encrypt('UI-PKG-SEL'))
            ->assertSet('enableMonthlyRent', 500.00)
            ->set('enablePackageId', (string) $pkg20->id)
            ->assertSet('enableMonthlyRent', 1000.00)
            ->assertSet('enableBridgeAmount', 300.00)
            ->set('enableBridgeMode', ProRataBridgeService::MODE_BRIDGE_PLUS_MONTH)
            ->assertSet('enableTotalAmount', 1300.00)
            ->set('enableCollectNow', true)
            ->call('confirmEnableWithBridge');

        $c1->refresh();
        $this->assertSame('active', $c1->status);
        $this->assertSame($pkg20->id, $c1->package_id);
        $this->assertEquals(1000.00, (float) $c1->billing->monthly_rent);
        $this->assertEquals(1300.00, (float) $c1->billing->paid_amount);

        // Case 2: Select package then type custom monthly bill 750 -> custom 750 becomes their monthly bill (9d = 225, total = 975)
        $c2 = $this->seedCustomer('UI-PKG-CUSTOM', 'pending', '2026-12-03', ['monthly_rent' => 500.00]);
        Livewire::test(CustomerList::class)
            ->call('openEnableModal', encrypt('UI-PKG-CUSTOM'))
            ->set('enablePackageId', (string) $pkg10->id)
            ->assertSet('enableMonthlyRent', 600.00)
            ->set('enableMonthlyRent', 750)
            ->assertSet('enableBridgeAmount', 225.00)
            ->set('enableBridgeMode', ProRataBridgeService::MODE_BRIDGE_PLUS_MONTH)
            ->assertSet('enableTotalAmount', 975.00)
            ->set('enableCollectNow', true)
            ->call('confirmEnableWithBridge');

        $c2->refresh();
        $this->assertSame('active', $c2->status);
        $this->assertSame($pkg10->id, $c2->package_id);
        $this->assertEquals(750.00, (float) $c2->billing->monthly_rent);
        $this->assertEquals(975.00, (float) $c2->billing->paid_amount);
    }
}
