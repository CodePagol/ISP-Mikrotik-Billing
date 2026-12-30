<?php

namespace Tests\Feature;

use App\Livewire\CollectionEdit;
use App\Livewire\CustomerSummary;
use App\Livewire\MainSiteSetup;
use App\Livewire\Payment\Invoice;
use App\Livewire\PaymentCollection;
use App\Livewire\SMSSetup;
use App\Models\AddressField;
use App\Models\BillingInfo;
use App\Models\CollectionSummary;
use App\Models\CustomersAddress;
use App\Models\CustomersInfo;
use App\Models\MainSiteData;
use App\Models\Reseller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerSearchStatusSettingTest extends TestCase
{
    use RefreshDatabase;

    protected function createSuperAdmin(): User
    {
        $role = Role::firstOrCreate(['name' => 'Super Admin']);
        $admin = User::create([
            'name' => 'Super Admin',
            'email' => 'search-admin@isp.com',
            'mobile' => '01711112222',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $admin->assignRole($role);

        return $admin;
    }

    protected function seedCustomersByStatus(): void
    {
        foreach (['active', 'pending', 'disable', 'free', 'inactive'] as $idx => $status) {
            CustomersInfo::create([
                'customer_unique_id' => 'SRCH-'.strtoupper($status),
                'customer_name' => 'TestSearch '.ucfirst($status),
                'mobile' => '0170000000'.$idx,
                'status' => $status,
            ]);
        }

        // Soft-deleted customer
        $trashed = CustomersInfo::create([
            'customer_unique_id' => 'SRCH-TRASHED',
            'customer_name' => 'TestSearch Trashed',
            'mobile' => '01700000099',
            'status' => 'active',
        ]);
        $trashed->delete();

        // Historical collection record for a permanently deleted customer
        CollectionSummary::create([
            'customer_collection_unique_id' => 'SRCH-HISTDEL',
            'collection_amount' => 500,
            'collection_date' => now(),
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'invoice_no' => 990001,
        ]);
    }

    #[Test]
    public function admin_can_configure_independent_search_statuses_per_module_and_empty_context_is_rejected(): void
    {
        $admin = $this->createSuperAdmin();

        // Defaults before saving
        $this->assertSame(CustomersInfo::LIVE_SEARCHABLE_STATUSES, CustomersInfo::getSearchAllowedStatuses('payment_collection'));
        $this->assertSame(CustomersInfo::SEARCHABLE_STATUSES, CustomersInfo::getSearchAllowedStatuses('customer_summary'));

        // Empty list for a single context is rejected by validation
        Livewire::actingAs($admin)
            ->test(MainSiteSetup::class)
            ->set('data.site_name', 'My ISP')
            ->set('data.portal_name', 'My Portal')
            ->set('data.site_locale', 'en')
            ->set('data.main_site_locale', 'en')
            ->set('data.customer_search_statuses.payment_collection', [])
            ->call('save')
            ->assertHasErrors(['data.customer_search_statuses.payment_collection']);

        // Configure different statuses per search module and save
        Livewire::actingAs($admin)
            ->test(MainSiteSetup::class)
            ->set('data.site_name', 'My ISP')
            ->set('data.portal_name', 'My Portal')
            ->set('data.site_locale', 'en')
            ->set('data.main_site_locale', 'en')
            ->call('setCustomerSearchPreset', 'active_only', 'payment_collection')
            ->call('setCustomerSearchPreset', 'active_disable', 'collection_edit')
            ->set('data.customer_search_statuses.payment_invoice', ['active', 'free'])
            ->set('data.customer_search_statuses.customer_summary', ['active', 'pending', 'deleted'])
            ->set('data.customer_search_statuses.sms_search', ['pending'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['active'], CustomersInfo::getSearchAllowedStatuses('payment_collection'));
        $this->assertSame(['active', 'disable'], CustomersInfo::getSearchAllowedStatuses('collection_edit'));
        $this->assertSame(['active', 'free'], CustomersInfo::getSearchAllowedStatuses('payment_invoice'));
        $this->assertSame(['active', 'pending', 'deleted'], CustomersInfo::getSearchAllowedStatuses('customer_summary'));
        $this->assertSame(['pending'], CustomersInfo::getSearchAllowedStatuses('sms_search'));
    }

    #[Test]
    public function each_search_page_independently_uses_its_own_configured_statuses(): void
    {
        $admin = $this->createSuperAdmin();
        $this->seedCustomersByStatus();

        // Set DISTINCT status lists per search screen simultaneously
        MainSiteData::setValue('customer_search_statuses', [
            'payment_collection' => ['active'],
            'collection_edit' => ['active', 'disable'],
            'payment_invoice' => ['active', 'free'],
            'customer_summary' => ['active', 'pending', 'deleted'],
            'sms_search' => ['inactive', 'pending'],
        ]);
        Cache::flush();

        $this->actingAs($admin);

        // 1. PaymentCollection -> ONLY active
        $payCol = Livewire::test(PaymentCollection::class)
            ->set('customer_list', 'TestSearch');
        $this->assertSame(
            ['SRCH-ACTIVE'],
            collect($payCol->get('customers'))->pluck('customer_unique_id')->sort()->values()->all()
        );

        // 2. CollectionEdit -> active + disable
        $colEdit = Livewire::test(CollectionEdit::class)
            ->set('customer_list', 'TestSearch');
        $this->assertSame(
            ['SRCH-ACTIVE', 'SRCH-DISABLE'],
            collect($colEdit->get('customers'))->pluck('customer_unique_id')->sort()->values()->all()
        );

        // 3. Payment Invoice -> active + free
        $inv = Livewire::test(Invoice::class)
            ->set('customer_list', 'TestSearch');
        $this->assertSame(
            ['SRCH-ACTIVE', 'SRCH-FREE'],
            collect($inv->get('customers'))->pluck('customer_unique_id')->sort()->values()->all()
        );

        // 4. CustomerSummary -> active + pending + soft-deleted + historical deleted
        $summary = Livewire::test(CustomerSummary::class)
            ->set('customer_list', 'SRCH-');
        $this->assertSame(
            ['SRCH-ACTIVE', 'SRCH-HISTDEL', 'SRCH-PENDING', 'SRCH-TRASHED'],
            collect($summary->get('customers'))->pluck('customer_unique_id')->sort()->values()->all()
        );

        // 5. SMSSetup -> inactive + pending
        $sms = Livewire::test(SMSSetup::class)
            ->set('searchCustomer', 'TestSearch');
        $this->assertSame(
            ['SRCH-INACTIVE', 'SRCH-PENDING'],
            collect($sms->get('bulkSearchList'))->pluck('customer_unique_id')->sort()->values()->all()
        );

        // 6. Removing 'deleted' from customer_summary hides trashed & historical deleted records
        MainSiteData::setValue('customer_search_statuses', [
            'payment_collection' => ['active'],
            'collection_edit' => ['active'],
            'payment_invoice' => ['active'],
            'customer_summary' => ['active'],
            'sms_search' => ['active'],
        ]);
        Cache::flush();

        $summaryNoDel = Livewire::test(CustomerSummary::class)
            ->set('customer_list', 'SRCH-');
        $this->assertSame(
            ['SRCH-ACTIVE'],
            collect($summaryNoDel->get('customers'))->pluck('customer_unique_id')->all()
        );
    }

    #[Test]
    public function customer_search_preserves_reseller_isolation_with_per_module_status_filter(): void
    {
        $perm = Permission::firstOrCreate(['name' => 'payment-collection']);
        $role = Role::firstOrCreate(['name' => 'Reseller']);
        $role->givePermissionTo($perm);

        $u1 = User::create([
            'name' => 'Reseller A',
            'email' => 'resa@isp.com',
            'mobile' => '01711110001',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $u1->assignRole($role);
        $r1 = Reseller::create(['user_id' => $u1->id, 'company' => 'Res A', 'commission_percentage' => 10, 'balance' => 0, 'status' => 'active', 'phone' => '01711110001']);

        $u2 = User::create([
            'name' => 'Reseller B',
            'email' => 'resb@isp.com',
            'mobile' => '01711110002',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $u2->assignRole($role);
        $r2 = Reseller::create(['user_id' => $u2->id, 'company' => 'Res B', 'commission_percentage' => 10, 'balance' => 0, 'status' => 'active', 'phone' => '01711110002']);

        CustomersInfo::create([
            'reseller_id' => $r1->id,
            'customer_unique_id' => 'RA-001',
            'customer_name' => 'SharedName Active',
            'mobile' => '01755550001',
            'status' => 'active',
        ]);
        CustomersInfo::create([
            'reseller_id' => $r1->id,
            'customer_unique_id' => 'RA-002',
            'customer_name' => 'SharedName Pending',
            'mobile' => '01755550002',
            'status' => 'pending',
        ]);
        CustomersInfo::create([
            'reseller_id' => $r2->id,
            'customer_unique_id' => 'RB-001',
            'customer_name' => 'SharedName OtherReseller',
            'mobile' => '01755550003',
            'status' => 'active',
        ]);

        MainSiteData::setValue('customer_search_statuses', [
            'payment_collection' => ['active'],
            'collection_edit' => ['active', 'pending'],
            'payment_invoice' => ['active'],
            'customer_summary' => ['active', 'pending'],
            'sms_search' => ['active'],
        ]);
        Cache::flush();

        // Reseller A searching in PaymentCollection MUST ONLY see their own active customer
        $comp = Livewire::actingAs($u1)
            ->test(PaymentCollection::class)
            ->set('customer_list', 'SharedName');

        $ids = collect($comp->get('customers'))->pluck('customer_unique_id')->all();
        $this->assertSame(['RA-001'], $ids);
    }

    #[Test]
    public function customer_summary_renders_selected_customer_address_without_undefined_property_error(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        CustomersInfo::create([
            'customer_unique_id' => 'ADDR-001',
            'customer_name' => 'Address Test Customer',
            'mobile' => '01788889999',
            'status' => 'active',
        ]);
        BillingInfo::create([
            'customer_bill_unique_id' => 'ADDR-001',
            'monthly_rent' => 1000,
            'total_amount' => 1000,
            'paid_amount' => 0,
            'due_amount' => 1000,
            'billing_type' => 'prepaid',
            'auto_disable' => 1,
            'auto_disable_date' => now()->addMonth(),
        ]);
        AddressField::create([
            'label' => 'Area',
            'input_type' => 'text',
        ]);
        CustomersAddress::create([
            'customer_address_unique_id' => 'ADDR-001',
            'label_name' => 'Area',
            'input_type_dropdown' => 'Mirpur',
            'input_type_text' => 'House 12',
            'input_type_textarea' => 'Road 4',
        ]);

        Livewire::test(CustomerSummary::class)
            ->call('selectCustomer', encrypt('ADDR-001'))
            ->assertSee('Mirpur, House 12')
            ->assertSee('Road 4');
    }
}
