<?php

namespace App\Livewire;

use App\Http\Controllers\MikrotikController;
use App\Http\Controllers\ScheduledTasksController;
use App\Models\BillingInfo;
use App\Models\CustomersInfo;
use App\Models\PaymentSummary;
use App\Models\PPPSecrets;
use App\Models\Reseller;
use App\Models\RouterList;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Livewire\Attributes\On;
use Livewire\Component;
use Yajra\DataTables\Facades\DataTables;

class CustomerList extends Component
{
    public $editingCustomerId = null;

    public $editingBillId = null;

    public $routers = [];

    public $selectedRouter = '';

    public $monthly_rent = 0;

    public $additional_charge = 0;

    public $discount = 0;

    public $advance = 0;

    public $vat = 0;

    public $previous_due = 0;

    public $bill_paid_amount = 0;

    public $auto_disable = false;

    public $sub_total_amount = 0;

    public $total_amount = 0;

    public $bill_due_amount = 0;

    public $bill_customer_name;

    public $bill_customer_unique_id;

    public $bill_username;

    public $bill_auto_disable_date;

    public function render()
    {
        if (! hasAccess(['Super Admin'], ['all-customer'])) {
            abort(403, 'Unauthorized action.');
        }

        $this->routers = RouterList::select('id', 'router_name')->orderBy('router_name')->get();
        $resellers = Reseller::select('id', 'user_id', 'company')->with('user:id,name')->get();

        return view('livewire.customer-list', compact('resellers'))->layout('layouts.app');
    }

    public function getData(Request $request)
    {
        if (! hasAccess(['Super Admin'], ['all-customer'])) {
            abort(403, 'Unauthorized action.');
        }

        $statusFilter = ['pending', 'disable', 'free', 'inactive', 'deleted'];

        $baseQuery = CustomersInfo::query()
            ->leftJoin('p_p_p_secrets', 'p_p_p_secrets.id', '=', 'customers_infos.ppp_user_id')
            ->leftJoin('billing_infos', 'billing_infos.customer_bill_unique_id', '=', 'customers_infos.customer_unique_id')
            ->leftJoin('package_lists', 'package_lists.id', '=', 'customers_infos.package_id')
            ->leftJoin('resellers', 'resellers.id', '=', 'customers_infos.reseller_id');

        // Router Filter
        $routerName = trim((string) $request->input('router_name', ''));
        if ($routerName !== '') {
            $baseQuery->where('p_p_p_secrets.router_name', $routerName);
        }

        // Filter logic
        $filter = (string) $request->input('filter', 'all_active');
        switch ($filter) {
            case 'all':
                break;

            case 'all_active':
                $baseQuery->whereNotIn('customers_infos.status', $statusFilter);
                break;

            case 'without_collection':
                $baseQuery->whereNotIn('customers_infos.status', $statusFilter)
                    ->where('billing_infos.paid_amount', 0);
                break;

            case 'collection':
                $baseQuery->whereNotIn('customers_infos.status', $statusFilter)
                    ->where('billing_infos.paid_amount', '>', 0);
                break;

            case 'reseller':
                if ($request->filled('reseller_id')) {
                    $baseQuery->where('customers_infos.reseller_id', $request->input('reseller_id'));
                } else {
                    $baseQuery->whereNotNull('customers_infos.reseller_id');
                }
                break;

            case 'pending':
            case 'disable':
            case 'free':
            case 'inactive':
                $baseQuery->where('customers_infos.status', $filter);
                break;

            default:
                $baseQuery->whereNotIn('customers_infos.status', $statusFilter);
        }

        $applySearch = function ($query, string $search): void {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($like) {
                $q->where('customers_infos.customer_name', 'like', $like)
                    ->orWhere('customers_infos.customer_unique_id', 'like', $like)
                    ->orWhere('customers_infos.mobile', 'like', $like)
                    ->orWhere('customers_infos.alternative_mobile', 'like', $like)
                    ->orWhere('customers_infos.email', 'like', $like)
                    ->orWhere('customers_infos.contact_person', 'like', $like)
                    ->orWhere('customers_infos.address', 'like', $like)
                    ->orWhere('p_p_p_secrets.username', 'like', $like)
                    ->orWhere('p_p_p_secrets.router_name', 'like', $like)
                    ->orWhere('package_lists.package', 'like', $like)
                    ->orWhere('resellers.company', 'like', $like)
                    ->orWhereExists(function ($aq) use ($like) {
                        $aq->select(\DB::raw(1))
                            ->from('customers_addresses')
                            ->whereColumn('customers_addresses.customer_address_unique_id', 'customers_infos.customer_unique_id')
                            ->where(function ($inner) use ($like) {
                                $inner->where('customers_addresses.input_type_text', 'like', $like)
                                    ->orWhere('customers_addresses.input_type_dropdown', 'like', $like)
                                    ->orWhere('customers_addresses.input_type_textarea', 'like', $like);
                            });
                    });
            });
        };

