<?php

namespace App\Services;

use App\Http\Controllers\MikrotikController;
use App\Http\Controllers\ScheduledTasksController;
use App\Models\BillingInfo;
use App\Models\CollectionSummary;
use App\Models\CustomersInfo;
use App\Models\PaymentSummary;
use App\Models\PPPSecrets;
use Carbon\Carbon;

class ProRataBridgeService
{
    public const MODE_SKIP = 'skip';
    public const MODE_BRIDGE_ONLY = 'bridge_only';
    public const MODE_BRIDGE_PLUS_MONTH = 'bridge_plus_month';

    /**
     * Calculate pro-rata bridge preview details for reactivating a customer while keeping their fixed cycle day
     * or applying an admin/reseller-chosen custom cycle/auto-disable date.
     */
    public function calculatePreview(
        CustomersInfo $customer,
        ?Carbon $activationDate = null,
        ?Carbon $customCycleDate = null,
        ?float $overrideMonthlyRent = null
    ): array {
        $today = ($activationDate ? $activationDate->copy() : Carbon::today())->startOfDay();
        $billing = $customer->billing ?: BillingInfo::where('customer_bill_unique_id', $customer->customer_unique_id)->first();

        $monthlyRent = $overrideMonthlyRent !== null
            ? max(0.00, round($overrideMonthlyRent, 2))
            : (float) ($billing?->monthly_rent ?? 0);
        $additionalCharge = (float) ($billing?->additional_charge ?? 0);
        $vat = (float) ($billing?->vat ?? 0);
        $monthlyTotal = $monthlyRent + $additionalCharge + $vat;
        $previousDue = (float) ($billing?->previous_due ?? 0);
        $currentDue = (float) ($billing?->due_amount ?? 0);
        $advance = (float) ($billing?->advance ?? 0);
        $dailyRate = $monthlyRent > 0 ? round($monthlyRent / 30, 2) : 0.00;

        $rawDisableDate = $billing?->auto_disable_date ? Carbon::parse($billing->auto_disable_date)->startOfDay() : null;

        if ($customCycleDate !== null) {
            $candidate = $customCycleDate->copy()->startOfDay();
            $cycleDay = (int) $candidate->day;

            if ($candidate->isSameDay($today)) {
                $nextCycleDate = $today->copy();
                $gapDays = 0;
                $crossesMonth = false;
            } elseif ($candidate->gt($today)) {
                $nextCycleDate = $candidate->copy();
                $gapDays = (int) $today->diffInDays($nextCycleDate);
                $crossesMonth = ! ($nextCycleDate->year === $today->year && $nextCycleDate->month === $today->month);
            } else {
                // Past date chosen: project its day-of-month to the next upcoming cycle date
                $thisMonthCandidate = $today->copy()->setDate(
                    $today->year,
                    $today->month,
                    min($cycleDay, $today->daysInMonth)
                )->startOfDay();

                if ($thisMonthCandidate->isSameDay($today)) {
                    $nextCycleDate = $thisMonthCandidate->copy();
                    $gapDays = 0;
                    $crossesMonth = false;
                } elseif ($thisMonthCandidate->gt($today)) {
                    $nextCycleDate = $thisMonthCandidate->copy();
                    $gapDays = (int) $today->diffInDays($nextCycleDate);
                    $crossesMonth = false;
                } else {
                    $nextMonth = $today->copy()->startOfMonth()->addMonthNoOverflow();
                    $nextCycleDate = $nextMonth->copy()->setDate(
                        $nextMonth->year,
                        $nextMonth->month,
                        min($cycleDay, $nextMonth->daysInMonth)
                    )->startOfDay();
                    $gapDays = (int) $today->diffInDays($nextCycleDate);
                    $crossesMonth = true;
                }
            }
        } else {
            $cycleDay = $rawDisableDate ? (int) $rawDisableDate->day : (int) $today->day;

            $thisMonthCandidate = $today->copy()->setDate(
                $today->year,
                $today->month,
                min($cycleDay, $today->daysInMonth)
            )->startOfDay();

            if ($thisMonthCandidate->isSameDay($today)) {
                $nextCycleDate = $thisMonthCandidate->copy();
                $gapDays = 0;
                $crossesMonth = false;
            } elseif ($thisMonthCandidate->gt($today)) {
                $nextCycleDate = $thisMonthCandidate->copy();
                $gapDays = (int) $today->diffInDays($nextCycleDate);
                $crossesMonth = false;
            } else {
                $nextMonth = $today->copy()->startOfMonth()->addMonthNoOverflow();
                $nextCycleDate = $nextMonth->copy()->setDate(
                    $nextMonth->year,
                    $nextMonth->month,
                    min($cycleDay, $nextMonth->daysInMonth)
                )->startOfDay();
                $gapDays = (int) $today->diffInDays($nextCycleDate);
                $crossesMonth = true;
            }
        }

        $nextCyclePlusMonth = $nextCycleDate->copy()->addMonthNoOverflow();
        $bridgeAmount = ($gapDays > 0 && $monthlyRent > 0)
            ? min($monthlyRent, round(($monthlyRent / 30) * $gapDays, 2))
            : 0.00;

        return [
            'activation_date' => $today->toDateString(),
            'cycle_day' => $cycleDay,
            'current_auto_disable_date' => $rawDisableDate?->toDateString(),
            'next_cycle_date' => $nextCycleDate->toDateString(),
            'next_cycle_plus_month' => $nextCyclePlusMonth->toDateString(),
            'crosses_month' => $crossesMonth,
            'gap_days' => $gapDays,
            'monthly_rent' => $monthlyRent,
            'monthly_total' => $monthlyTotal,
            'daily_rate' => $dailyRate,
            'bridge_amount' => $bridgeAmount,
            'previous_due' => $previousDue,
            'current_due' => $currentDue,
            'advance' => $advance,
            'auto_disable' => (bool) ($billing?->auto_disable ?? true),
            'auto_disable_month' => (int) ($billing?->auto_disable_month ?? 1),
            'can_bridge' => $gapDays > 0 && $monthlyRent > 0 && $customer->status !== 'free',
        ];
    }

