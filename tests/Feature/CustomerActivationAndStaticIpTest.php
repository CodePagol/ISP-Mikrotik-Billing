<?php

namespace Tests\Feature;

use App\Http\Controllers\MikrotikController;
use App\Http\Controllers\ScheduledTasksController;
use App\Livewire\CustomerList;
use App\Livewire\EditCustomer;
use App\Livewire\Reseller\ResellerCustomerList;
use App\Models\BillingInfo;
use App\Models\CustomersInfo;
use App\Models\OfficialInfo;
use App\Models\PaymentSummary;
use App\Models\PPPSecrets;
use App\Models\Reseller;
use App\Models\RouterList;
use App\Models\User;
use App\Services\ProRataBridgeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerActivationAndStaticIpTest extends TestCase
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
            'name' => 'Main Admin',
            'email' => 'main-admin@isp.com',
            'mobile' => '01710000001',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $admin->assignRole($role);

        return $admin;
    }

    private function createReseller(string $email, array $permissions = []): array
    {
        $role = Role::firstOrCreate(['name' => 'Reseller']);
        $user = User::create([
            'name' => 'Reseller User',
            'email' => $email,
            'mobile' => '0171000'.rand(1000, 9999),
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);

        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['name' => $perm]);
            $user->givePermissionTo($perm);
        }

        $reseller = Reseller::create([
            'user_id' => $user->id,
            'company' => 'Reseller Net',
            'commission_percentage' => 10,
            'balance' => 0,
            'status' => 'active',
        ]);

        return [$user, $reseller];
    }

    private function seedRouter(string $name = 'MainRouter'): RouterList
    {
        return RouterList::create([
            'router_name' => $name,
            'ip_address' => '10.0.0.1',
            'username' => 'admin',
            'password' => 'secret',
            'action' => 'connected',
            'ssh_port' => 22,
            'api_port' => 8728,
        ]);
    }

    private function seedCustomer(
        string $id,
        string $status,
        string $disableDate = '2027-01-03',
        array $billingOverrides = [],
        ?int $resellerId = null,
        ?int $pppUserId = null
    ): CustomersInfo {
        $customer = CustomersInfo::create([
            'customer_unique_id' => $id,
            'customer_name' => "Customer {$id}",
            'mobile' => '01700000000',
            'status' => $status,
            'reseller_id' => $resellerId,
            'ppp_user_id' => $pppUserId,
        ]);

        BillingInfo::create(array_merge([
            'customer_bill_unique_id' => $id,
            'monthly_rent' => 500.00,
            'additional_charge' => 0.00,
            'vat' => 0.00,
            'previous_due' => 0.00,
            'discount' => 0.00,
            'advance' => 0.00,
            'total_amount' => 500.00,
            'paid_amount' => 0.00,
            'due_amount' => 500.00,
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

        return $customer->fresh(['billing', 'pppUser']);
    }

    #[Test]
    public function edit_customer_save_ppp_moves_inactive_to_pending_preserving_cycle_and_blocks_direct_active_status(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 25, 10, 0, 0));
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);
        $this->seedRouter('MainRouter');

        $customer = $this->seedCustomer('PEND-PPP-1', 'inactive', '2026-11-03', [
            'total_amount' => 0.00,
            'due_amount' => 0.00,
        ]);

        $mtMock = Mockery::mock(MikrotikController::class)->makePartial();
        $mtMock->shouldReceive('singleRead')->andReturn([]);
        $mtMock->shouldReceive('singleWrite')
            ->once()
            ->withArgs(function (string $router, string $cmd) {
                return $router === 'MainRouter'
                    && str_contains($cmd, '/ppp secret add')
                    && str_contains($cmd, 'name="ppp101"')
                    && str_contains($cmd, 'disabled=yes');
            })
            ->andReturn('OK');
        $this->app->instance(MikrotikController::class, $mtMock);

        // Save PPP user in EditCustomer -> must move to 'pending', preserve '2026-11-03' cycle date, and NOT show/allow 'active' status option
        Livewire::test(EditCustomer::class, ['customerId' => encrypt('PEND-PPP-1')])
            ->assertDontSee('<option value="active">', false)
            ->set('router_name', 'MainRouter')
            ->set('service', 'pppoe')
            ->set('profile', '10Mbps')
            ->set('username', 'ppp101')
            ->set('password', 'secret123')
            ->call('savePPPUser');

        $customer->refresh();
        $this->assertSame('pending', $customer->status);
        $this->assertNotNull($customer->ppp_user_id);
        $this->assertSame('pending', $customer->pppUser->status);
        // Existing fixed cycle date (Day 3) preserved — NOT overwritten to today+30
        $this->assertSame('2026-11-03', Carbon::parse($customer->billing->auto_disable_date)->toDateString());

        // Attempting to force status='active' directly via EditCustomer::updateCustomer is blocked
        Livewire::test(EditCustomer::class, ['customerId' => encrypt('PEND-PPP-1')])
            ->call('updateCustomer', 'official.status', 'active');

        $customer->refresh();
        $this->assertSame('pending', $customer->status);
    }

    #[Test]
    public function static_ip_full_lifecycle_create_pending_enable_edit_disable_and_delete_uses_simple_queue(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 25, 10, 0, 0));
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);
        $this->seedRouter('StaticRouter');

        $customer = $this->seedCustomer('STATIC-LIFE-1', 'inactive', '2026-12-03', [
            'total_amount' => 0.00,
            'due_amount' => 0.00,
        ]);

        $recordedCommands = [];
        $mtMock = Mockery::mock(MikrotikController::class)->makePartial();
        $mtMock->shouldReceive('singleRead')->andReturn([]);
        $mtMock->shouldReceive('singleWrite')
            ->andReturnUsing(function (string $router, string $cmd) use (&$recordedCommands) {
                $recordedCommands[] = "{$router}:{$cmd}";

                return 'OK';
            });
        $this->app->instance(MikrotikController::class, $mtMock);

        // 1. Save Static IP in EditCustomer (no password!) -> creates disabled simple queue & moves customer to 'pending'
        Livewire::test(EditCustomer::class, ['customerId' => encrypt('STATIC-LIFE-1')])
            ->set('router_name', 'StaticRouter')
            ->set('service', 'static')
            ->set('interface', 'ether2')
            ->set('queue_name', 'SQ-101')
            ->set('ip_address', '192.168.50.10')
            ->set('bandwidth', '10M/10M')
            ->call('savePPPUser')
            ->assertHasNoErrors();

        $customer->refresh();
        $this->assertSame('pending', $customer->status);
        $this->assertNotNull($customer->ppp_user_id);
        $this->assertSame('static', $customer->pppUser->service);
        $this->assertSame('SQ-101', $customer->pppUser->username);
        $this->assertSame('192.168.50.10', $customer->pppUser->ppp_remote_ip);
        $this->assertSame('2026-12-03', Carbon::parse($customer->billing->auto_disable_date)->toDateString());
        $this->assertStringContainsString('/queue simple add name="SQ-101" target="192.168.50.10" max-limit="10M/10M"', $recordedCommands[0]);
        $this->assertStringContainsString('disabled=yes', $recordedCommands[0]);

        // 2. Enable from CustomerList modal -> enables simple queue (NOT /ppp secret!) and applies extra days
        Livewire::test(CustomerList::class)
            ->call('openEnableModal', encrypt('STATIC-LIFE-1'))
            ->set('enableBridgeMode', ProRataBridgeService::MODE_BRIDGE_ONLY)
            ->set('enableCollectNow', true)
            ->call('confirmEnableWithBridge');

        $customer->refresh();
        $this->assertSame('active', $customer->status);
        $this->assertSame('active', $customer->pppUser->status);
        $this->assertContains('StaticRouter:/queue simple enable [find name="SQ-101"]', $recordedCommands);
        foreach ($recordedCommands as $cmd) {
            $this->assertStringNotContainsString('/ppp secret', $cmd);
        }

        // 3. Inline edit IP (ppp_remote_ip) and bandwidth on Static IP -> updates /queue simple target & max-limit
        Livewire::test(EditCustomer::class, ['customerId' => encrypt('STATIC-LIFE-1')])
            ->call('updateCustomer', 'pppUser.ppp_remote_ip', '192.168.50.99')
            ->call('updateCustomer', 'pppUser.bandwidth', '20M/20M')
            // 4. Disable customer -> disables simple queue
            ->call('updateCustomer', 'official.status', 'disable');

        $customer->refresh();
        $this->assertSame('disable', $customer->status);
        $this->assertSame('192.168.50.99', $customer->pppUser->ppp_remote_ip);
        $this->assertSame('20M/20M', $customer->pppUser->bandwidth);
        $this->assertContains('StaticRouter:/queue simple set target="192.168.50.99" [find name="SQ-101"]', $recordedCommands);
        $this->assertContains('StaticRouter:/queue simple set max-limit="20M/20M" [find name="SQ-101"]', $recordedCommands);
        $this->assertContains('StaticRouter:/queue simple disable [find name="SQ-101"]', $recordedCommands);

        // 5. Delete PPP/Static User -> removes simple queue, clears ppp_user_id, marks inactive
        Livewire::test(EditCustomer::class, ['customerId' => encrypt('STATIC-LIFE-1')])
            ->call('deletePPPUser');

        $customer->refresh();
        $this->assertSame('inactive', $customer->status);
        $this->assertNull($customer->ppp_user_id);
        $this->assertContains('StaticRouter:/queue simple remove [find name="SQ-101"]', $recordedCommands);
    }

    #[Test]
    public function reseller_can_enable_only_with_permission_and_only_own_non_inactive_customers(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 25, 11, 0, 0));
        $this->seedRouter('MainRouter');

        // Reseller A: NO enable-customer permission
        [$userNoPerm, $resellerA] = $this->createReseller('reseller-noperm@isp.com', ['edit-customer']);
        $custA = $this->seedCustomer('RES-A-1', 'pending', '2027-01-03', [], $resellerA->id);

        $this->actingAs($userNoPerm);
        Livewire::test(ResellerCustomerList::class)
            ->call('openEnableModal', encrypt('RES-A-1'))
            ->assertSet('enablingCustomerId', null);

        Livewire::test(ResellerCustomerList::class)
            ->call('enableCustomer', encrypt('RES-A-1'));

        $this->assertSame('pending', $custA->fresh()->status);

        // Reseller B: HAS enable-customer permission
        [$userWithPerm, $resellerB] = $this->createReseller('reseller-perm@isp.com', ['edit-customer', 'enable-customer']);
        $ppp = PPPSecrets::create([
            'router_name' => 'MainRouter',
            'username' => 'res_user_1',
            'password' => 'pass',
            'service' => 'pppoe',
            'profile' => '10Mbps',
            'status' => 'pending',
        ]);
        $custB = $this->seedCustomer('RES-B-1', 'pending', '2027-01-03', [], $resellerB->id, $ppp->id);
        $custBInactive = $this->seedCustomer('RES-B-INACT', 'inactive', '2027-01-03', [], $resellerB->id);

        $mtMock = Mockery::mock(MikrotikController::class)->makePartial();
        $mtMock->shouldReceive('enableCustomerConnection')->once();
        $this->app->instance(MikrotikController::class, $mtMock);

        $this->actingAs($userWithPerm);

        // Cannot enable another reseller's customer
        Livewire::test(ResellerCustomerList::class)
            ->call('openEnableModal', encrypt('RES-A-1'))
            ->assertSet('enablingCustomerId', null);

        // Cannot enable inactive customer directly
        Livewire::test(ResellerCustomerList::class)
            ->call('openEnableModal', encrypt('RES-B-INACT'))
            ->assertSet('enablingCustomerId', null);

        // CAN enable own pending customer with Extra Days modal!
        Livewire::test(ResellerCustomerList::class)
            ->call('openEnableModal', encrypt('RES-B-1'))
            ->assertSet('enablingCustomerId', fn ($v) => ! empty($v))
            ->set('enableBridgeMode', ProRataBridgeService::MODE_BRIDGE_ONLY)
            ->set('enableCollectNow', true)
            ->call('confirmEnableWithBridge');

        $custB->refresh();
        $this->assertSame('active', $custB->status);
        $this->assertEquals(150.00, (float) $custB->billing->paid_amount);
        $this->assertEquals(0.00, (float) $custB->billing->due_amount);
    }

    #[Test]
    public function marking_customer_free_zeros_monthly_rent_and_adding_monthly_rent_auto_activates_free_customer(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 15, 10, 0, 0));
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);
        $this->seedRouter('MainRouter');

        $ppp = PPPSecrets::create([
            'router_name' => 'MainRouter',
            'username' => 'free_test_user',
            'password' => 'pass',
            'service' => 'pppoe',
            'profile' => '10Mbps',
            'status' => 'disable',
        ]);

        $customer = $this->seedCustomer('FREE-FLOW-1', 'disable', '2027-01-10', [
            'monthly_rent' => 600.00,
            'total_amount' => 600.00,
            'due_amount' => 600.00,
        ], null, $ppp->id);

        PaymentSummary::create([
            'customer_payment_unique_id' => 'FREE-FLOW-1',
            'summary_date' => '2027-01-01',
            'monthly_rent' => 600.00,
            'additional_charge' => 0.00,
            'vat' => 0.00,
            'discount' => 0.00,
            'previous_due' => 0.00,
            'advance' => 0.00,
        ]);

        $mtMock = Mockery::mock(MikrotikController::class)->makePartial();
        $mtMock->shouldReceive('singleRead')->andReturn([]);
        $mtMock->shouldReceive('enableCustomerConnection')->once();
        $this->app->instance(MikrotikController::class, $mtMock);

        // 1. Mark customer as FREE via EditCustomer -> monthly_rent becomes 0, total/due become 0, router activated
        Livewire::test(EditCustomer::class, ['customerId' => encrypt('FREE-FLOW-1')])
            ->call('updateCustomer', 'official.status', 'free')
            ->assertSet('fields.official.status', 'free')
            ->assertSet('fields.billing.monthly_rent', 0.00)
            ->assertSet('fields.billing.total_amount', 0.00);

        $customer->refresh();
        $this->assertSame('free', $customer->status);
        $this->assertEquals(0.00, (float) $customer->billing->monthly_rent);
        $this->assertEquals(0.00, (float) $customer->billing->total_amount);
        $this->assertEquals(0.00, (float) $customer->billing->due_amount);
        $this->assertEquals(0.00, (float) PaymentSummary::where('customer_payment_unique_id', 'FREE-FLOW-1')->first()->monthly_rent);

        // 2. Add monthly bill via CustomerList Update Bill modal -> Free customer auto-activates to 'active'!
        Livewire::test(CustomerList::class)
            ->call('openBillModal', encrypt('FREE-FLOW-1'))
            ->set('monthly_rent', 700)
            ->call('updateBill');

        $customer->refresh();
        $this->assertSame('active', $customer->status);
        $this->assertEquals(700.00, (float) $customer->billing->monthly_rent);
        $this->assertEquals(700.00, (float) $customer->billing->total_amount);
        $this->assertEquals(700.00, (float) $customer->billing->due_amount);
        $this->assertEquals(700.00, (float) PaymentSummary::where('customer_payment_unique_id', 'FREE-FLOW-1')->first()->monthly_rent);

        // Verify month-end createMonthlyBill() properly carries forward the 700 due + creates Feb 700 bill (= 1400)
        Carbon::setTestNow(Carbon::create(2027, 1, 31, 23, 45, 0));
        (new ScheduledTasksController())->createMonthlyBill();
        $this->assertEquals(700.00, (float) $customer->billing->fresh()->previous_due);
        $this->assertEquals(1400.00, (float) $customer->billing->fresh()->total_amount);

        // 3. Also test adding monthly_rent to a Free customer directly in EditCustomer -> auto-activates too!
        Carbon::setTestNow(Carbon::create(2027, 2, 5, 10, 0, 0));
        $customer2 = $this->seedCustomer('FREE-FLOW-2', 'free', '2027-02-10', [
            'monthly_rent' => 0.00,
            'total_amount' => 0.00,
            'due_amount' => 0.00,
        ]);

        Livewire::test(EditCustomer::class, ['customerId' => encrypt('FREE-FLOW-2')])
            ->call('updateCustomer', 'billing.monthly_rent', 550)
            ->assertSet('fields.official.status', 'active')
            ->assertSet('fields.billing.total_amount', 550.00);

        $customer2->refresh();
        $this->assertSame('active', $customer2->status);
        $this->assertEquals(550.00, (float) $customer2->billing->monthly_rent);
        $this->assertEquals(550.00, (float) $customer2->billing->due_amount);
        $this->assertSame(1, PaymentSummary::where('customer_payment_unique_id', 'FREE-FLOW-2')->count());
    }
}