        $searchValue = trim((string) $request->input('search.value', ''));

        // Compute grand totals across all matching filtered rows in a single fast SQL aggregate query
        $totalsQuery = clone $baseQuery;
        if ($searchValue !== '') {
            $applySearch($totalsQuery, $searchValue);
        }

        $totalsRow = $totalsQuery->selectRaw('
            COALESCE(SUM(billing_infos.monthly_rent), 0) as rent,
            COALESCE(SUM(billing_infos.previous_due), 0) as prev_due,
            COALESCE(SUM(billing_infos.additional_charge), 0) as add_charge,
            COALESCE(SUM(billing_infos.vat), 0) as vat,
            COALESCE(SUM(billing_infos.discount), 0) as disc,
            COALESCE(SUM(billing_infos.advance), 0) as adv,
            COALESCE(SUM(billing_infos.total_amount), 0) as bill,
            COALESCE(SUM(billing_infos.paid_amount), 0) as paid,
            COALESCE(SUM(billing_infos.due_amount), 0) as due
        ')->first();

        $grandTotals = [
            'rent' => (float) ($totalsRow->rent ?? 0),
            'prev_due' => (float) ($totalsRow->prev_due ?? 0),
            'add_charge' => (float) ($totalsRow->add_charge ?? 0),
            'vat' => (float) ($totalsRow->vat ?? 0),
            'disc' => (float) ($totalsRow->disc ?? 0),
            'adv' => (float) ($totalsRow->adv ?? 0),
            'bill' => (float) ($totalsRow->bill ?? 0),
            'paid' => (float) ($totalsRow->paid ?? 0),
            'due' => (float) ($totalsRow->due ?? 0),
        ];

        $data = (clone $baseQuery)
            ->with([
                'customerAddress:id,customer_address_unique_id,input_type_text,input_type_dropdown,input_type_textarea',
                'reseller.user:id,name',
            ])
            ->select([
                'customers_infos.id',
                'customers_infos.customer_unique_id',
                'customers_infos.customer_name',
                'customers_infos.contact_person',
                'customers_infos.mobile',
                'customers_infos.email',
                'customers_infos.address',
                'customers_infos.photo_url',
                'customers_infos.disable_count',
                'customers_infos.ppp_user_id',
                'customers_infos.package_id',
                'customers_infos.status',
                'customers_infos.reseller_id',
                'p_p_p_secrets.username as ppp_username',
                'p_p_p_secrets.router_name as ppp_router_name',
                'package_lists.package as package_name_val',
                'package_lists.price as package_price_val',
                'resellers.company as reseller_company',
                'billing_infos.monthly_rent as bill_monthly_rent',
                'billing_infos.previous_due as bill_previous_due',
                'billing_infos.additional_charge as bill_additional_charge',
                'billing_infos.vat as bill_vat',
                'billing_infos.discount as bill_discount',
                'billing_infos.advance as bill_advance',
                'billing_infos.total_amount as bill_total_amount',
                'billing_infos.paid_amount as bill_paid_amount',
                'billing_infos.due_amount as bill_due_amount',
                'billing_infos.auto_disable as bill_auto_disable',
                'billing_infos.auto_disable_date as bill_auto_disable_date',
                'billing_infos.auto_disable_month as bill_auto_disable_month',
            ]);

        // Precompute permissions once instead of checking roles/permissions on every single row
        $canEdit = hasAccess(['Super Admin'], ['edit-customer']);
        $canEnable = hasAccess(['Super Admin'], ['enable-pending-customer']);
        $canDelete = hasAccess(['Super Admin'], ['delete-customer']);
        $canUpdateBill = hasAccess(['Super Admin'], ['update-bill']);
        $canPush = hasAccess(['Super Admin'], ['push-customers']);

        return DataTables::eloquent($data)
            ->filter(function ($query) use ($searchValue, $applySearch) {
                if ($searchValue !== '') {
                    $applySearch($query, $searchValue);
                }
            }, false)
            ->orderColumn('customer_name', 'customers_infos.customer_name $1')
            ->orderColumn('customers_address', 'customers_infos.address $1')
            ->orderColumn('billing.monthly_rent', 'billing_infos.monthly_rent $1')
            ->orderColumn('ppp_user.username', 'p_p_p_secrets.username $1')
            ->orderColumn('billing.total_amount', 'billing_infos.total_amount $1')
            ->orderColumn('disable_details', 'billing_infos.auto_disable_date $1')
            ->addIndexColumn()
            ->addColumn('customer_identity', function ($row) {
                $resellerLabel = $row->reseller_company ?: ($row->reseller?->user?->name ?? '');
                $resellerBadge = ($row->reseller_id && $resellerLabel !== '')
                    ? ' <span class="badge ms-1" style="background-color: rgba(111, 66, 193, 0.1); color: rgb(111, 66, 193); border: 1px solid rgba(111, 66, 193, 0.25); font-size: 0.75rem;"><i class="bi bi-person-badge me-1"></i>'.e($resellerLabel).'</span>'
                    : '';

                // Round avatar: photo if exists, else coloured initials
                $initials = e(mb_strtoupper(mb_substr($row->customer_name ?? '', 0, 1, 'UTF-8'), 'UTF-8'));
                $colors = ['#4f46e5', '#0ea5e9', '#16a34a', '#ea580c', '#dc2626', '#7c3aed', '#0891b2', '#ca8a04'];
                $bgColor = $colors[abs(crc32((string) $row->customer_unique_id)) % count($colors)];

                if (! empty($row->photo_url)) {
                    $photoSrc = file_exists(public_path($row->photo_url))
                        ? asset($row->photo_url)
                        : asset('storage/'.ltrim($row->photo_url, '/'));
                    $avatar = '<img src="'.e($photoSrc).'" '
                        .'alt="'.e($row->customer_name).'" '
                        .'class="avatar customer-avatar rounded-circle flex-shrink-0">';
                } else {
                    $avatar = '<div class="avatar customer-avatar rounded-circle flex-shrink-0 d-inline-flex align-items-center justify-content-center fw-bold text-white" style="background:'.$bgColor.';">'
                        .$initials.'</div>';
                }

                $emailVal = $row->email ?? '';

                return '<div class="d-flex align-items-center gap-2">'.
                    $avatar.
                    '<div class="min-w-0">'.
                    '<div class="fw-bold text-dark">'.e($row->customer_name).
                    (! empty($row->contact_person) && $row->contact_person != '-' ? '<small class="text-muted"> ('.e($row->contact_person).')</small>' : '').
                    $resellerBadge.
                    '</div>'.

                    '<div class="small">
                        <span class="badge bg-secondary bg-opacity-10 text-secondary pe-2">'.e($row->customer_unique_id).'</span> '.

                        (! empty($row->mobile)
                            ? '<span class="text-muted"><i class="bi bi-telephone text-success"></i> '.e($row->mobile).'</span> '
                            : '').

                        (! empty($emailVal)
                            ? '<span class="text-muted"><i class="bi bi-envelope text-success"></i> '.e($emailVal).'</span>'
                            : '').

                    '</div>'.
                    '</div></div>';
            })
            ->addColumn('customers_address', function ($row) {
                $formattedAddresses = [];
                foreach ($row->customerAddress as $address) {
                    $parts = array_filter([$address->input_type_text, $address->input_type_dropdown, $address->input_type_textarea]);
                    if (! empty($parts)) {
                        $formattedAddresses[] = e(implode(', ', $parts));
                    }
                }

                if (! empty($formattedAddresses)) {
                    return implode(', ', $formattedAddresses);
                }

                return e((string) ($row->address ?? ''));
            })
            ->addColumn('billing_breakdown', function ($row) {
                $rent = number_format((float) ($row->bill_monthly_rent ?? 0), 2);
                $p_due = number_format((float) ($row->bill_previous_due ?? 0), 2);
                $a_charge = number_format((float) ($row->bill_additional_charge ?? 0), 2);
                $vat = e((string) ($row->bill_vat ?? 0));
                $disc = number_format((float) ($row->bill_discount ?? 0), 2);
                $adv = number_format((float) ($row->bill_advance ?? 0), 2);

                return '<div class="small text-muted" style="font-size: 0.7rem; line-height: 1.4;">'.
                       '<div><i class="bi bi-calendar3 me-1"></i>Rent: <span class="text-dark fw-bold">'.$rent.',</span></div>'.
                       '<div><i class="bi bi-exclamation-triangle me-1"></i>P.Due: <span class="text-dark fw-bold">'.$p_due.',</span></div>'.
                       '<div><i class="bi bi-plus-circle me-1"></i>Add: <span class="text-dark fw-bold">'.$a_charge.'</span> | <i class="bi bi-percent me-1"></i>Vat: <span class="text-dark fw-bold">'.$vat.',</span></div>'.
                       '<div><i class="bi bi-tag me-1"></i>Disc: <span class="text-danger fw-bold">'.$disc.'</span> | <i class="bi bi-wallet-fill me-1"></i>Adv: <span class="text-success fw-bold">'.$adv.'</span></div>'.
                       '</div>';
            })
            ->addColumn('connection_details', function ($row) {
                return '<div class="mb-1 fw-bold text-dark"><i class="bi bi-person-fill"></i> '.e($row->ppp_username ?: 'N/A').'<span class="badge bg-info bg-opacity-10 text-dark border border-info border-opacity-25 ms-1"><i class="bi bi-router-fill me-1"></i>'.e($row->ppp_router_name ?: 'N/A').'</span></div><div class="badge bg-success bg-opacity-10 text-dark border border-info border-opacity-25"><i class="bi bi-package me-1"></i>'.e($row->package_name_val ?: 'N/A').'</span><span class="text-white px-1 py-0 fw-bold"><i class="bi bi-cash me-1"></i>'.e($row->package_price_val ?? 'N/A').'</span></div>';
            })
            ->addColumn('billing_summary', function ($row) {
                $bill = number_format((float) ($row->bill_total_amount ?? 0), 2);
                $paid = number_format((float) ($row->bill_paid_amount ?? 0), 2);
                $due = number_format((float) ($row->bill_due_amount ?? 0), 2);

                return '<div class="billing-card small">'.
                       '<div class="d-flex justify-content-between"><span>Bill:</span> <span class="fw-bold text-primary">'.$bill.'</span></div>'.
                       '<div class="d-flex justify-content-between"><span>Paid:</span> <span class="fw-bold text-success">'.$paid.'</span></div>'.
                       '<hr class="my-1">'.
                       '<div class="d-flex justify-content-between"><span>Due:</span> <span class="fw-bold text-danger">'.$due.'</span></div>'.
                       '</div>';
            })
            ->addColumn('disable_details', function ($row) {
                $isAuto = (int) ($row->bill_auto_disable ?? 0) === 1;
                $statusClass = $isAuto ? 'bg-danger text-white' : 'bg-light text-muted';
                $disableDate = $row->bill_auto_disable_date ? Carbon::parse($row->bill_auto_disable_date)->format('d-M-Y') : 'N/A';

                return '<div class="small fw-bold mb-1">Count: '.(int) ($row->disable_count ?? 0).'</div>'.
                       '<span class="badge badge-soft '.$statusClass.' mb-1">Auto: '.($isAuto ? 'Yes' : 'No').'</span>'.
                       '<div class="text-primary fw-bold" style="font-size: 0.75rem"><i class="bi bi-calendar-x me-1"></i>'.$disableDate.'</div>'.
                       '<div class="text-muted" style="font-size: 0.7rem">Ext: '.(int) ($row->bill_auto_disable_month ?? 0).' Mon</div>';
            })
            ->addColumn('action', function ($row) use ($canEdit, $canEnable, $canDelete, $canUpdateBill, $canPush) {
                $encryptedId = encrypt($row->customer_unique_id);
                $btns = '<div class="action-btns d-flex justify-content-center">';

                if ($row->status === 'pending' || $row->status === 'disable') {
                    if ($canEdit) {
                        $btns .= '<button onclick="Livewire.dispatch(\'open-edit-customer\', { id: \''.$encryptedId.'\' })" class="edit btn btn-primary"><i class="bi bi-pencil-square"></i></button>';
                    }
                    if ($canEnable) {
                        $btns .= '<button onclick="confirmEnableCustomer(\''.$encryptedId.'\')" class="btn btn-success"><i class="bi bi-power"></i></button>';
                    }
                    if ($canDelete) {
                        $btns .= '<button onclick="confirmDeleteCustomer(\''.$encryptedId.'\')" class="btn btn-danger"><i class="bi bi-trash"></i></button>';
                    }
                } elseif ($row->status === 'inactive') {
                    if ($canEdit) {
                        $btns .= '<button onclick="Livewire.dispatch(\'open-edit-customer\', { id: \''.$encryptedId.'\' })" class="edit btn btn-primary"><i class="bi bi-pencil-square"></i></button>';
                    }
                    if ($canDelete) {
                        $btns .= '<button onclick="confirmDeleteCustomer(\''.$encryptedId.'\')" class="btn btn-danger"><i class="bi bi-trash"></i></button>';
                    }
                } else {
                    if ($canEdit) {
                        $btns .= '<button onclick="Livewire.dispatch(\'open-edit-customer\', { id: \''.$encryptedId.'\' })" class="edit btn btn-primary"><i class="bi bi-pencil-square"></i></button>';
                    }
                    if ($canUpdateBill) {
                        $btns .= '<button onclick="Livewire.dispatch(\'open-bill-modal\', { id: \''.$encryptedId.'\' })" class="bill btn btn-info"><i class="bi bi-journal-arrow-up"></i></button>';
                    }
                }

                if (! empty($row->ppp_router_name) && $canPush) {
                    $btns .= '<button onclick="confirmPushCustomer(\''.$encryptedId.'\')" class="btn btn-warning text-white ms-1" title="Push to MikroTik"><i class="bi bi-cloud-arrow-up"></i></button>';
                }

                return $btns.'</div>';
            })
            ->editColumn('ppp_username', fn ($row) => (string) ($row->ppp_username ?? ''))
            ->editColumn('ppp_router_name', fn ($row) => (string) ($row->ppp_router_name ?? ''))
            ->editColumn('bill_monthly_rent', fn ($row) => (float) ($row->bill_monthly_rent ?? 0))
            ->editColumn('bill_previous_due', fn ($row) => (float) ($row->bill_previous_due ?? 0))
            ->editColumn('bill_additional_charge', fn ($row) => (float) ($row->bill_additional_charge ?? 0))
            ->editColumn('bill_vat', fn ($row) => (float) ($row->bill_vat ?? 0))
            ->editColumn('bill_discount', fn ($row) => (float) ($row->bill_discount ?? 0))
            ->editColumn('bill_advance', fn ($row) => (float) ($row->bill_advance ?? 0))
            ->editColumn('bill_total_amount', fn ($row) => (float) ($row->bill_total_amount ?? 0))
            ->editColumn('bill_paid_amount', fn ($row) => (float) ($row->bill_paid_amount ?? 0))
            ->editColumn('bill_due_amount', fn ($row) => (float) ($row->bill_due_amount ?? 0))
            ->only([
                'DT_RowIndex',
                'customer_identity',
                'customers_address',
                'billing_breakdown',
                'connection_details',
                'billing_summary',
                'disable_details',
                'action',
                'customer_unique_id',
                'customer_name',
                'mobile',
                'ppp_username',
                'ppp_router_name',
                'bill_monthly_rent',
                'bill_previous_due',
                'bill_additional_charge',
                'bill_vat',
                'bill_discount',
                'bill_advance',
                'bill_total_amount',
                'bill_paid_amount',
                'bill_due_amount',
            ])
            ->rawColumns(['customer_identity', 'customers_address', 'billing_breakdown', 'connection_details', 'billing_summary', 'action', 'disable_details'])
            ->with('grand_totals', $grandTotals)
            ->make(true);
    }