    /**
     * Apply chosen activation billing mode (skip, bridge_only, or bridge_plus_month) to the customer's billing records.
     * Must be called inside a DB transaction BEFORE changing $customer->status to 'active'.
     *
     * @return array{mode: string, bridge_amount: float, collected_amount: float, auto_disable_date: ?string, bill_generated: bool}
     */
    public function applyActivationBilling(
        CustomersInfo $customer,
        BillingInfo $billing,
        string $mode = self::MODE_SKIP,
        ?float $customBridgeAmount = null,
        bool $collectNow = false,
        ?string $collectedBy = null,
        ?Carbon $activationDate = null,
        ?Carbon $customCycleDate = null,
        ?bool $autoDisable = null,
        ?int $autoDisableMonth = null
    ): array {
        $today = ($activationDate ? $activationDate->copy() : Carbon::today())->startOfDay();
        $now = $activationDate ? $activationDate->copy() : Carbon::now();

        if ($autoDisable !== null || $autoDisableMonth !== null) {
            if ($autoDisable !== null) {
                $billing->auto_disable = $autoDisable ? 1 : 0;
            }
            if ($autoDisableMonth !== null) {
                $billing->auto_disable_month = max(0, min(12, $autoDisableMonth));
            }
            $billing->save();
        }

        $preview = $this->calculatePreview($customer, $today, $customCycleDate);

        // 1. Skip bridge -> standard existing activation billing flow
        if ($mode === self::MODE_SKIP || $customer->status === 'free' || ! $preview['can_bridge']) {
            $billGenerated = ScheduledTasksController::generateBillForActivation($customer->customer_unique_id);
            $billing->refresh();

            if ($customCycleDate !== null) {
                $billing->auto_disable_date = $customCycleDate->copy()->startOfDay()->toDateString();
                $billing->save();
            } else {
                $autoDisableDate = $billing->auto_disable_date;
                if ($autoDisableDate) {
                    $parsed = Carbon::parse($autoDisableDate)->startOfDay();
                    $effectiveMonth = (int) ($billing->auto_disable_month ?: 1);
                    $disableDate = $parsed->copy()->addMonthsNoOverflow($effectiveMonth);

                    if ($disableDate->lte($today)) {
                        while ($disableDate->lte($today)) {
                            $disableDate->addMonthNoOverflow();
                        }
                        $billing->auto_disable_date = $disableDate->copy()->subMonthsNoOverflow($effectiveMonth)->toDateString();
                        $billing->save();
                    }
                }
            }

            return [
                'mode' => self::MODE_SKIP,
                'bridge_amount' => 0.00,
                'collected_amount' => 0.00,
                'auto_disable_date' => $billing->auto_disable_date ? Carbon::parse($billing->auto_disable_date)->toDateString() : null,
                'bill_generated' => $billGenerated,
            ];
        }

        $bridgeAmount = $customBridgeAmount !== null
            ? max(0.00, round($customBridgeAmount, 2))
            : (float) $preview['bridge_amount'];

        $currentMonthStart = $today->copy()->startOfMonth();
        $currentMonthEnd = $today->copy()->endOfMonth();
        $nextMonthStart = $today->copy()->addMonthNoOverflow()->startOfMonth();
        $nextCycleDate = Carbon::parse($preview['next_cycle_date'])->startOfDay();
        $nextCyclePlusMonth = Carbon::parse($preview['next_cycle_plus_month'])->startOfDay();
        $crossesMonth = (bool) $preview['crosses_month'];

        $carryOverDue = (float) $billing->previous_due;
        $carryOverAdvance = (float) $billing->advance;
        $discount = (float) $billing->discount;
        $monthlyRecurring = (float) $billing->monthly_rent + (float) $billing->additional_charge + (float) $billing->vat;

        $existingCurrentPaid = (float) CollectionSummary::where('customer_collection_unique_id', $customer->customer_unique_id)
            ->whereBetween('collection_date', [$currentMonthStart, $currentMonthEnd])
            ->sum('collection_amount');

        $currentSummary = PaymentSummary::where('customer_payment_unique_id', $customer->customer_unique_id)
            ->whereYear('summary_date', $currentMonthStart->year)
            ->whereMonth('summary_date', $currentMonthStart->month)
            ->first();

        $collectedAmount = 0.00;
        $targetDisableDate = $nextCycleDate->toDateString();

        if ($crossesMonth) {
            // Cross-month bridge (e.g. Jan 25 -> Feb 3):
            // Record ONLY the pro-rata bridge on current month's PaymentSummary (monthly_rent = 0, additional_charge = bridge)
            // so Jan 31 createMonthlyBill() does NOT charge a full Jan rent, and generates clean Feb full rent on Feb 1.
            if (! $currentSummary) {
                $currentSummary = PaymentSummary::create([
                    'customer_payment_unique_id' => $customer->customer_unique_id,
                    'summary_date' => $currentMonthStart->toDateString(),
                    'monthly_rent' => 0.00,
                    'additional_charge' => $bridgeAmount,
                    'vat' => 0.00,
                    'discount' => $discount,
                    'previous_due' => $carryOverDue,
                    'advance' => $carryOverAdvance,
                ]);
            } else {
                $currentSummary->additional_charge = (float) $currentSummary->additional_charge + $bridgeAmount;
                $currentSummary->save();
            }

            $currentMonthCharge = (float) $currentSummary->monthly_rent
                + (float) $currentSummary->additional_charge
                + (float) $currentSummary->vat;
            $netBridgeTotal = max(0.00, ($currentMonthCharge + $carryOverDue) - $discount - $carryOverAdvance);

            if ($mode === self::MODE_BRIDGE_PLUS_MONTH) {
                $combinedTotal = max(0.00, ($currentMonthCharge + $monthlyRecurring + $carryOverDue) - $discount - $carryOverAdvance);

                if ($collectNow) {
                    // Collect bridge + next month's full rent now; the excess over current month's bridge
                    // automatically rolls into next month's `advance` on month-end createMonthlyBill(), covering Feb!
                    $collectedAmount = max(0.00, round($combinedTotal - $existingCurrentPaid, 2));
                    if ($collectedAmount > 0) {
                        $this->recordCollection($customer, $collectedAmount, $collectedBy, $now);
                    }
                    $totalPaid = $existingCurrentPaid + $collectedAmount;
                    $targetDisableDate = $nextCyclePlusMonth->toDateString();

                    $billing->update([
                        'paid_amount' => $totalPaid,
                        'paid_date' => $collectedAmount > 0 ? $now : $billing->paid_date,
                        'advance' => $carryOverAdvance,
                        'discount' => $discount,
                        'previous_due' => $carryOverDue,
                        'total_amount' => $netBridgeTotal,
                        'due_amount' => max(0.00, $netBridgeTotal - $totalPaid),
                        'auto_disable_date' => $targetDisableDate,
                    ]);
                } else {
                    // Unpaid bridge + next month: pre-generate next month's PaymentSummary with bridge as previous_due
                    // so month-end createMonthlyBill() sees existingPayment=true and won't double-bill next month.
                    $nextSummaryExists = PaymentSummary::where('customer_payment_unique_id', $customer->customer_unique_id)
                        ->whereYear('summary_date', $nextMonthStart->year)
                        ->whereMonth('summary_date', $nextMonthStart->month)
                        ->exists();

                    $remainingBridgeAfterPaid = ($currentMonthCharge + $carryOverDue) - $discount - $carryOverAdvance - $existingCurrentPaid;
                    $nextPrevDue = $remainingBridgeAfterPaid > 0 ? $remainingBridgeAfterPaid : 0.00;
                    $nextAdv = $remainingBridgeAfterPaid < 0 ? abs($remainingBridgeAfterPaid) : 0.00;

                    if (! $nextSummaryExists) {
                        PaymentSummary::create([
                            'customer_payment_unique_id' => $customer->customer_unique_id,
                            'summary_date' => $nextMonthStart->toDateString(),
                            'monthly_rent' => $billing->monthly_rent,
                            'additional_charge' => $billing->additional_charge,
                            'vat' => $billing->vat,
                            'discount' => 0.00,
                            'previous_due' => $nextPrevDue,
                            'advance' => $nextAdv,
                        ]);
                    }

                    $nextNetTotal = max(0.00, ($monthlyRecurring + $nextPrevDue) - $nextAdv);
                    $targetDisableDate = $nextCycleDate->toDateString();

                    $billing->update([
                        'paid_amount' => 0.00,
                        'advance' => $nextAdv,
                        'discount' => 0.00,
                        'previous_due' => $nextPrevDue,
                        'total_amount' => $nextNetTotal,
                        'due_amount' => $nextNetTotal,
                        'auto_disable_date' => $targetDisableDate,
                    ]);
                }
            } else {
                // Cross-month MODE_BRIDGE_ONLY
                if ($collectNow) {
                    $collectedAmount = max(0.00, round($netBridgeTotal - $existingCurrentPaid, 2));
                    if ($collectedAmount > 0) {
                        $this->recordCollection($customer, $collectedAmount, $collectedBy, $now);
                    }
                }

                $totalPaid = $existingCurrentPaid + $collectedAmount;
                $targetDisableDate = $nextCycleDate->toDateString();

                $billing->update([
                    'paid_amount' => $totalPaid,
                    'paid_date' => $collectedAmount > 0 ? $now : $billing->paid_date,
                    'advance' => $carryOverAdvance,
                    'discount' => $discount,
                    'previous_due' => $carryOverDue,
                    'total_amount' => $netBridgeTotal,
                    'due_amount' => max(0.00, $netBridgeTotal - $totalPaid),
                    'auto_disable_date' => $targetDisableDate,
                ]);
            }
        } else {
            // Same-month bridge (e.g. Jan 3 -> Jan 10):
            // createMonthlyBill() will NOT run before Jan 10, so current month's PaymentSummary holds BOTH
            // the gap bridge (additional_charge) AND the current month's recurring rent (monthly_rent).
            if (! $currentSummary) {
                $currentSummary = PaymentSummary::create([
                    'customer_payment_unique_id' => $customer->customer_unique_id,
                    'summary_date' => $currentMonthStart->toDateString(),
                    'monthly_rent' => $billing->monthly_rent,
                    'additional_charge' => (float) $billing->additional_charge + $bridgeAmount,
                    'vat' => $billing->vat,
                    'discount' => $discount,
                    'previous_due' => $carryOverDue,
                    'advance' => $carryOverAdvance,
                ]);
            } else {
                $currentSummary->additional_charge = (float) $currentSummary->additional_charge + $bridgeAmount;
                $currentSummary->save();
            }

            $currentMonthCharge = (float) $currentSummary->monthly_rent
                + (float) $currentSummary->additional_charge
                + (float) $currentSummary->vat;
            $netCombinedTotal = max(0.00, ($currentMonthCharge + $carryOverDue) - $discount - $carryOverAdvance);

            if ($mode === self::MODE_BRIDGE_PLUS_MONTH) {
                if ($collectNow) {
                    $collectedAmount = max(0.00, round($netCombinedTotal - $existingCurrentPaid, 2));
                    if ($collectedAmount > 0) {
                        $this->recordCollection($customer, $collectedAmount, $collectedBy, $now);
                    }
                    $targetDisableDate = $nextCyclePlusMonth->toDateString();
                } else {
                    $targetDisableDate = $nextCycleDate->toDateString();
                }
            } else {
                // Same-month MODE_BRIDGE_ONLY:
                // Customer pays only the bridge now (if collectNow), leaving full monthly_rent due by nextCycleDate (e.g. Jan 10).
                if ($collectNow && $bridgeAmount > 0) {
                    $collectedAmount = min($bridgeAmount, max(0.00, round($netCombinedTotal - $existingCurrentPaid, 2)));
                    if ($collectedAmount > 0) {
                        $this->recordCollection($customer, $collectedAmount, $collectedBy, $now);
                    }
                }
                $targetDisableDate = $nextCycleDate->toDateString();
            }

            $totalPaid = $existingCurrentPaid + $collectedAmount;
            $billing->update([
                'paid_amount' => $totalPaid,
                'paid_date' => $collectedAmount > 0 ? $now : $billing->paid_date,
                'advance' => $carryOverAdvance,
                'discount' => $discount,
                'previous_due' => $carryOverDue,
                'total_amount' => $netCombinedTotal,
                'due_amount' => max(0.00, $netCombinedTotal - $totalPaid),
                'auto_disable_date' => $targetDisableDate,
            ]);
        }

        return [
            'mode' => $mode,
            'bridge_amount' => $bridgeAmount,
            'collected_amount' => $collectedAmount,
            'auto_disable_date' => $targetDisableDate,
            'bill_generated' => true,
        ];
    }

