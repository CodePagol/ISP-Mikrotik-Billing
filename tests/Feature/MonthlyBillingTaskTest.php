<?php

namespace Tests\Feature;

use App\Http\Controllers\ScheduledTasksController;
use App\Models\BillingInfo;
use App\Models\CollectionSummary;
use App\Models\CustomersInfo;
use App\Models\NotificationLogs;
use App\Models\OfficialInfo;
use App\Models\PaymentSummary;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MonthlyBillingTaskTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedCustomer(
        string $id,
        string $status,
        array $billingOverrides = [],
        bool $continueBill = false,
        bool $softDelete = false
    ): CustomersInfo {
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
        ], $billingOverrides));

        OfficialInfo::create([
            'customer_office_unique_id' => $id,
            'billing_type' => 'prepaid',
            'connection_type' => 'fiber',
            'continue_bill' => $continueBill,
        ]);

        if ($softDelete) {
            $customer->delete();
        }

        return $customer;
    }

    #[Test]
    public function inactive_customer_without_continue_bill_does_not_accumulate_monthly_rent(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 31, 23, 45, 0));

        // 1. Inactive with zero due
        $this->seedCustomer('INACT-ZERO', 'inactive', [
            'monthly_rent' => 500.00,
            'previous_due' => 0.00,
            'total_amount' => 0.00,
            'due_amount' => 0.00,
        ]);

        // 2. Inactive with existing due 400 and paid 150 this month
        $this->seedCustomer('INACT-PARTIAL', 'inactive', [
            'monthly_rent' => 500.00,
            'previous_due' => 400.00,
            'total_amount' => 400.00,
            'paid_amount' => 150.00,
            'due_amount' => 250.00,
        ]);

        // 3. Inactive with existing advance 300
        $this->seedCustomer('INACT-ADV', 'inactive', [
            'monthly_rent' => 500.00,
            'previous_due' => 0.00,
            'advance' => 300.00,
            'total_amount' => 0.00,
            'due_amount' => 0.00,
        ]);

        $controller = new ScheduledTasksController();

        // Run month-end billing twice (verifies idempotency) and again next month
        $controller->createMonthlyBill();
        $controller->createMonthlyBill();

        Carbon::setTestNow(Carbon::create(2027, 1, 31, 23, 45, 0));
        $controller->createMonthlyBill();

        $this->assertSame(0, PaymentSummary::where('customer_payment_unique_id', 'INACT-ZERO')->count());
        $this->assertSame(0, PaymentSummary::where('customer_payment_unique_id', 'INACT-PARTIAL')->count());
        $this->assertSame(0, PaymentSummary::where('customer_payment_unique_id', 'INACT-ADV')->count());

        $zero = BillingInfo::where('customer_bill_unique_id', 'INACT-ZERO')->first();
        $this->assertEquals(0.00, (float) $zero->previous_due);
        $this->assertEquals(0.00, (float) $zero->total_amount);
        $this->assertEquals(0.00, (float) $zero->due_amount);

        $partial = BillingInfo::where('customer_bill_unique_id', 'INACT-PARTIAL')->first();
        $this->assertEquals(250.00, (float) $partial->previous_due);
        $this->assertEquals(250.00, (float) $partial->total_amount);
        $this->assertEquals(250.00, (float) $partial->due_amount);
        $this->assertEquals(0.00, (float) $partial->paid_amount);

        $adv = BillingInfo::where('customer_bill_unique_id', 'INACT-ADV')->first();
        $this->assertEquals(0.00, (float) $adv->previous_due);
        $this->assertEquals(300.00, (float) $adv->advance);
        $this->assertEquals(0.00, (float) $adv->due_amount);
    }

    #[Test]
    public function customer_deactivated_mid_month_settles_current_month_once_and_stops_next_month(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 31, 23, 45, 0));

        // Was active in Dec (has Dec PaymentSummary), paid 100, then became inactive before Dec 31
        $this->seedCustomer('MID-INACT', 'inactive', [
            'monthly_rent' => 500.00,
            'previous_due' => 200.00,
            'total_amount' => 700.00,
            'paid_amount' => 100.00,
            'due_amount' => 600.00,
        ]);

        PaymentSummary::create([
            'customer_payment_unique_id' => 'MID-INACT',
            'summary_date' => '2026-12-01 00:00:00',
            'monthly_rent' => 500.00,
            'additional_charge' => 0.00,
            'vat' => 0.00,
            'previous_due' => 200.00,
            'discount' => 0.00,
            'advance' => 0.00,
        ]);

        CollectionSummary::create([
            'customer_collection_unique_id' => 'MID-INACT',
            'collection_date' => '2026-12-15 10:00:00',
            'collection_amount' => 100.00,
            'collected_by' => 'Admin',
            'invoice_no' => 100001,
        ]);

        $controller = new ScheduledTasksController();

        // Dec 31 run (twice to verify idempotency)
        $controller->createMonthlyBill();
        $controller->createMonthlyBill();

        // Jan 1 summary must NOT be created
        $this->assertSame(1, PaymentSummary::where('customer_payment_unique_id', 'MID-INACT')->count());

        $billing = BillingInfo::where('customer_bill_unique_id', 'MID-INACT')->first();
        $this->assertEquals(600.00, (float) $billing->previous_due);
        $this->assertEquals(600.00, (float) $billing->total_amount);
        $this->assertEquals(600.00, (float) $billing->due_amount);
        $this->assertEquals(0.00, (float) $billing->paid_amount);

        // Next month (Jan 31): still inactive -> balance MUST remain 600.00 (no Jan rent added)
        Carbon::setTestNow(Carbon::create(2027, 1, 31, 23, 45, 0));
        $controller->createMonthlyBill();

        $billing->refresh();
        $this->assertSame(1, PaymentSummary::where('customer_payment_unique_id', 'MID-INACT')->count());
        $this->assertEquals(600.00, (float) $billing->previous_due);
        $this->assertEquals(600.00, (float) $billing->total_amount);
        $this->assertEquals(600.00, (float) $billing->due_amount);
    }

    #[Test]
    public function active_and_continue_bill_and_free_and_trashed_customers_are_billed_accurately(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 31, 23, 45, 0));

        // 1. Active customer with 1500 advance payment in Dec (monthly_rent 500 -> 1000 advance remaining for Jan)
        $this->seedCustomer('ACT-ADV', 'active', [
            'monthly_rent' => 500.00,
            'previous_due' => 0.00,
            'total_amount' => 500.00,
            'paid_amount' => 1500.00,
            'due_amount' => 0.00,
        ]);
        CollectionSummary::create([
            'customer_collection_unique_id' => 'ACT-ADV',
            'collection_date' => '2026-12-05 10:00:00',
            'collection_amount' => 1500.00,
            'collected_by' => 'Admin',
            'invoice_no' => 100002,
        ]);

        // 2. Inactive customer WITH continue_bill = true (not billed in Dec, should start billing in Jan without phantom Dec rent)
        $this->seedCustomer('INACT-CONT', 'inactive', [
            'monthly_rent' => 600.00,
            'previous_due' => 100.00,
            'total_amount' => 100.00,
            'due_amount' => 100.00,
        ], continueBill: true);

        // 3. Free customer without continue_bill (must NOT accumulate rent)
        $this->seedCustomer('FREE-CUST', 'free', [
            'monthly_rent' => 500.00,
            'previous_due' => 0.00,
            'total_amount' => 0.00,
            'due_amount' => 0.00,
        ]);

        // 4. Soft-deleted customer (must be skipped with NO orphan notification log)
        $this->seedCustomer('TRASH-CUST', 'active', [
            'monthly_rent' => 500.00,
            'previous_due' => 0.00,
            'total_amount' => 0.00,
            'due_amount' => 0.00,
        ], softDelete: true);

        $controller = new ScheduledTasksController();
        $controller->createMonthlyBill();

        // Active with large advance: Jan total/due clamped to 0.00, advance = 1000.00
        $act = BillingInfo::where('customer_bill_unique_id', 'ACT-ADV')->first();
        $this->assertEquals(1000.00, (float) $act->advance);
        $this->assertEquals(0.00, (float) $act->total_amount);
        $this->assertEquals(0.00, (float) $act->due_amount);

        // Inactive + continue_bill: Jan bill = 100 prev due + 600 Jan rent = 700 (NO phantom Dec rent)
        $cont = BillingInfo::where('customer_bill_unique_id', 'INACT-CONT')->first();
        $this->assertEquals(100.00, (float) $cont->previous_due);
        $this->assertEquals(700.00, (float) $cont->total_amount);
        $this->assertEquals(700.00, (float) $cont->due_amount);
        $this->assertSame(1, PaymentSummary::where('customer_payment_unique_id', 'INACT-CONT')->count());

        // Free customer stays 0.00
        $free = BillingInfo::where('customer_bill_unique_id', 'FREE-CUST')->first();
        $this->assertEquals(0.00, (float) $free->due_amount);
        $this->assertEquals(0.00, (float) $free->previous_due);

        // Trashed customer skipped with zero bills and zero orphan alerts
        $this->assertSame(0, PaymentSummary::where('customer_payment_unique_id', 'TRASH-CUST')->count());
        $this->assertSame(0, NotificationLogs::where('status', 'Orphaned Billing Record Found')->count());
    }

    #[Test]
    public function activating_customer_with_partial_advance_does_not_double_charge_at_month_end(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 5, 10, 0, 0));

        $customer = $this->seedCustomer('ADV-PARTIAL', 'inactive', [
            'monthly_rent' => 1000.00,
            'previous_due' => 0.00,
            'advance' => 300.00,
            'total_amount' => 0.00,
            'due_amount' => 0.00,
        ]);

        // Reactivate customer on Jan 5
        $generated = ScheduledTasksController::generateBillForActivation('ADV-PARTIAL');
        $this->assertTrue($generated);
        $customer->update(['status' => 'active']);

        $billing = BillingInfo::where('customer_bill_unique_id', 'ADV-PARTIAL')->first();
        $this->assertEquals(300.00, (float) $billing->advance);
        $this->assertEquals(700.00, (float) $billing->total_amount);
        $this->assertEquals(700.00, (float) $billing->due_amount);

        // Customer pays the remaining 700 on Jan 10
        CollectionSummary::create([
            'customer_collection_unique_id' => 'ADV-PARTIAL',
            'collection_date' => '2027-01-10 12:00:00',
            'collection_amount' => 700.00,
            'collected_by' => 'Admin',
            'invoice_no' => 200001,
        ]);
        $billing->update(['paid_amount' => 700.00, 'due_amount' => 0.00]);

        // Jan 31 month-end billing: 1000 - 300 (advance) - 700 (paid) = 0 due for Feb!
        Carbon::setTestNow(Carbon::create(2027, 1, 31, 23, 45, 0));
        (new ScheduledTasksController())->createMonthlyBill();

        $billing->refresh();
        $this->assertEquals(0.00, (float) $billing->previous_due);
        $this->assertEquals(0.00, (float) $billing->advance);
        $this->assertEquals(1000.00, (float) $billing->total_amount);
        $this->assertEquals(1000.00, (float) $billing->due_amount);
    }

    #[Test]
    public function activating_customer_with_excess_advance_carries_remaining_credit_across_months(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 5, 10, 0, 0));

        $customer = $this->seedCustomer('ADV-EXCESS', 'inactive', [
            'monthly_rent' => 1000.00,
            'previous_due' => 0.00,
            'advance' => 2500.00,
            'total_amount' => 0.00,
            'due_amount' => 0.00,
        ]);

        // Reactivate customer on Jan 5 -> Jan covered by 2500 advance
        $this->assertTrue(ScheduledTasksController::generateBillForActivation('ADV-EXCESS'));
        $customer->update(['status' => 'active']);

        $billing = BillingInfo::where('customer_bill_unique_id', 'ADV-EXCESS')->first();
        $this->assertEquals(2500.00, (float) $billing->advance);
        $this->assertEquals(0.00, (float) $billing->total_amount);
        $this->assertEquals(0.00, (float) $billing->due_amount);

        // End of Jan -> Feb opens with 1500 advance, 0 due
        Carbon::setTestNow(Carbon::create(2027, 1, 31, 23, 45, 0));
        (new ScheduledTasksController())->createMonthlyBill();

        $billing->refresh();
        $this->assertEquals(0.00, (float) $billing->previous_due);
        $this->assertEquals(1500.00, (float) $billing->advance);
        $this->assertEquals(0.00, (float) $billing->total_amount);
        $this->assertEquals(0.00, (float) $billing->due_amount);

        // End of Feb -> Mar opens with 500 advance, 500 net bill (1000 - 500)
        Carbon::setTestNow(Carbon::create(2027, 2, 28, 23, 45, 0));
        (new ScheduledTasksController())->createMonthlyBill();

        $billing->refresh();
        $this->assertEquals(0.00, (float) $billing->previous_due);
        $this->assertEquals(500.00, (float) $billing->advance);
        $this->assertEquals(500.00, (float) $billing->total_amount);
        $this->assertEquals(500.00, (float) $billing->due_amount);
    }

    #[Test]
    public function activation_preserves_pre_activation_payments_and_backfills_disabled_customer_with_advance(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 5, 10, 0, 0));

        // 1. Inactive customer pays 400 on Jan 2, then reactivates on Jan 5
        $this->seedCustomer('PRE-PAY', 'inactive', [
            'monthly_rent' => 1000.00,
            'previous_due' => 200.00,
            'advance' => 0.00,
            'total_amount' => 200.00,
            'paid_amount' => 400.00,
            'due_amount' => 0.00,
        ]);
        CollectionSummary::create([
            'customer_collection_unique_id' => 'PRE-PAY',
            'collection_date' => '2027-01-02 09:00:00',
            'collection_amount' => 400.00,
            'collected_by' => 'Admin',
            'invoice_no' => 200002,
        ]);

        $this->assertTrue(ScheduledTasksController::generateBillForActivation('PRE-PAY'));
        $preBilling = BillingInfo::where('customer_bill_unique_id', 'PRE-PAY')->first();
        $this->assertEquals(1200.00, (float) $preBilling->total_amount);
        $this->assertEquals(400.00, (float) $preBilling->paid_amount);
        $this->assertEquals(800.00, (float) $preBilling->due_amount);

        // 2. Disabled customer had Dec summary (500 rent, 1200 advance), missed Jan, reactivates in Feb
        Carbon::setTestNow(Carbon::create(2027, 2, 10, 10, 0, 0));
        $this->seedCustomer('DIS-ADV', 'disable', [
            'monthly_rent' => 500.00,
            'previous_due' => 0.00,
            'advance' => 0.00,
            'total_amount' => 0.00,
            'due_amount' => 0.00,
        ]);
        PaymentSummary::create([
            'customer_payment_unique_id' => 'DIS-ADV',
            'summary_date' => '2026-12-01 00:00:00',
            'monthly_rent' => 500.00,
            'additional_charge' => 0.00,
            'vat' => 0.00,
            'previous_due' => 0.00,
            'discount' => 0.00,
            'advance' => 1200.00,
        ]);

        $this->assertTrue(ScheduledTasksController::generateBillForActivation('DIS-ADV'));
        // Dec -> 700 adv carried to Jan; Jan (500 rent) -> 200 adv carried to Feb; Feb (500 rent) -> 300 due
        $this->assertSame(3, PaymentSummary::where('customer_payment_unique_id', 'DIS-ADV')->count());
        $disBilling = BillingInfo::where('customer_bill_unique_id', 'DIS-ADV')->first();
        $this->assertEquals(0.00, (float) $disBilling->previous_due);
        $this->assertEquals(200.00, (float) $disBilling->advance);
        $this->assertEquals(300.00, (float) $disBilling->total_amount);
        $this->assertEquals(300.00, (float) $disBilling->due_amount);
    }
}