    public function show(string $id)
    {
        $unique_id = decrypt($id);
        $data = CustomersInfo::where('customer_unique_id', $unique_id)
            ->join('billing_infos', 'customers_infos.customer_unique_id', '=', 'billing_infos.customer_bill_unique_id')
            ->leftJoin('p_p_p_secrets', 'p_p_p_secrets.id', '=', 'customers_infos.ppp_user_id')
            ->select('customers_infos.customer_unique_id', 'customers_infos.customer_name', 'billing_infos.*', 'p_p_p_secrets.username as username')
            ->first();

        return response()->json($data);
    }

    public function edit(string $id)
    {
        return view('edit-customer', [
            'customerId' => $id,
        ]);
    }

    #[On('enable-customer')]
    public function enableCustomer($id): void
    {
        // For array wrappers
        $id = is_array($id) ? $id['id'] ?? $id : $id;

        if (! hasAccess(['Super Admin'], ['enable-pending-customer'])) {
            flash()->addError('Unauthorized action.');
            $this->dispatch('customer-action-done');

            return;
        }

        $unique_id = decrypt($id);
        $bill = BillingInfo::where('customer_bill_unique_id', $unique_id)->first();

        if (! $bill) {
            flash()->addError('Billing Information not found.');
            $this->dispatch('customer-action-done');

            return;
        }

        try {
            \DB::beginTransaction();

            // Generate bill if not already generated, and reset BillingInfo only when newly generated
            $billGenerated = ScheduledTasksController::generateBillForActivation($unique_id);
            if ($billGenerated) {
                $bill->refresh();
                flash()->addInfo('Customer bill generated successfully.');
            }

            $customer = CustomersInfo::where('customer_unique_id', $unique_id)->with('pppUser')->first();

            if (! $customer) {
                \DB::rollBack();
                flash()->addError('Customer not found.');
                $this->dispatch('customer-action-done');

                return;
            }

            $customer->status = 'active';
            $customer->save();

            if ($bill->auto_disable_date) {
                $autoDisableDate = Carbon::parse($bill->auto_disable_date)->startOfDay();
                $autoDisableMonth = $bill->auto_disable_month;
                $disableDate = $autoDisableDate->copy()->addMonths($autoDisableMonth);

                if ($disableDate->lte(today())) {
                    while ($disableDate->lte(today())) {
                        $disableDate->addMonth();
                    }
                    $bill->auto_disable_date = $disableDate->copy()->subMonths($autoDisableMonth)->toDateString();
                    $bill->save();
                }
            }

            if ($customer->pppUser) {
                PPPSecrets::where('id', $customer->ppp_user_id)->update(['status' => 'active']);

                if (! empty($customer->pppUser->router_name)) {
                    app(MikrotikController::class)->enablePPPSecret(
                        $unique_id,
                        $customer->pppUser->router_name,
                        $customer->pppUser->username
                    );

                    app(MikrotikController::class)->updatePPPSecret(
                        $customer->pppUser->router_name,
                        $customer->pppUser->username,
                        'profile',
                        $customer->pppUser->profile
                    );

                    // Remove active PPP session via pooled/cached controller (auto-invalidates cache)
                    try {
                        app(MikrotikController::class)->singleWrite(
                            $customer->pppUser->router_name,
                            '/ppp active remove [find name="'.$customer->pppUser->username.'"]'
                        );
                    } catch (\Exception $e) {
                        // Active session may not exist — not a critical error
                        \Log::debug('enableCustomer: active session removal skipped: '.$e->getMessage());
                    }
                }
            }

            \DB::commit();
            flash()->addSuccess($customer->pppUser ? 'Customer enabled successfully and PPP secret activated.' : 'Customer enabled successfully.');
        } catch (\Exception $e) {
            \DB::rollBack();
            \Log::error('Failed to enable customer '.$unique_id.': '.$e->getMessage());
            flash()->addError('Failed to enable customer on router: '.$e->getMessage());
        }

        $this->dispatch('customer-action-done');
    }