    protected function recordCollection(CustomersInfo $customer, float $amount, ?string $collectedBy, Carbon $now): CollectionSummary
    {
        $maxInvoice = CollectionSummary::lockForUpdate()->max('invoice_no');
        $invoiceNo = $maxInvoice ? ($maxInvoice + 1) : 100001;

        return CollectionSummary::create([
            'customer_collection_unique_id' => $customer->customer_unique_id,
            'collection_date' => $now,
            'collection_amount' => $amount,
            'collected_by' => $collectedBy ?: (auth()->user()?->email ?? 'Admin'),
            'payment_status' => 'paid',
            'invoice_no' => $invoiceNo,
            'bill_month' => $now->format('F Y'),
        ]);
    }

    /**
     * Recalculate BillingInfo total_amount and due_amount using the standard billing formula.
     */
    public static function recalculateBillingTotals(BillingInfo $billing): BillingInfo
    {
        $subtotal = (float) $billing->monthly_rent
            + (float) $billing->previous_due
            + (float) $billing->additional_charge;
        $vatAmount = ((float) $billing->vat / 100) * $subtotal;
        $totalAmount = max(0.0, round($subtotal + $vatAmount - ((float) $billing->discount + (float) $billing->advance), 2));
        $dueAmount = max(0.0, round($totalAmount - (float) $billing->paid_amount, 2));

        $billing->total_amount = $totalAmount;
        $billing->due_amount = $dueAmount;
        $billing->save();

        return $billing;
    }

