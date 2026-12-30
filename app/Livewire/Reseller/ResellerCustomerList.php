<?php

namespace App\Livewire\Reseller;

use App\Http\Controllers\MikrotikController;
use App\Livewire\Concerns\HandlesEnableCustomerModal;
use App\Models\CustomersInfo;
use App\Models\RouterList;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Livewire\Attributes\On;
use Livewire\Component;
use Yajra\DataTables\Facades\DataTables;

class ResellerCustomerList extends Component
{
    use HandlesEnableCustomerModal;

    public $editingCustomerId = null;

    public $routers = [];

    public function render()
    {
        $reseller = auth()->user()->reseller;
        if (! $reseller) {
            abort(403);
        }

        $this->routers = RouterList::select('id', 'router_name')->orderBy('router_name')->get();

        return view('livewire.reseller.customer-list')->layout('layouts.app');
    }

    public function getData(Request $request)
    {
        $reseller = auth()->user()->reseller;
        if (! $reseller) {
            abort(403, 'Unauthorized action.');
        }

        $statusFilter = ['pending', 'disable', 'free', 'inactive', 'deleted'];

        $baseQuery = CustomersInfo::query()
            ->where('customers_infos.reseller_id', $reseller->id)
            ->leftJoin('p_p_p_secrets', 'p_p_p_secrets.id', '=', 'customers_infos.ppp_user_id')
            ->leftJoin('billing_infos', 'billing_infos.customer_bill_unique_id', '=', 'customers_infos.customer_unique_id')
            ->leftJoin('package_lists', 'package_lists.id', '=', 'customers_infos.package_id');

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

        $canEnable = hasAccess([], ['enable-customer', 'enable-pending-customer']);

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
                    (! empty($row->contact_person) && $row->contact_person != '-' ? '<small class="text-muted"> ('.e($row->contact_person).')</small>' : '').'</div>'.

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
                return '<div class="mb-1 fw-bold text-info"><i class="bi bi-person-fill"></i> '.e($row->ppp_username ?: 'N/A').'</div>'.
                       '<span class="badge bg-info bg-opacity-10 text-white border border-info border-opacity-25">'.
                       '<i class="bi bi-router-fill me-1"></i>'.e($row->ppp_router_name ?: 'N/A').'</span>';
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
            ->addColumn('action', function ($row) use ($canEnable) {
                $encryptedId = encrypt($row->customer_unique_id);
                $btns = '<div class="action-btns d-flex justify-content-center">';
                $btns .= '<button onclick="Livewire.dispatch(\'open-edit-customer\', { id: \''.$encryptedId.'\' })" class="edit btn btn-primary"><i class="bi bi-pencil-square"></i></button>';

                if (($row->status === 'pending' || $row->status === 'disable') && $canEnable) {
                    $btns .= '<button onclick="confirmEnableCustomer(\''.$encryptedId.'\')" class="btn btn-success"><i class="bi bi-power"></i></button>';
                }

                $btns .= '<button onclick="confirmDeleteCustomer(\''.$encryptedId.'\')" class="btn btn-danger"><i class="bi bi-trash"></i></button>';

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

    #[On('delete-customer')]
    public function deleteCustomer($id): void
    {
        $id = is_array($id) ? $id['id'] ?? $id : $id;

        $reseller = auth()->user()->reseller;
        if (! $reseller) {
            flash()->addError('Unauthorized action.');
            $this->dispatch('customer-action-done');

            return;
        }

        try {
            $decryptedId = decrypt($id);
            $customerDelete = CustomersInfo::where('reseller_id', $reseller->id)
                ->where('customer_unique_id', $decryptedId)
                ->first();

            if (! $customerDelete) {
                flash()->addError('Customer not found.');
                $this->dispatch('customer-action-done');

                return;
            }

            \DB::beginTransaction();
            $pppUser = $customerDelete->pppUser;
            if ($pppUser) {
                if (! empty($pppUser->router_name)) {
                    app(MikrotikController::class)->removeCustomerConnection(
                        $decryptedId,
                        $pppUser
                    );
                }
                $pppUser->delete();
            }
            $customerDelete->delete();
            \DB::commit();

            flash()->addSuccess('Customer deleted successfully.');
        } catch (\Exception $e) {
            \DB::rollBack();
            flash()->addError('Failed to delete customer: '.$e->getMessage());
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

    protected function canEnableCustomers(): bool
    {
        return (bool) auth()->user()?->reseller && hasAccess([], ['enable-customer', 'enable-pending-customer']);
    }

    protected function findCustomerForEnable(string $uniqueId): ?CustomersInfo
    {
        $reseller = auth()->user()?->reseller;
        if (! $reseller) {
            return null;
        }

        return CustomersInfo::where('reseller_id', $reseller->id)
            ->where('customer_unique_id', $uniqueId)
            ->with(['billing', 'pppUser'])
            ->first();
    }

    protected function inactiveEnableWarningMessage(): string
    {
        return 'Inactive customers must be assigned an IP/PPPoE user by Admin first.';
    }
}