    public function updated($propertyName)
    {
        if (in_array($propertyName, ['monthly_rent', 'additional_charge', 'discount', 'advance', 'vat', 'previous_due'])) {
            $this->calculateBill();
        }
    }

    public function calculateBill()
    {
        $monthlyRent = (float) ($this->monthly_rent ?: 0);
        $previousDue = (float) ($this->previous_due ?: 0);
        $additionalCharge = (float) ($this->additional_charge ?: 0);
        $discount = (float) ($this->discount ?: 0);
        $advance = (float) ($this->advance ?: 0);
        $vat = (float) ($this->vat ?: 0);
        $paid = (float) ($this->bill_paid_amount ?: 0);

        $subtotal = $monthlyRent + $previousDue + $additionalCharge;
        $vatAmount = ($vat / 100) * $subtotal;
        $this->sub_total_amount = round($subtotal + $vatAmount, 2);
        $this->total_amount = round($this->sub_total_amount - ($discount + $advance), 2);
        $this->bill_due_amount = round($this->total_amount - $paid, 2);
    }

    #[On('open-bill-modal')]
    public function openBillModal($id)
    {
        $id = is_array($id) ? $id['id'] ?? $id : $id;
        $this->editingBillId = $id;

        $unique_id = decrypt($id);
        $customer = CustomersInfo::where('customer_unique_id', $unique_id)
            ->with(['billing', 'pppUser'])
            ->first();

        if ($customer) {
            $this->bill_customer_name = $customer->customer_name;
            $this->bill_customer_unique_id = $customer->customer_unique_id;
            $this->bill_username = $customer->pppUser?->username ?? '';
            $this->bill_auto_disable_date = $customer->billing?->auto_disable_date ?? '';

            $this->monthly_rent = $customer->billing?->monthly_rent ?? 0;
            $this->additional_charge = $customer->billing?->additional_charge ?? 0;
            $this->discount = $customer->billing?->discount ?? 0;
            $this->advance = $customer->billing?->advance ?? 0;
            $this->vat = $customer->billing?->vat ?? 0;
            $this->previous_due = $customer->billing?->previous_due ?? 0;
            $this->bill_paid_amount = $customer->billing?->paid_amount ?? 0;
            $this->auto_disable = (bool) ($customer->billing?->auto_disable == 1);

            $this->calculateBill();
        }
    }

