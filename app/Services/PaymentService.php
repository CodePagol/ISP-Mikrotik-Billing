<?php

namespace App\Services;

use App\Events\PackagePurchased;
use App\Http\Controllers\ScheduledTasksController;
use App\Http\Controllers\MikrotikController;
use App\Http\Controllers\SMSController;
use App\Models\BillingInfo;
use App\Models\CollectionSummary;
use App\Models\CustomersInfo;
use App\Models\PaymentSummary;
use App\Models\PPPSecrets;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentService
{
    /**
     * Process a successful online payment, update billing records,
     * record collection summary, and activate the user on MikroTik.
     */
    public function processSuccessPayment(CustomersInfo $customer, float $amount, string $gateway, string $trxId): bool
    {
        DB::beginTransaction();
        try {
            // Idempotency guard: prevent duplicate processing of the same transaction ID
            if ($trxId !== '' && CollectionSummary::where('transaction_id', $trxId)->lockForUpdate()->exists()) {
                DB::commit();

                return true;
            }

            $billing = BillingInfo::where('customer_bill_unique_id', $customer->customer_unique_id)
                ->lockForUpdate()
                ->first();
            if (! $billing) {
                throw new \Exception("Billing information not found for customer {$customer->customer_unique_id}");
            }

            // Fetch reseller of the voucher if it was voucher recharge, or customer's reseller
            $reseller = null;
            if ($gateway === 'voucher') {
                $voucher = \App\Models\Voucher::where('code', $trxId)->first();
                if ($voucher) {
                    $reseller = $voucher->reseller;
                }
            }
            if (! $reseller && $customer->reseller_id) {
                $reseller = $customer->reseller;
            }

            // If bill not yet generated for current month, generate it before calculating due and applying payment
            $billGenerated = ScheduledTasksController::generateBillForActivation($customer->customer_unique_id);
            if ($billGenerated) {
                $billing->refresh();
            }

            $useProrated = $reseller ? (bool) $reseller->getSetting('use_prorated_validity', true) : true;
            $allowPartialActivation = $reseller ? (bool) $reseller->getSetting('allow_partial_activation', false) : false;

            $isProratedApplied = false;
            $rent = (float) $billing->monthly_rent ?: 1.00;
            $currentDue = (float) $billing->due_amount;

            if ($useProrated && $amount < $rent && $amount > 0) {
                // Prorated daily validity calculation
                $proratedDays = (int) round(($amount / $rent) * 30);
                if ($proratedDays < 1) {
                    $proratedDays = 1;
                }

                $baseDate = today();
                if ($billing->auto_disable_date) {
                    $currentExpire = Carbon::parse($billing->auto_disable_date)->startOfDay();
                    if ($currentExpire->gt(today())) {
                        $baseDate = $currentExpire;
                    }
                }

                $expireDate = $baseDate->addDays($proratedDays)->format('Y-m-d');
                $newDue = 0.00;
                $isProratedApplied = true;
            } else {
                // Standard monthly billing calculations
                $newDue = max(0.00, $currentDue - $amount);
                $advancePaid = max(0.00, $amount - $currentDue);
                $expireDate = $billing->auto_disable_date;

                $rawDisable = Carbon::parse($billing->auto_disable_date ?: today());
                $now = now();
                $alignedBase = $rawDisable->copy()->setDate($now->year, $now->month, min($rawDisable->day, $now->daysInMonth));

                if ($newDue > 0) {
                    $extra_month = (int) floor($newDue / $rent);
                    if ($extra_month < $billing->auto_disable_month) {
                        $expireDate = $alignedBase->copy()
                            ->subMonthsNoOverflow($extra_month)
                            ->format('Y-m-d');
                    } else {
                        $expireDate = $alignedBase->copy()
                            ->subMonthsNoOverflow((int) $billing->auto_disable_month)
                            ->addMonthsNoOverflow(1)
                            ->format('Y-m-d');
                    }
                } elseif ($advancePaid > 0) {
                    $extra_month = 1 + (int) floor($advancePaid / $rent);
                    $expireDate = $alignedBase->copy()
                        ->addMonthsNoOverflow($extra_month)
                        ->format('Y-m-d');
                } else {
                    $expireDate = $alignedBase->copy()
                        ->addMonthsNoOverflow(1)
                        ->format('Y-m-d');
                }
            }

            // Generate next sequential invoice number safely under row lock
            $maxInvoice = CollectionSummary::lockForUpdate()->max('invoice_no');
            $invoiceNo = $maxInvoice ? ($maxInvoice + 1) : 100001;

            // 2. Create Collection Record
            CollectionSummary::create([
                'customer_collection_unique_id' => $customer->customer_unique_id,
                'collection_date' => Carbon::now(),
                'collection_amount' => $amount,
                'collected_by' => 'Online Payment ('.strtoupper($gateway).')',
                'payment_type' => 'online',
                'payment_method' => $gateway,
                'transaction_id' => $trxId,
                'payment_status' => 'paid',
                'invoice_no' => $invoiceNo,
                'bill_month' => Carbon::now()->format('F Y'),
            ]);

            // 3. Update BillingInfo
            $billing->update([
                'paid_amount' => $billing->paid_amount + $amount,
                'paid_date' => Carbon::now(),
                'auto_disable_date' => $expireDate,
                'due_amount' => $newDue,
            ]);

            // 4. Create Monthly Payment Summary if not exists for the current month
            $summaryExists = PaymentSummary::where('customer_payment_unique_id', $customer->customer_unique_id)
                ->where('summary_date', Carbon::now()->firstOfMonth()->format('Y-m-d'))
                ->exists();

            if (! $summaryExists) {
                PaymentSummary::create([
                    'customer_payment_unique_id' => $customer->customer_unique_id,
                    'summary_date' => Carbon::now()->firstOfMonth()->format('Y-m-d'),
                    'monthly_rent' => $billing->monthly_rent,
                    'additional_charge' => $billing->additional_charge,
                    'vat' => $billing->vat,
                    'previous_due' => $billing->previous_due,
                    'advance' => $billing->advance,
                    'discount' => $billing->discount,
                ]);
            }

            // 5. Update customer status based on due and partial activation setting
            if ($newDue == 0 || $allowPartialActivation || $isProratedApplied) {
                $customer->status = 'active';
                $customer->disable_count = 0;
            } else {
                $customer->status = 'inactive';
            }
            $customer->save();

            // 6. Extend auto_disable_date if today is beyond it
            if (! $isProratedApplied && $billing->auto_disable_date) {
                $autoDisableDate = Carbon::parse($billing->auto_disable_date)->startOfDay();
                $autoDisableMonth = (int) $billing->auto_disable_month;
                $disableDate = $autoDisableDate->copy()->addMonthsNoOverflow($autoDisableMonth);

                if ($disableDate->lte(today())) {
                    while ($disableDate->lte(today())) {
                        $disableDate->addMonthsNoOverflow(1);
                    }

                    $billing->auto_disable_date = $disableDate->copy()->subMonthsNoOverflow($autoDisableMonth)->toDateString();
                    $billing->save();
                }
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('PaymentService processing failed: '.$e->getMessage());
            throw $e;
        }

        // 7. Provision/sync MikroTik Router OUTSIDE the DB transaction so a temporary router timeout never discards a paid collection
        if ($customer->pppUser) {
            try {
                $mtCtrl = app(MikrotikController::class);
                if ($customer->status === 'active') {
                    $mtCtrl->enablePPPSecret(
                        $customer->customer_unique_id,
                        $customer->pppUser->router_name,
                        $customer->pppUser->username
                    );

                    $mtCtrl->updatePPPSecret(
                        $customer->pppUser->router_name,
                        $customer->pppUser->username,
                        'profile',
                        $customer->pppUser->profile
                    );

                    try {
                        $mtCtrl->singleWrite(
                            $customer->pppUser->router_name,
                            '/ppp active remove [find name='.$mtCtrl->mtQuote($customer->pppUser->username).']'
                        );
                    } catch (\Exception $e) {
                        Log::debug('PaymentService session kick skipped: '.$e->getMessage());
                    }

                    PPPSecrets::where('id', $customer->ppp_user_id)->update(['status' => 'active']);
                } else {
                    $mtCtrl->disablePPPSecret(
                        $customer->customer_unique_id,
                        $customer->pppUser->router_name,
                        $customer->pppUser->username
                    );
                    PPPSecrets::where('id', $customer->ppp_user_id)->update(['status' => 'disabled']);
                }
            } catch (\Throwable $routerEx) {
                Log::error("PaymentService committed payment [{$trxId}] for {$customer->customer_unique_id} but router sync failed: ".$routerEx->getMessage());
            }
        }

        // Fire reseller commission event
        event(new PackagePurchased($customer, $amount));

        // 8. Send SMS confirmation
        try {
            $smsData = [
                'recipient' => $customer->mobile,
                'customer_name' => $customer->customer_name,
                'collection_amount' => $amount,
                'ip_or_user_name' => $customer->pppUser->username ?? '',
                'due_amount' => $newDue,
                'company_name' => siteUrlSettings('site_name') ?: config('app.name'),
            ];
            $smsResponse = app(SMSController::class)->paymentCollectionSMS($smsData);
            if ($smsResponse && ! $smsResponse->isSuccessful()) {
                Log::warning("SMS Confirmation not delivered for {$customer->customer_unique_id}: ".$smsResponse->getMessage());
            }
        } catch (\Exception $smsEx) {
            Log::error("SMS Confirmation failed for {$customer->customer_unique_id}: ".$smsEx->getMessage());
        }

        return true;
    }
}