    /**
     * Mark a customer as 'free': automatically sets monthly_rent to 0, recalculates totals,
     * updates current month's PaymentSummary if present, and activates router connection if disabled/pending.
     */
    public static function markCustomerFree(CustomersInfo $customer): void
    {
        $customer->loadMissing(['billing', 'pppUser']);

        if ($customer->billing) {
            $customer->billing->monthly_rent = 0.00;
            self::recalculateBillingTotals($customer->billing);

            $currentMonthStart = Carbon::now()->startOfMonth();
            PaymentSummary::where('customer_payment_unique_id', $customer->customer_unique_id)
                ->whereYear('summary_date', $currentMonthStart->year)
                ->whereMonth('summary_date', $currentMonthStart->month)
                ->update(['monthly_rent' => 0.00]);
        }

        if ($customer->ppp_user_id && $customer->pppUser) {
            if (! empty($customer->pppUser->router_name) && $customer->pppUser->status !== 'active') {
                app(MikrotikController::class)->enableCustomerConnection(
                    $customer->customer_unique_id,
                    $customer->pppUser
                );
            }
            PPPSecrets::where('id', $customer->ppp_user_id)->update(['status' => 'active']);
        }

        $customer->status = 'free';
        $customer->disable_count = 0;
        $customer->save();
    }