    public function updateBill()
    {
        if (! hasAccess(['Super Admin'], ['update-bill'])) {
            flash()->addError('Unauthorized action.');

            return;
        }

        try {
            BillingInfo::where('customer_bill_unique_id', decrypt($this->editingBillId))->update([
                'monthly_rent' => $this->monthly_rent ?: 0,
                'additional_charge' => $this->additional_charge ?: 0,
                'discount' => $this->discount ?: 0,
                'advance' => $this->advance ?: 0,
                'vat' => $this->vat ?: 0,
                'total_amount' => $this->total_amount ?: 0,
                'due_amount' => $this->bill_due_amount ?: 0,
                'auto_disable' => $this->auto_disable ? 1 : 0,
            ]);

            flash()->success('Billing information updated successfully.');
            $this->closeBillModal();
        } catch (\Exception $e) {
            flash()->addError($e->getMessage());
        }
    }

    public function closeBillModal()
    {
        $this->editingBillId = null;
        $this->dispatch('customer-action-done');
    }

    #[On('delete-customer')]
    public function deleteCustomer($id): void
    {
        $id = is_array($id) ? $id['id'] ?? $id : $id;

        if (! hasAccess(['Super Admin'], ['delete-customer'])) {
            flash()->addError('Unauthorized action.');
            $this->dispatch('customer-action-done');

            return;
        }
        try {
            $decryptedId = decrypt($id);
            $customerDelete = CustomersInfo::where('customer_unique_id', $decryptedId)->with('pppUser')->first();

            if (! $customerDelete) {
                flash()->addError('Customer not found.');
                $this->dispatch('customer-action-done');

                return;
            }

            try {
                \DB::beginTransaction();

                $pppUser = $customerDelete->pppUser;
                if ($pppUser) {
                    if (! empty($pppUser->router_name)) {
                        app(MikrotikController::class)->removePPPSecret(
                            $decryptedId,
                            $pppUser->router_name,
                            $pppUser->username
                        );
                    }
                    $pppUser->delete();
                }

                $customerDelete->delete();

                \DB::commit();
                flash()->addSuccess('Customer deleted successfully.');
            } catch (\Exception $e) {
                \DB::rollBack();
                \Log::error('Failed to delete customer '.$decryptedId.': '.$e->getMessage());
                flash()->addError('Failed to delete customer on router: '.$e->getMessage());
            }
        } catch (\Exception $e) {
            flash()->addError($e->getMessage());
        }

        $this->dispatch('customer-action-done');
    }

