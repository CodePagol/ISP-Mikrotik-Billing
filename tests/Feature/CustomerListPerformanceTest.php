<?php

namespace Tests\Feature;

use App\Models\AddressField;
use App\Models\BillingInfo;
use App\Models\CustomersAddress;
use App\Models\CustomersInfo;
use App\Models\PackageList;
use App\Models\PPPSecrets;
use App\Models\RouterList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerListPerformanceTest extends TestCase
{
    use RefreshDatabase;

    protected function createSuperAdmin(): User
    {
        $role = Role::firstOrCreate(['name' => 'Super Admin']);
        $admin = User::create([
            'name' => 'Super Admin',
            'email' => 'clist-admin@isp.com',
            'mobile' => '01700000000',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $admin->assignRole($role);

        return $admin;
    }

    protected function seedSampleRoutersAndCustomers(): void
    {
        RouterList::create([
            'router_name' => 'CCR1009',
            'ip_address' => '10.0.0.1',
            'username' => 'admin',
            'password' => 'pass',
            'action' => 'connected',
            'ssh_port' => 22,
            'api_port' => 8728,
        ]);

        RouterList::create([
            'router_name' => 'CCR2004',
            'ip_address' => '10.0.0.2',
            'username' => 'admin',
            'password' => 'pass',
            'action' => 'connected',
            'ssh_port' => 22,
            'api_port' => 8728,
        ]);

        $pkg = PackageList::create([
            'package' => '20Mbps',
            'price' => 1000,
            'router_name' => 'CCR1009',
        ]);

        // 12 active customers on CCR1009 (6 paid, 6 unpaid)
        for ($i = 1; $i <= 12; $i++) {
            $ppp = PPPSecrets::create([
                'router_name' => 'CCR1009',
                'username' => "ccr1_user_{$i}",
                'password' => '1234',
                'service' => 'pppoe',
                'profile' => '20Mbps',
                'status' => 'active',
            ]);

            $uid = sprintf('ISP-%03d', $i);
            CustomersInfo::create([
                'customer_unique_id' => $uid,
                'customer_name' => "Active CCR1009 User {$i}",
                'mobile' => sprintf('0171000%04d', $i),
                'address' => "Sector {$i}",
                'ppp_user_id' => $ppp->id,
                'package_id' => $pkg->id,
                'status' => 'active',
            ]);

            $paid = $i <= 6 ? 1000 : 0;
            BillingInfo::create([
                'customer_bill_unique_id' => $uid,
                'monthly_rent' => 1000,
                'total_amount' => 1000,
                'paid_amount' => $paid,
                'due_amount' => 1000 - $paid,
                'billing_type' => 'prepaid',
                'auto_disable' => 1,
                'auto_disable_date' => now()->addDays($i),
            ]);
        }

        // 2 pending customers on CCR1009
        for ($i = 1; $i <= 2; $i++) {
            $ppp = PPPSecrets::create([
                'router_name' => 'CCR1009',
                'username' => "ccr1_pend_{$i}",
                'password' => '1234',
                'service' => 'pppoe',
                'profile' => '20Mbps',
                'status' => 'pending',
            ]);
            $uid = "PEND-R1-{$i}";
            CustomersInfo::create([
                'customer_unique_id' => $uid,
                'customer_name' => "Pending R1 {$i}",
                'mobile' => "0181111111{$i}",
                'ppp_user_id' => $ppp->id,
                'status' => 'pending',
            ]);
        }

        // 1 orphan pending customer with NULL ppp_user_id and NULL billing_infos
        CustomersInfo::create([
            'customer_unique_id' => 'PEND-ORPHAN-1',
            'customer_name' => 'Orphan Pending User',
            'ppp_user_id' => null,
            'status' => 'pending',
        ]);

        // 1 active and 1 pending customer on CCR2004
        $pppR2Active = PPPSecrets::create([
            'router_name' => 'CCR2004',
            'username' => 'ccr2_rahim',
            'password' => '1234',
            'service' => 'pppoe',
            'profile' => '20Mbps',
            'status' => 'active',
        ]);
        CustomersInfo::create([
            'customer_unique_id' => 'R2-ACT-1',
            'customer_name' => 'Rahim CCR2004',
            'mobile' => '01955556666',
            'address' => 'Banani Block C',
            'ppp_user_id' => $pppR2Active->id,
            'status' => 'active',
        ]);
        BillingInfo::create([
            'customer_bill_unique_id' => 'R2-ACT-1',
            'monthly_rent' => 1500,
            'total_amount' => 1500,
            'paid_amount' => 1500,
            'due_amount' => 0,
            'billing_type' => 'prepaid',
            'auto_disable' => 0,
        ]);
        AddressField::create([
            'label' => 'Zone',
            'input_type' => 'text',
        ]);
        CustomersAddress::create([
            'customer_address_unique_id' => 'R2-ACT-1',
            'label_name' => 'Zone',
            'input_type_text' => 'Gulshan-2 Special',
        ]);

        $pppR2Pend = PPPSecrets::create([
            'router_name' => 'CCR2004',
            'username' => 'ccr2_pend_1',
            'password' => '1234',
            'service' => 'pppoe',
            'profile' => '20Mbps',
            'status' => 'pending',
        ]);
        CustomersInfo::create([
            'customer_unique_id' => 'R2-PEND-1',
            'customer_name' => 'Pending R2 Only',
            'ppp_user_id' => $pppR2Pend->id,
            'status' => 'pending',
        ]);
    }

    #[Test]
    public function customer_list_supports_server_side_pagination_and_accurate_grand_totals(): void
    {
        $admin = $this->createSuperAdmin();
        $this->seedSampleRoutersAndCustomers();

        $response = $this->actingAs($admin)->getJson(route('customers.data', [
            'draw' => 1,
            'start' => 0,
            'length' => 10,
            'filter' => 'all_active',
            'router_name' => 'CCR1009',
        ]));

        $response->assertOk();
        $json = $response->json();

        $this->assertSame(1, (int) $json['draw']);
        $this->assertSame(12, (int) $json['recordsTotal']);
        $this->assertSame(12, (int) $json['recordsFiltered']);
        $this->assertCount(10, $json['data']);

        // Grand totals must reflect all 12 CCR1009 active customers (not just the 10 on page 1)
        $this->assertEquals(12000.0, (float) $json['grand_totals']['rent']);
        $this->assertEquals(12000.0, (float) $json['grand_totals']['bill']);
        $this->assertEquals(6000.0, (float) $json['grand_totals']['paid']);
        $this->assertEquals(6000.0, (float) $json['grand_totals']['due']);

        // Page 2 returns remaining 2 rows
        $page2 = $this->actingAs($admin)->getJson(route('customers.data', [
            'draw' => 2,
            'start' => 10,
            'length' => 10,
            'filter' => 'all_active',
            'router_name' => 'CCR1009',
        ]));

        $page2->assertOk();
        $this->assertCount(2, $page2->json('data'));
    }

    #[Test]
    public function customer_list_combines_tab_and_router_filters_consistently_and_handles_null_relations(): void
    {
        $admin = $this->createSuperAdmin();
        $this->seedSampleRoutersAndCustomers();

        // 1. Pending + All Routers includes CCR1009 (2), CCR2004 (1), and Orphan (1) = 4, with non-null flat fields
        $pendingAll = $this->actingAs($admin)->getJson(route('customers.data', [
            'draw' => 1,
            'start' => 0,
            'length' => 10,
            'filter' => 'pending',
            'router_name' => '',
        ]))->assertOk()->json();

        $this->assertSame(4, (int) $pendingAll['recordsTotal']);
        $orphanRow = collect($pendingAll['data'])->firstWhere('customer_unique_id', 'PEND-ORPHAN-1');
        $this->assertNotNull($orphanRow);
        $this->assertSame('', $orphanRow['ppp_username']);
        $this->assertSame('', $orphanRow['ppp_router_name']);
        $this->assertEquals(0.0, (float) $orphanRow['bill_total_amount']);

        // 2. Pending + CCR1009 returns exactly 2
        $pendingR1 = $this->actingAs($admin)->getJson(route('customers.data', [
            'draw' => 2,
            'start' => 0,
            'length' => 10,
            'filter' => 'pending',
            'router_name' => 'CCR1009',
        ]))->assertOk()->json();

        $this->assertSame(2, (int) $pendingR1['recordsTotal']);
        $this->assertCount(2, $pendingR1['data']);

        // 3. Pending + CCR2004 returns exactly 1
        $pendingR2 = $this->actingAs($admin)->getJson(route('customers.data', [
            'draw' => 3,
            'start' => 0,
            'length' => 10,
            'filter' => 'pending',
            'router_name' => 'CCR2004',
        ]))->assertOk()->json();

        $this->assertSame(1, (int) $pendingR2['recordsTotal']);
        $this->assertSame('Pending R2 Only', $pendingR2['data'][0]['customer_name']);

        // 4. Paid + CCR1009 = 6, Unpaid + CCR1009 = 6
        $paidR1 = $this->actingAs($admin)->getJson(route('customers.data', [
            'draw' => 4,
            'start' => 0,
            'length' => 10,
            'filter' => 'collection',
            'router_name' => 'CCR1009',
        ]))->assertOk()->json();
        $this->assertSame(6, (int) $paidR1['recordsTotal']);

        $unpaidR1 = $this->actingAs($admin)->getJson(route('customers.data', [
            'draw' => 5,
            'start' => 0,
            'length' => 10,
            'filter' => 'without_collection',
            'router_name' => 'CCR1009',
        ]))->assertOk()->json();
        $this->assertSame(6, (int) $unpaidR1['recordsTotal']);
    }

    #[Test]
    public function customer_list_server_side_search_and_sorting_work_across_all_columns(): void
    {
        $admin = $this->createSuperAdmin();
        $this->seedSampleRoutersAndCustomers();

        // Search by customer_addresses text
        $byAddress = $this->actingAs($admin)->getJson(route('customers.data', [
            'draw' => 1,
            'start' => 0,
            'length' => 10,
            'filter' => 'all_active',
            'search' => ['value' => 'Gulshan-2 Special'],
        ]))->assertOk()->json();

        $this->assertSame(1, (int) $byAddress['recordsFiltered']);
        $this->assertSame('Rahim CCR2004', $byAddress['data'][0]['customer_name']);
        $this->assertEquals(1500.0, (float) $byAddress['grand_totals']['bill']);

        // Search by PPPoE username
        $byPpp = $this->actingAs($admin)->getJson(route('customers.data', [
            'draw' => 2,
            'start' => 0,
            'length' => 10,
            'filter' => 'all',
            'search' => ['value' => 'ccr2_pend_1'],
        ]))->assertOk()->json();

        $this->assertSame(1, (int) $byPpp['recordsFiltered']);
        $this->assertSame('Pending R2 Only', $byPpp['data'][0]['customer_name']);

        // Verify sorting on every sortable DataTables column without SQL errors
        $sortableColumns = [
            ['data' => 'customer_identity', 'name' => 'customer_name'],
            ['data' => 'customers_address', 'name' => 'customers_address'],
            ['data' => 'billing_breakdown', 'name' => 'billing.monthly_rent'],
            ['data' => 'connection_details', 'name' => 'ppp_user.username'],
            ['data' => 'billing_summary', 'name' => 'billing.total_amount'],
            ['data' => 'disable_details', 'name' => 'disable_details'],
        ];

        foreach ($sortableColumns as $idx => $col) {
            $sortResp = $this->actingAs($admin)->getJson(route('customers.data', [
                'draw' => 10 + $idx,
                'start' => 0,
                'length' => 10,
                'filter' => 'all_active',
                'columns' => [
                    ['data' => $col['data'], 'name' => $col['name'], 'searchable' => 'true', 'orderable' => 'true'],
                ],
                'order' => [
                    ['column' => 0, 'dir' => 'desc'],
                ],
            ]));

            $sortResp->assertOk();
            $this->assertNotEmpty($sortResp->json('data'));
        }
    }

    #[Test]
    public function customer_list_page_renders_with_server_side_datatables_and_ignored_filter_bar(): void
    {
        $admin = $this->createSuperAdmin();
        $this->seedSampleRoutersAndCustomers();

        $this->actingAs($admin)
            ->get(route('customers.index'))
            ->assertOk()
            ->assertSee('serverSide: true', false)
            ->assertSee('wire:ignore', false)
            ->assertSee('CCR1009')
            ->assertSee('CCR2004');
    }
}