    /**
     * When a 'free' customer is given a positive monthly_rent, automatically convert them to 'active',
     * sync current month's PaymentSummary so month-end reconciliation stays accurate, and ensure router is active.
     */
    public static function activateFreeCustomerIfBilled(CustomersInfo $customer, BillingInfo $billing): bool
    {
        if ($customer->status !== 'free' || (float) $billing->monthly_rent <= 0) {
            return false;
        }

        $customer->loadMissing('pppUser');
        $currentMonthStart = Carbon::now()->startOfMonth();

        $summary = PaymentSummary::where('customer_payment_unique_id', $customer->customer_unique_id)
            ->whereYear('summary_date', $currentMonthStart->year)
            ->whereMonth('summary_date', $currentMonthStart->month)
            ->first();

        if ($summary) {
            $summary->update([
                'monthly_rent' => $billing->monthly_rent,
                'additional_charge' => $billing->additional_charge,
                'vat' => $billing->vat,
                'discount' => $billing->discount,
                'previous_due' => $billing->previous_due,
                'advance' => $billing->advance,
            ]);
        } else {
            PaymentSummary::create([
                'customer_payment_unique_id' => $customer->customer_unique_id,
                'summary_date' => $currentMonthStart->toDateString(),
                'monthly_rent' => $billing->monthly_rent,
                'additional_charge' => $billing->additional_charge,
                'vat' => $billing->vat,
                'discount' => $billing->discount,
                'previous_due' => $billing->previous_due,
                'advance' => $billing->advance,
            ]);
        }

        if ($customer->ppp_user_id && $customer->pppUser) {
            if (! empty($customer->pppUser->router_name) && $customer->pppUser->status !== 'active') {
                app(MikrotikController::class)->enableCustomerConnection(
                    $customer->customer_unique_id,
                    $customer->pppUser
                );
            }
            PPPSecrets::where('id', $customer->ppp_user_id)->update(['status' => 'active']);
        }

        $customer->status = 'active';
        $customer->disable_count = 0;
        $customer->save();

        return true;
    }
}