    #[On('open-edit-customer')]
    public function openEditCustomerModal($id)
    {
        $this->editingCustomerId = is_array($id) ? $id['id'] ?? $id : $id;
    }

    public function closeEditCustomerModal()
    {
        $this->editingCustomerId = null;
        $this->dispatch('customer-action-done');
    }

    #[On('push-customer')]
    public function pushCustomer($id): void
    {
        $id = is_array($id) ? $id['id'] ?? $id : $id;

        if (! hasAccess(['Super Admin'], ['edit-customer'])) {
            flash()->addError('Unauthorized action.');
            $this->dispatch('customer-action-done');

            return;
        }

        try {
            $unique_id = decrypt($id);
            $customer = CustomersInfo::where('customer_unique_id', $unique_id)->with('pppUser')->first();

            if (! $customer) {
                flash()->addError('Customer not found.');
                $this->dispatch('customer-action-done');

                return;
            }

            if (! $customer->pppUser) {
                flash()->addError('Customer does not have PPP/Mikrotik User details.');
                $this->dispatch('customer-action-done');

                return;
            }

            $this->syncCustomer($customer);

            flash()->addSuccess("Customer successfully pushed to MikroTik router.");
        } catch (\Exception $e) {
            \Log::error("Failed to push customer: " . $e->getMessage());
            flash()->addError("Failed to push to router: " . $e->getMessage());
        }

        $this->dispatch('customer-action-done');
    }

