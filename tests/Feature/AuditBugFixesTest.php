<?php

namespace Tests\Feature;

use App\Http\Controllers\MikrotikController;
use App\Http\Controllers\Payment\SslCommerzPaymentController;
use App\Livewire\Admin\ExpenseManager;
use App\Livewire\Admin\ManagePurchaseRequests;
use App\Livewire\CollectionEdit;
use App\Livewire\Mikrotik\WalledGardenSetup;
use App\Livewire\Reseller\ResellerPackageManagement;
use App\Livewire\Reseller\ResellerVoucherManagement;
use App\Models\BillingInfo;
use App\Models\CollectionSummary;
use App\Models\CustomersInfo;
use App\Models\PackageList;
use App\Models\PPPSecrets;
use App\Models\Reseller;
use App\Models\RouterList;
use App\Models\User;
use App\Models\Voucher;
use App\Services\MikrotikSSHService;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuditBugFixesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function mikrotik_controller_detects_after_message_trap_and_rewrites_stateless_ssh_indices(): void
    {
        $ctrl = app(MikrotikController::class);
        $ref = new ReflectionClass($ctrl);

        $trapMethod = $ref->getMethod('extractApiTrapMessage');
        $trapMethod->setAccessible(true);

        $this->assertEquals('no such item', $trapMethod->invoke($ctrl, ['after' => ['message' => 'no such item']]));
        $this->assertEquals('failure', $trapMethod->invoke($ctrl, ['!trap' => [['message' => 'failure']]]));
        $this->assertNull($trapMethod->invoke($ctrl, [['.id' => '*1', 'name' => 'alice']]));

        $sshRewrite = $ref->getMethod('rewriteStatelessSshNumbers');
        $sshRewrite->setAccessible(true);

        $rewritten = $sshRewrite->invoke($ctrl, '/ip firewall filter enable numbers=0');
        $this->assertEquals('/ip firewall filter enable numbers=[:pick [/ip firewall filter find] 0]', $rewritten);

        $keptInternalId = $sshRewrite->invoke($ctrl, '/ip firewall filter enable numbers=*1A');
        $this->assertEquals('/ip firewall filter enable numbers=*1A', $keptInternalId);
    }

    #[Test]
    public function mikrotik_ssh_terse_parser_handles_flags_names_and_cli_errors(): void
    {
        $ref = new ReflectionClass(MikrotikSSHService::class);
        $sshService = $ref->newInstanceWithoutConstructor();

        $parseTerse = $ref->getMethod('parseTerseFormat');
        $parseTerse->setAccessible(true);

        $sample = <<<'ROS'
 0    name="XPON_active_user" service=pppoe profile="10M"
 1 X  name="suspended_user" service=pppoe comment="note \"quoted\""
 2    chain=forward action=accept
ROS;

        $parsed = $parseTerse->invoke($sshService, $sample);

        $this->assertCount(3, $parsed);
        $this->assertEquals('0', $parsed[0]['.id']);
        $this->assertEquals('active', $parsed[0]['status']);
        $this->assertEquals('false', $parsed[0]['disabled']);
        $this->assertEquals('XPON_active_user', $parsed[0]['name']);

        $this->assertEquals('1', $parsed[1]['.id']);
        $this->assertEquals('disable', $parsed[1]['status']);
        $this->assertEquals('true', $parsed[1]['disabled']);
        $this->assertEquals('note "quoted"', $parsed[1]['comment']);

        $this->assertEquals('2', $parsed[2]['.id']);
        $this->assertArrayNotHasKey('name', $parsed[2]);

        $isCliError = $ref->getMethod('isCliErrorOutput');
        $isCliError->setAccessible(true);

        $this->assertTrue($isCliError->invoke($sshService, 'syntax error (line 1 column 36)'));
        $this->assertTrue($isCliError->invoke($sshService, "ip hotspot user profile print without-paging terse show-sensitive\nexpected end of command (line 1 column 52)"));
        $this->assertFalse($isCliError->invoke($sshService, $sample));

        // Verify Flags: * - default header + default (*) flag rows parse as terse associative arrays (not colon/string)
        $hotspotProfilesRaw = <<<'ROS'
Flags: * - default
 0 * name="default" idle-timeout=none keepalive-timeout=2m shared-users=1
 1   name="5Mbps" rate-limit="5M/5M" shared-users=1
ROS;
        $isTerse = $ref->getMethod('isTerseFormat');
        $isTerse->setAccessible(true);
        $isColon = $ref->getMethod('isColonFormat');
        $isColon->setAccessible(true);

        $this->assertTrue($isTerse->invoke($sshService, $hotspotProfilesRaw));
        $this->assertFalse($isColon->invoke($sshService, $hotspotProfilesRaw));

        $parsedProfiles = $parseTerse->invoke($sshService, $hotspotProfilesRaw);
        $this->assertCount(2, $parsedProfiles);
        $this->assertSame('default', $parsedProfiles[0]['name']);
        $this->assertSame('5Mbps', $parsedProfiles[1]['name']);

        // Verify MikrotikController::getItems does not append show-sensitive for /ip/hotspot/user/profile and strips non-array items
        $capturedSsh = null;
        $partialCtrl = $this->partialMock(MikrotikController::class, function ($mock) use (&$capturedSsh) {
            $mock->shouldReceive('singleRead')
                ->once()
                ->andReturnUsing(function (string $r, string $apiCmd, string $sshCmd) use (&$capturedSsh) {
                    $capturedSsh = $sshCmd;

                    return ['raw-string-error-line', ['name' => 'default']];
                });
        });

        $items = $partialCtrl->getItems('Core1', '/ip/hotspot/user/profile');
        $this->assertSame('/ip hotspot user profile print without-paging terse', $capturedSsh);
        $this->assertSame([['name' => 'default']], $items);
    }

    #[Test]
    public function unauthorized_users_are_blocked_from_backups_mock_payments_and_admin_actions(): void
    {
        $perm = Permission::create(['name' => 'basic-view']);
        $user = User::create([
            'name' => 'Basic User',
            'email' => 'basic@isp.com',
            'mobile' => '01700000001',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $user->givePermissionTo($perm);

        // 1. Mock payment endpoint rejects unauthenticated requests on portal host
        $baseDomain = parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost';
        $this->withHeaders(['Host' => 'portal.'.$baseDomain])
            ->post('http://portal.'.$baseDomain.'/payment/mock/submit', [
                'customer_id' => 1,
                'amount' => 500,
                'gateway' => 'bkash',
            ])->assertStatus(302);

        // 2. Authenticated non-admin user (who has other permissions) gets 403 on DB/router backup download
        $this->actingAs($user)
            ->get('/system/db-backup/download/test.rsc')
            ->assertStatus(403);

        // 3. Authenticated non-admin gets 403 on WalledGardenSetup, ExpenseManager, ManagePurchaseRequests
        Livewire::actingAs($user)->test(WalledGardenSetup::class)->assertForbidden();
        Livewire::actingAs($user)->test(ExpenseManager::class)->assertForbidden();
        Livewire::actingAs($user)->test(ManagePurchaseRequests::class)->assertForbidden();

        // 4. Sanctum MFS webhook rejects non-privileged user tokens
        $token = $user->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/payment/mfs/sms-receiver', [
                'sender' => 'bKash',
                'message' => 'You have received Tk 500.00 TrxID ABC123 Ref CUST1',
            ])->assertStatus(403);
    }

    #[Test]
    public function reseller_cancel_upfront_voucher_refunds_discounted_cost_only(): void
    {
        $role = Role::create(['name' => 'Reseller']);
        $user = User::create([
            'name' => 'Discount Reseller',
            'email' => 'disc@reseller.com',
            'password' => bcrypt('password'),
        ]);
        $user->assignRole($role);

        $reseller = Reseller::create([
            'user_id' => $user->id,
            'commission_percentage' => 20.00,
            'balance' => 100.00,
            'status' => 'active',
            'settings' => ['pay_discounted_upfront' => true],
        ]);

        Livewire::actingAs($user)
            ->test(ResellerVoucherManagement::class)
            ->set('type', 'fixed_amount')
            ->set('value', 100)
            ->set('count', 1)
            ->set('expiry_date', now()->addDays(30)->format('Y-m-d'))
            ->call('generate')
            ->assertHasNoErrors();

        $reseller->refresh();
        $this->assertEquals(20.00, (float) $reseller->balance); // paid 80 from 100

        $voucher = Voucher::firstOrFail();
        $this->assertTrue((bool) $voucher->commission_paid_upfront);

        Livewire::actingAs($user)
            ->test(ResellerVoucherManagement::class)
            ->call('cancelVoucher', $voucher->id);

        $reseller->refresh();
        $voucher->refresh();

        $this->assertEquals('cancelled', $voucher->status);
        // Should refund discounted cost (80), restoring original balance of 100 (NOT 120!)
        $this->assertEquals(100.00, (float) $reseller->balance);
    }

    #[Test]
    public function two_resellers_can_create_custom_packages_with_same_name(): void
    {
        $role = Role::create(['name' => 'Reseller']);

        $u1 = User::create(['name' => 'Reseller One', 'email' => 'r1@isp.com', 'password' => bcrypt('password')]);
        $u1->assignRole($role);
        Reseller::create(['user_id' => $u1->id, 'commission_percentage' => 10, 'balance' => 0, 'status' => 'active']);

        $u2 = User::create(['name' => 'Reseller Two', 'email' => 'r2@isp.com', 'password' => bcrypt('password')]);
        $u2->assignRole($role);
        Reseller::create(['user_id' => $u2->id, 'commission_percentage' => 10, 'balance' => 0, 'status' => 'active']);

        Livewire::actingAs($u1)
            ->test(ResellerPackageManagement::class)
            ->set('package', '10Mbps')
            ->set('price', 500)
            ->set('speed', '10 Mbps')
            ->call('save')
            ->assertHasNoErrors();

        Livewire::actingAs($u2)
            ->test(ResellerPackageManagement::class)
            ->set('package', '10Mbps')
            ->set('price', 600)
            ->set('speed', '10 Mbps')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals(2, PackageList::where('package', '10Mbps')->count());
    }

    #[Test]
    public function payment_service_commits_payment_even_if_router_fails_is_idempotent_and_avoids_month_overflow(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 2, 15, 12, 0, 0));

        try {
            RouterList::create([
                'router_name' => 'MissingRouter',
                'ip_address' => '10.0.0.1',
                'username' => 'admin',
                'password' => 'pass',
                'action' => 'connected',
                'ssh_port' => 22,
                'api_port' => 8728,
            ]);

            $ppp = PPPSecrets::create([
                'router_name' => 'MissingRouter',
                'username' => 'alice_ppp',
                'password' => 'secret123',
                'service' => 'pppoe',
                'profile' => '10Mbps',
                'status' => 'disable',
            ]);

            $customer = CustomersInfo::create([
                'customer_unique_id' => 'CUST-PAY-1',
                'customer_name' => 'Alice Pay',
                'mobile' => '8801711111111',
                'ppp_user_id' => $ppp->id,
                'status' => 'disable',
            ]);

            $billing = BillingInfo::create([
                'customer_bill_unique_id' => $customer->customer_unique_id,
                'billing_type' => 'prepaid',
                'monthly_rent' => 500.00,
                'total_amount' => 500.00,
                'due_amount' => 500.00,
                'paid_amount' => 0.00,
                'auto_disable_date' => '2026-01-31',
                'auto_disable_month' => 1,
            ]);

            // Mock MikrotikController throwing when trying to enable PPP secret
            $this->mock(MikrotikController::class, function ($mock) {
                $mock->shouldReceive('enablePPPSecret')->andThrow(new \Exception('Router unreachable timeout'));
                $mock->shouldReceive('mtQuote')->andReturn('"alice_ppp"');
            });

            $service = app(PaymentService::class);
            $result = $service->processSuccessPayment($customer, 500.00, 'bkash', 'TRX_UNIQUE_999');
            $this->assertTrue($result);

            // Second replay with identical trxId must be idempotent
            $service->processSuccessPayment($customer->fresh(), 500.00, 'bkash', 'TRX_UNIQUE_999');

            $billing->refresh();
            $this->assertEquals(1, CollectionSummary::where('transaction_id', 'TRX_UNIQUE_999')->count());
            $this->assertEquals(500.00, (float) $billing->paid_amount);
            $this->assertEquals(0.00, (float) $billing->due_amount);
            // 2026-01-31 aligned to Feb 2026 (28th) + 1 month without overflow => 2026-03-28 (never 2026-04-03!)
            $this->assertEquals('2026-03-28', $billing->auto_disable_date);
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function collection_edit_prevents_cross_reseller_delete_idor(): void
    {
        $perm = Permission::create(['name' => 'payment-collection-edit']);
        $role = Role::create(['name' => 'Reseller']);
        $role->givePermissionTo($perm);

        $u1 = User::create(['name' => 'Reseller 1', 'email' => 'idor1@isp.com', 'password' => bcrypt('password')]);
        $u1->assignRole($role);
        $r1 = Reseller::create(['user_id' => $u1->id, 'commission_percentage' => 10, 'balance' => 0, 'status' => 'active']);

        $u2 = User::create(['name' => 'Reseller 2', 'email' => 'idor2@isp.com', 'password' => bcrypt('password')]);
        $u2->assignRole($role);
        $r2 = Reseller::create(['user_id' => $u2->id, 'commission_percentage' => 10, 'balance' => 0, 'status' => 'active']);

        $victim = CustomersInfo::create([
            'reseller_id' => $r2->id,
            'customer_unique_id' => 'VICTIM-1',
            'customer_name' => 'Victim Customer',
            'mobile' => '8801711111112',
            'status' => 'active',
        ]);
        BillingInfo::create([
            'customer_bill_unique_id' => $victim->customer_unique_id,
            'billing_type' => 'prepaid',
            'monthly_rent' => 500,
            'paid_amount' => 500,
            'due_amount' => 0,
        ]);
        $collection = CollectionSummary::create([
            'customer_collection_unique_id' => $victim->customer_unique_id,
            'collection_date' => now(),
            'collection_amount' => 500,
            'collected_by' => 'idor2@isp.com',
            'payment_status' => 'paid',
            'invoice_no' => 100555,
        ]);

        Livewire::actingAs($u1)
            ->test(CollectionEdit::class)
            ->call('deleteCollection', $collection->id);

        $this->assertDatabaseHas('collection_summaries', ['id' => $collection->id]);
    }

    #[Test]
    public function sslcommerz_live_endpoint_uses_securepay(): void
    {
        \App\Models\MainSiteData::setValue('payment_sslcommerz_sandbox', 0);

        $ctrl = app(SslCommerzPaymentController::class);
        $ref = new ReflectionClass($ctrl);
        $method = $ref->getMethod('getSslConfig');
        $method->setAccessible(true);

        $config = $method->invoke($ctrl);
        $this->assertEquals('https://securepay.sslcommerz.com', $config['base_url']);
    }
}