    #[On('push-all-customers')]
    public function pushAllCustomers(): void
    {
        if (! hasAccess(['Super Admin'], ['edit-customer'])) {
            flash()->addError('Unauthorized action.');
            $this->dispatch('customer-action-done');
            return;
        }

        try {
            $customers = CustomersInfo::whereHas('pppUser', function ($q) {
                $q->whereNotNull('router_name')->where('router_name', '!=', '');
            })->with('pppUser')->get();

            if ($customers->isEmpty()) {
                flash()->addError('No customers with router configuration found.');
                $this->dispatch('customer-action-done');
                return;
            }

            $success = 0; $failed = 0;
            foreach ($customers as $customer) {
                try {
                    $this->syncCustomer($customer);
                    $success++;
                } catch (\Exception $e) {
                    \Log::error("Failed bulk push for customer {$customer->customer_unique_id}: " . $e->getMessage());
                    $failed++;
                }
            }

            if ($failed > 0) {
                flash()->addWarning("Push completed with some issues. Success: {$success}, Failed: {$failed}");
            } else {
                flash()->addSuccess("Successfully pushed/synchronized {$success} customers to MikroTik.");
            }

        } catch (\Exception $e) {
            \Log::error("Failed bulk push to routers: " . $e->getMessage());
            flash()->addError("Failed to push all customers: " . $e->getMessage());
        }

        $this->dispatch('customer-action-done');
    }

    private function syncCustomer(CustomersInfo $customer): void
    {
        $user = $customer->pppUser;
        if (!$user || empty($user->router_name)) return;

        $mtCtrl = app(MikrotikController::class);
        $router = $user->router_name;
        $name = $user->username;
        $qName = $mtCtrl->mtQuote($name);
        $ip = $user->ppp_remote_ip ?: $user->ip_address;
        $comment = $user->comment ?: '';

        if ($user->service === 'pppoe') {
            // Check if secret exists on router
            $check = $mtCtrl->singleRead($router, '/ppp/secret/print', "ppp secret print without-paging terse where name=$qName", ['name' => $name], false);
            $exists = is_array($check) && count($check) > 0;

            $qPass = $mtCtrl->mtQuote($user->password);
            $qProf = $mtCtrl->mtQuote($user->profile);
            $qComment = $mtCtrl->mtQuote($comment);
            $qCaller = $mtCtrl->mtQuote($user->caller_id ?? '');
            $ipPart = !empty($ip) ? ' remote-address='.$mtCtrl->mtQuote($ip) : '';

            if (!$exists) {
                $cmd = "/ppp secret add name=$qName password=$qPass service=\"pppoe\" profile=$qProf comment=$qComment caller-id=$qCaller{$ipPart} disabled=yes";
            } else {
                $cmd = "/ppp secret set [find name=$qName] password=$qPass profile=$qProf comment=$qComment caller-id=$qCaller{$ipPart}";
            }
            $mtCtrl->singleWrite($router, $cmd);

            // Restore status
            if ($customer->status === 'active') {
                $mtCtrl->enablePPPSecret($customer->customer_unique_id, $router, $name);
            } elseif ($customer->status === 'disable') {
                $mtCtrl->disablePPPSecret($customer->customer_unique_id, $router, $name);
            } else {
                $mtCtrl->singleWrite($router, "/ppp secret set [find name=$qName] disabled=yes");
            }
        } elseif ($user->service === 'static') {
            // Check if simple queue exists on router
            $check = $mtCtrl->singleRead($router, '/queue/simple/print', "queue simple print without-paging terse where name=$qName", ['name' => $name], false);
            $exists = is_array($check) && count($check) > 0;

            $qLimit = $mtCtrl->mtQuote($user->bandwidth ?: '10M/10M');
            $qTarget = $mtCtrl->mtQuote((string) $ip);
            $qComment = $mtCtrl->mtQuote($comment);

            if (!$exists) {
                $cmd = "/queue simple add name=$qName target=$qTarget max-limit=$qLimit comment=$qComment disabled=yes";
            } else {
                $cmd = "/queue simple set [find name=$qName] target=$qTarget max-limit=$qLimit comment=$qComment";
            }
            $mtCtrl->singleWrite($router, $cmd);

            // Restore status
            $mtCtrl->toggleSimpleQueue($router, $name, $customer->status === 'active');
        }
    }
}
