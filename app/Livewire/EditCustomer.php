<?php

namespace App\Livewire;

use App\Http\Controllers\MikrotikController;
use App\Http\Controllers\ScheduledTasksController;
use App\Models\AddressField;
use App\Models\BillingInfo;
use App\Models\CustomersAddress;
use App\Models\CustomersInfo;
use App\Models\OfficialInfo;
use App\Models\PackageList;
use App\Models\PPPSecrets;
use App\Models\Reseller;
use App\Models\RouterList;
use App\Models\User;
use App\Rules\ValidPhoneDigits;
use App\Services\ProRataBridgeService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\WithFileUploads;

class EditCustomer extends Component
{
    use WithFileUploads;

    public $customerId;

    public $fields = [];

    public $tempFields = [];

    public $ppp_user_id;

    public $routers;

    public $router_name;

    public $interface;

    public $ip_address;

    public $bandwidth;

    public $caller_id;

    public $profile;

    public $profileNames;

    public $service;

    public $queue_name;

    public $auto_disable_date;

    public $username;

    public $password;

    public $data = [];

    public $auto_disable;

    public $tempValue;

    public $ppp_remote_ip;

    public $comment;

    // public $dropdownOptions = [
    //     'customer_type' => ['Individual', 'Corporate'],
    //     'billing_status' => ['Active', 'Inactive', 'Pending'],
    // ];
    public $customerAddress = [];

    public $addressFields;

    public $packageLists;

    public $photo_url;

    public $userLists;

    public $resellersList = [];

    public $interfaceNames = [];

    public function mount($customerId)
    {
        if (! hasAccess(['Super Admin'], ['edit-customer']) && ! auth()->user()->hasRole('Reseller')) {
            abort(403, 'Unauthorized action.');
        }

        $this->addressFields = AddressField::all();
        $this->routers = RouterList::all();
        $this->userLists = User::select('id', 'name', 'email')->get();
        if (hasAccess(['Super Admin'], ['create-reseller'])) {
            $this->resellersList = Reseller::with('user')->get();
        }
        $this->customerId = $customerId;
        // Call loadCustomerData with the customerId parameter
        $this->loadCustomerData($customerId);
        $this->loadInterfaceNames();

        // Load packages based on the customer's router or reseller mapping
        $customer = CustomersInfo::where('customer_unique_id', decrypt($customerId))->first();
        $this->loadPackageLists($customer);
    }

    public function loadPackageLists($customer)
    {
        if ($customer && $customer->reseller_id) {
            $reseller = Reseller::find($customer->reseller_id);
            if ($reseller) {
                $this->packageLists = PackageList::where(function ($q) use ($reseller) {
                    $q->whereIn('id', $reseller->assignedPackages->pluck('id'))
                        ->orWhere('reseller_id', $reseller->id);
                })
                    ->pluck('package');
                return;
            }
        }
        
        $routerName = $this->fields['pppUser']['router_name'] ?? null;
        $this->packageLists = PackageList::where('router_name', ! empty($routerName) ? $routerName : null)
            ->pluck('package');
    }

    public function loadInterfaceNames()
    {
        if ($this->fields['pppUser']['router_name'] ?? false) {
            $routerName = $this->fields['pppUser']['router_name'];
            $service = $this->fields['pppUser']['service'] ?? 'pppoe';

            // Router details
            $router = RouterList::where('router_name', $routerName)->first();

            if ($router && $router->action === 'connected') {
                try {
                    if ($service === 'static') {
                        $this->interfaceNames = [];
                        $results = app(MikrotikController::class)->singleRead(
                            $routerName,
                            '/interface/print',
                            '/interface print without-paging terse where type="ether" or type="vlan"'
                        );
                        foreach ($results as $item) {
                            if (is_array($item) && isset($item['name'])) {
                                $this->interfaceNames[] = $item['name'];
                            }
                        }
                    } else {
                        $this->profileNames = [];
                        $results = app(MikrotikController::class)->singleRead(
                            $routerName,
                            '/ppp/profile/print',
                            '/ppp profile print without-paging terse'
                        );
                        foreach ($results as $item) {
                            if (is_array($item) && isset($item['name'])) {
                                $this->profileNames[] = $item['name'];
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    \Log::debug('EditCustomer loadInterfaceNames skipped: '.$e->getMessage());
                }
            }
        }
    }

    public function loadCustomerData($customerId)
    {
        $customer = CustomersInfo::where('customer_unique_id', decrypt($customerId))
            ->with('customerAddress', 'billing', 'official', 'pppUser', 'package')
            ->first();

        if ($customer) {
            if (auth()->user()->hasRole('Reseller')) {
                $reseller = auth()->user()->reseller;
                if (! $reseller || $customer->reseller_id !== $reseller->id) {
                    abort(403, 'Unauthorized action.');
                }
            }
            $addressFields = $this->addressFields; // Retrieve all AddressField entries

            $customerAddresses = $addressFields->mapWithKeys(function ($field) use ($customer) {
                $matchedValue = ''; // Default value

                // Loop through each address and find the first non-empty value for each field label
                foreach ($customer->customerAddress as $address) {
                    $inputTypeKey = 'input_type_'.$field->input_type;

                    // Check if the address field has a value for the current label
                    if (! empty($address->{$inputTypeKey}) && $address->label_name === $field->label) {
                        $matchedValue = $address->{$inputTypeKey};
                        break; // Stop after finding the first non-empty matching value
                    }
                }

                return [$field->label => $matchedValue];
            })->toArray();

            $this->ppp_user_id = $customer->ppp_user_id;
            // Initialize fields for the customer and related data
            $this->fields = [
                'customer' => [
                    'customer_unique_id' => $customer->customer_unique_id ?? '',
                    'customer_name' => $customer->customer_name ?? '',
                    'contact_person' => $customer->contact_person ?? '',
                    'parents_name' => $customer->parents_name ?? '',
                    'spouse_name' => $customer->spouse_name ?? '',
                    'mobile' => $customer->mobile ?? '',
                    'alternative_mobile' => $customer->alternative_mobile ?? '',
                    'email' => $customer->email ?? '',
                    'identification_no' => $customer->identification_no ?? '',
                    'profession' => $customer->profession ?? '',
                    'created_at' => Carbon::parse($customer->created_at)->format('d M Y, h:i:s A') ?? '',
                    'photo_url' => $customer->photo_url ?? '',
                ],
                'billing' => [
                    'monthly_rent' => $customer->billing->monthly_rent ?? '',
                    'additional_charge' => $customer->billing->additional_charge ?? '',
                    'discount' => $customer->billing->discount ?? '',
                    'advance' => $customer->billing->advance ?? '',
                    'previous_due' => $customer->billing->previous_due ?? '',
                    'vat' => $customer->billing->vat ?? '',
                    'total_amount' => $customer->billing->total_amount ?? '',
                    'billing_type' => $customer->billing->billing_type ?? '',
                    // Add more billing-related fields
                ],
                'customerAddress' => $customerAddresses, // This will be an array of addresses

                'pppUser' => array_merge([
                    'connection_date' => Carbon::parse($customer->connection_date)->format('d M Y') ?? '',
                    'package_name' => $customer->package?->package ?? '',
                    'ppp_user_id' => $this->ppp_user_id ?? '',
                ], $this->ppp_user_id !== null ? [
                    'router_name' => $customer->pppUser->router_name ?? '',
                    'username' => $customer->pppUser->username ?? '',
                    'password' => $customer->pppUser->password ?? '',
                    'service' => $customer->pppUser->service ?? '',
                    'profile' => $customer->pppUser->profile ?? '',
                    'caller_id' => $customer->pppUser->caller_id ?? '',
                    'comment' => $customer->pppUser->comment ?? '',
                    'ppp_remote_ip' => $customer->pppUser->ppp_remote_ip ?? '',
                    'bandwidth' => $customer->pppUser->bandwidth ?? '',
                ] : [],
                    [
                        'auto_disable_date' => $customer->billing?->auto_disable_date ? Carbon::parse($customer->billing->auto_disable_date)->format('d M Y') : '',
                        'auto_disable_month' => $customer->billing?->auto_disable_month ? $customer->billing->auto_disable_month.' Month' : '',
                        'auto_disable' => $customer->billing->auto_disable ?? '',
                    ]
                ),

                'official' => array_merge(
                    [
                        'service_charge' => $customer->official->service_charge ?? '',
                        'security_deposit' => $customer->official->security_deposit ?? '',
                        'client_type' => $customer->official->client_type ?? '',
                        'billing_type' => $customer->official->billing_type ?? '',
                        'connection_type' => $customer->official->connection_type ?? '',
                        'connectivity_type' => $customer->official->connectivity_type ?? '',
                        'distribution_location' => $customer->official->distribution_location ?? '',
                        // 'bill_create' => $customer->official->bill_create ?? '',
                        'bill_sms' => $customer->official->bill_sms ?? '',
                        'continue_bill' => $customer->official->continue_bill ?? '',
                        'description' => $customer->official->description ?? '',
                        'note' => $customer->official->note ?? '',
                        'connected_by' => $customer->official?->connected_by ? ($this->userLists->where('id', $customer->official->connected_by)->first()->name ?? '') : '',
                    ],
                    hasAccess(['Super Admin'], ['create-reseller']) ? ['reseller_id' => $customer->reseller_id && $customer->reseller ? ($customer->reseller->company ? $customer->reseller->company . ' (' . $customer->reseller->user->name . ')' : $customer->reseller->user->name) : ''] : [],
                    [
                        'status' => $customer->status ?? '',
                    ]
                ),
            ];

            // Initialize class-level properties linked to the UI
            $this->router_name = $customer->pppUser->router_name ?? '';
            $this->service = $customer->pppUser->service ?? '';
            $this->auto_disable = $customer->billing->auto_disable ?? true;
            $this->auto_disable_date = $customer->billing->auto_disable_date ?? null;
        } else {
            flash()->error('Customer not found.');
        }
    }

    public function resetPPPUser()
    {
        $this->router_name = $this->ip_address = $this->interface = $this->queue_name = $this->profile = $this->username = $this->password = $this->ppp_remote_ip = $this->caller_id = $this->bandwidth = $this->service = $this->comment = null;
        $this->interfaceNames = $this->profileNames = [];
    }

    public function deletePPPUser()
    {
        if (auth()->user()->hasRole('Reseller')) {
            abort(403, 'Unauthorized action.');
        }
        $customer = CustomersInfo::where('customer_unique_id', decrypt($this->customerId))->with('pppUser')->first();

        if (! $customer) {
            flash()->error('Customer not found.');

            return;
        }

        // Remove PPPoE secret or Static IP simple queue from router
        if ($customer->pppUser && ! empty($customer->pppUser->router_name)) {
            try {
                app(MikrotikController::class)->removeCustomerConnection(
                    $customer->customer_unique_id,
                    $customer->pppUser
                );
            } catch (\Exception $routerEx) {
                // Log but continue — user may have already been removed from router
                \Log::warning('deletePPPUser router error: '.$routerEx->getMessage());
                flash()->warning('Router warning: '.$routerEx->getMessage().'. Cleaning up database record.');
            }
        }

        // Always clean up the database record regardless of router outcome
        PPPSecrets::where('id', $this->ppp_user_id)->delete();
        if($customer->reseller_id != null) {
            $resellerName = $customer->reseller?->user?->name ?? 'N/A';
            if ($customer->reseller?->company) {
                $resellerName = $customer->reseller->company . ' (' . $resellerName . ')';
            }

            activity()
                ->performedOn($customer)
                ->causedBy(auth()->user())
                ->withProperties([
                    'Reseller Info' => [
                        'customer_unique_id' => $customer->customer_unique_id,
                        'customer_name' => $customer->customer_name,
                        'customer_mobile' => $customer->mobile,
                        'reseller_id' => $customer->reseller_id,
                        'reseller_name' => $resellerName,
                        'customer_status' => $customer->status,
                    ],
                ])
                ->log("Deleted PPP/Static User for customer {$customer->customer_name} (ID: {$customer->customer_unique_id}) and unmapped from reseller {$resellerName}.");
        }
        $customer->update([
            'status' => 'inactive',
            'ppp_user_id' => null,
            'reseller_id' => null,
        ]);
        flash()->warning('Customer PPP/Static User deleted successfully!');
        $this->ppp_user_id = null;
        $this->loadCustomerData($this->customerId);
    }

    public function getInterface($propertyName)
    {
        if (in_array($propertyName, ['service', 'router_name'])) {
            $this->data = [
                'service' => $this->service,
                'router_name' => $this->router_name,
            ];
            // Preserve customer's existing billing cycle auto_disable_date; only default when empty
            $normalizedRouterName = ! empty($this->router_name) ? $this->router_name : null;
            if ($normalizedRouterName) {
                $this->auto_disable = true;
                if (empty($this->auto_disable_date)) {
                    $this->auto_disable_date = now()->addDays(30)->format('Y-m-d');
                }
            } else {
                $this->auto_disable = false;
                $this->ip_address = $this->interface = $this->queue_name = $this->profile = $this->username = $this->password = $this->ppp_remote_ip = $this->caller_id = $this->bandwidth = $this->service = null;
            }
            // Proceed only if service is static and router_name is set than fetch interfaces and profile
            if ($this->service == 'static' && $normalizedRouterName) {
                try {
                    // Load physical interfaces via pooled/cached controller
                    $this->interfaceNames = [];
                    $results = app(MikrotikController::class)->singleRead(
                        $normalizedRouterName,
                        '/interface/print',
                        '/interface print without-paging terse where type="ether" or type="vlan"'
                    );
                    foreach ($results as $item) {
                        if (is_array($item) && isset($item['name'])) {
                            $this->interfaceNames[] = $item['name'];
                        }
                    }
                } catch (\Exception $e) {
                    flash()->error('Router '.$e->getMessage().' is not connected!');
                }

                $this->profileNames = [];
                $this->username = $this->password = $this->ppp_remote_ip = $this->caller_id = null;

                return;
            } elseif ($this->service == 'pppoe' && $normalizedRouterName) {
                // Proceed only if service is pppoe and router_name is set
                try {
                    // Load PPP profiles via pooled/cached controller
                    $this->profileNames = [];
                    $results = app(MikrotikController::class)->singleRead(
                        $normalizedRouterName,
                        '/ppp/profile/print',
                        '/ppp profile print without-paging terse'
                    );
                    foreach ($results as $item) {
                        if (is_array($item) && isset($item['name'])) {
                            $this->profileNames[] = $item['name'];
                        }
                    }
                } catch (\Exception $e) {
                    flash()->error('Router '.$e->getMessage().' is not connected!');
                }

                $this->interfaceNames = [];
                $this->ip_address = $this->queue_name = $this->caller_id = $this->bandwidth = null;

                return;
            } else {
                $this->interfaceNames = $this->profileNames = [];
                $this->ip_address = $this->queue_name = $this->username = $this->password = $this->ppp_remote_ip = $this->caller_id = $this->bandwidth = $this->service = null;

                return;
            }
        }
    }

    public function rules()
    {
        return [
            'router_name' => 'required|required_with:service',
            'service' => 'nullable|required_with:router_name',
            'interface' => 'nullable|required_if:service,static',
            'ip_address' => 'nullable|required_if:service,static|ip',
            'bandwidth' => ['nullable', 'required_if:service,static', 'regex:/^\d+[KMGkmg]\/\d+[KMGkmg]$/'],
            'caller_id' => 'nullable|mac_address',
            'queue_name' => 'nullable|required_if:service,static|string|max:25',
            'profile' => 'nullable|required_if:service,pppoe|string|max:25',
            // 'username' => 'nullable|required_if:service,pppoe|string|max:25|unique:p_p_p_secrets,username',
            'username' => [
                'nullable',
                'required_if:service,pppoe',
                'string',
                'max:25',
                function ($attribute, $value, $fail) {
                    $customer = CustomersInfo::with('pppUser')
                        ->where('customer_unique_id', decrypt($this->customerId))
                        ->first();

                    if ($customer && $customer->pppUser) {
                        // Check if the new username is different from the current one
                        $currentUsername = $customer->pppUser->username ?? null;

                        if ($currentUsername !== $value) {
                            $exists = CustomersInfo::whereHas('pppUser', function ($query) use ($value) {
                                $query->where('username', $value);
                            })->exists();

                            if ($exists) {
                                $fail("The username '{$value}' is already taken within PPP users.");
                            }
                        }
                    }
                },
            ],
        ];
    }

    public function savePPPUser()
    {
        if (auth()->user()->hasRole('Reseller')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $this->validate();

            try {
                $customerId = decrypt($this->customerId);
            } catch (\Exception $e) {
                flash()->error('Invalid Customer ID!');

                return;
            }

            $mtCtrl = app(MikrotikController::class);

            if ($this->service == 'pppoe') {
                $pppUserCheck = PPPSecrets::where('router_name', $this->router_name)
                    ->where('username', $this->username)
                    ->first();

                if ($pppUserCheck) {
                    $isUsed = CustomersInfo::where('ppp_user_id', $pppUserCheck->id)
                        ->where('customer_unique_id', '!=', $customerId)
                        ->first();

                    if ($isUsed) {
                        flash()->error('This PPP User ID is already assigned to another customer. '.$isUsed->customer_name.' ('.$isUsed->customer_unique_id.') !');

                        return;
                    }
                }

                // Create PPP secret disabled on router (customer moves to Pending until enabled via button)
                $cmd = '/ppp secret add name='.$mtCtrl->mtQuote($this->username)
                    .' password='.$mtCtrl->mtQuote($this->password)
                    .' service='.$mtCtrl->mtQuote($this->service)
                    .' profile='.$mtCtrl->mtQuote($this->profile)
                    .' comment='.$mtCtrl->mtQuote($this->comment)
                    .' caller-id='.$mtCtrl->mtQuote($this->caller_id);
                if (! empty($this->ppp_remote_ip)) {
                    $cmd .= ' remote-address='.$mtCtrl->mtQuote($this->ppp_remote_ip);
                }
                $cmd .= ' disabled=yes';

                try {
                    $mtCtrl->singleWrite($this->router_name, $cmd);
                } catch (\Exception $e) {
                    flash()->error('Router '.$e->getMessage().' is not connected!');

                    return;
                }

                DB::beginTransaction();
                try {
                    $pppUser = PPPSecrets::updateOrCreate(
                        ['router_name' => $this->router_name, 'username' => $this->username],
                        [
                            'password' => ($this->password !== null && $this->password !== '') ? $this->password : '-',
                            'service' => $this->service,
                            'profile' => ! empty($this->profile) ? $this->profile : '-',
                            'comment' => $this->comment,
                            'caller_id' => $this->caller_id,
                            'status' => 'pending',
                            'ppp_remote_ip' => ! empty($this->ppp_remote_ip) ? $this->ppp_remote_ip : $this->ip_address,
                        ]
                    );

                    // Preserve existing fixed cycle auto_disable_date; only initialize if blank
                    $billing = BillingInfo::where('customer_bill_unique_id', $customerId)->first();
                    if ($billing && empty($billing->auto_disable_date)) {
                        $billing->auto_disable_date = $this->auto_disable_date
                            ? Carbon::parse($this->auto_disable_date)->toDateString()
                            : Carbon::now()->addDays(30)->toDateString();
                        $billing->save();
                    }

                    CustomersInfo::where('customer_unique_id', $customerId)->update([
                        'status' => 'pending',
                        'disable_count' => 0,
                        'ppp_user_id' => $pppUser->id,
                    ]);

                    DB::commit();
                } catch (\Throwable $dbEx) {
                    DB::rollBack();
                    \Log::error('EditCustomer savePPPUser (pppoe) DB error: '.$dbEx->getMessage());
                    flash()->error('Failed to save PPP user: '.$dbEx->getMessage());

                    return;
                }

                flash()->success('Customer PPP User created and moved to Pending. Enable from Customer List to activate.');

                $this->resetPPPUser();
                $this->loadCustomerData($this->customerId);
                $this->loadInterfaceNames();
            } elseif ($this->service == 'static') {
                $staticUsername = ! empty($this->username) ? $this->username : $this->queue_name;
                $pppUserCheck = PPPSecrets::where('router_name', $this->router_name)
                    ->where('username', $staticUsername)
                    ->first();

                if ($pppUserCheck) {
                    $isUsed = CustomersInfo::where('ppp_user_id', $pppUserCheck->id)
                        ->where('customer_unique_id', '!=', $customerId)
                        ->first();

                    if ($isUsed) {
                        flash()->error('This Static Queue Name is already assigned to another customer. '.$isUsed->customer_name.' ('.$isUsed->customer_unique_id.') !');

                        return;
                    }
                }

                // Create simple queue disabled on router using valid RouterOS target= syntax
                try {
                    $mtCtrl->singleWrite(
                        $this->router_name,
                        '/queue simple add name='.$mtCtrl->mtQuote($this->queue_name)
                        .' target='.$mtCtrl->mtQuote($this->ip_address)
                        .' max-limit='.$mtCtrl->mtQuote($this->bandwidth ?: '10M/10M')
                        .' comment='.$mtCtrl->mtQuote($this->comment)
                        .' disabled=yes'
                    );
                } catch (\Exception $e) {
                    flash()->error('Router '.$e->getMessage().' is not connected!');

                    return;
                }

                DB::beginTransaction();
                try {
                    $pppUser = PPPSecrets::updateOrCreate(
                        ['router_name' => $this->router_name, 'username' => $staticUsername],
                        [
                            'password' => ($this->password !== null && $this->password !== '') ? $this->password : '-',
                            'service' => $this->service,
                            'profile' => ! empty($this->profile) ? $this->profile : (! empty($this->interface) ? $this->interface : '-'),
                            'bandwidth' => $this->bandwidth,
                            'comment' => $this->comment,
                            'caller_id' => $this->caller_id,
                            'status' => 'pending',
                            'ppp_remote_ip' => ! empty($this->ppp_remote_ip) ? $this->ppp_remote_ip : $this->ip_address,
                        ]
                    );

                    // Preserve existing fixed cycle auto_disable_date; only initialize if blank
                    $billing = BillingInfo::where('customer_bill_unique_id', $customerId)->first();
                    if ($billing && empty($billing->auto_disable_date)) {
                        $billing->auto_disable_date = $this->auto_disable_date
                            ? Carbon::parse($this->auto_disable_date)->toDateString()
                            : Carbon::now()->addDays(30)->toDateString();
                        $billing->save();
                    }

                    CustomersInfo::where('customer_unique_id', $customerId)->update([
                        'status' => 'pending',
                        'disable_count' => 0,
                        'ppp_user_id' => $pppUser->id,
                    ]);

                    DB::commit();
                } catch (\Throwable $dbEx) {
                    DB::rollBack();
                    \Log::error('EditCustomer savePPPUser (static) DB error: '.$dbEx->getMessage());
                    flash()->error('Failed to save Static IP user: '.$dbEx->getMessage());

                    return;
                }

                flash()->success('Customer Static IP user created and moved to Pending. Enable from Customer List to activate.');

                $this->resetPPPUser();
                $this->loadCustomerData($this->customerId);
                $this->loadInterfaceNames();
            }
        } catch (ValidationException $e) {
            // Validation failed, extract error messages
            $errors = $e->validator->errors()->all();

            // Loop through the errors and dispatch each as a toast notification
            foreach ($errors as $error) {
                flash()->error($error);
            }

            // Re-throw the validation exception to allow @error directive to work
            throw $e;
        } catch (\Exception $e) {
            // Handle any other type of exception
            flash()->error('Error: '.$e->getMessage());
        }
    }

    public function removePhoto()
    {
        $this->photo_url = null;
        flash()->warning('Image Removed successfully!');
    }

    public function deletePhoto()
    {
        $photoUrl = CustomersInfo::where('customer_unique_id', decrypt($this->customerId))->first();
        if ($photoUrl->photo_url && file_exists(public_path($photoUrl->photo_url))) {
            unlink(public_path($photoUrl->photo_url));
        }
        $photoUrl->update([
            'photo_url' => null,
        ]);
        $this->fields['customer']['photo_url'] = null;
        flash()->warning('Image Removed successfully!');
    }

    public function savePhoto()
    {
        // Generate a unique filename and define the path
        $filename = uniqid().'.jpg';
        $path = 'customer-images/'.$filename;

        if ($this->photo_url) {
            $image_file = $this->photo_url->getRealPath();
            // create new manager instance with desired driver
            $manager = new ImageManager(new Driver);
            // read image from file system
            $image = $manager->read($image_file);
            // Image resize
            $image->resize(300, 300);
            // save modified image in new format
            $image->save(public_path("$path"));

            $photoUrl = CustomersInfo::where('customer_unique_id', decrypt($this->customerId))->update([
                'photo_url' => $path,
            ]);
            flash()->success('Image uploaded successfully!');
        }
    }

    public function startEditing($field)
    {
        // Store the current value of the field being edited in tempFields
        data_set($this->tempFields, $field, data_get($this->fields, $field));
    }

    public function cancelEditing($field)
    {
        // Restore the value of the field from tempFields if editing is canceled
        if (data_get($this->tempFields, $field) !== null) {
            data_set($this->fields, $field, data_get($this->tempFields, $field));
            unset($this->tempFields[$field]); // Clear temp value after cancel
        }
    }

    public function checkboxUpdated($propertyName)
    {
        if (str_contains($propertyName, '.')) {
            // Save the updated checkbox state to the database
            $segments = explode('.', $propertyName);
            if (count($segments) === 3 && $segments[0] === 'fields') {
                $group = $segments[1];
                $field = $segments[2];
                if ($group === 'pppUser') {
                    $dataUpdate = BillingInfo::where('customer_bill_unique_id', decrypt($this->customerId))->update([$field => $this->fields[$group][$field]]);
                } elseif ($group === 'official') {
                    $dataUpdate = OfficialInfo::where('customer_office_unique_id', decrypt($this->customerId))->update([$field => $this->fields[$group][$field]]);
                }
                if ($dataUpdate) {
                    flash()->success('Data updated successfully!');
                }
            }
        }
    }

    protected $messages = [
        'mobile.regex' => 'Mobile number must start with "880" and be 11 digits long',
        'alternative_mobile.regex' => 'Mobile number must start with "880" and be 11 digits long',
        'identification_no.regex' => 'NID No must e number and it less than 9 or grater than 17 digit',
        'password.required' => 'Password is required. No Blank or Null Value Allowed.',
    ];

    public function updateCustomer($field, $value)
    {
        if (($field === 'status' || str_ends_with($field, '.status')) && $value === 'active') {
            flash()->warning('Please use the Enable button on Customer List to activate a customer.');

            return;
        }

        if (auth()->user()->hasRole('Reseller') && ($field === 'status' || str_ends_with($field, '.status')) && $value === 'free') {
            flash()->error('Unauthorized to set status to free.');

            return;
        }

        // Define validation rules directly if there's an issue with accessing the rules method
        $rules = [
            'customer_name' => 'required|min:3|max:255',
            'mobile' => ['required', 'string', new ValidPhoneDigits],
            'email' => 'nullable|email',
            'alternative_mobile' => ['nullable', 'string', new ValidPhoneDigits],
            'identification_no' => 'nullable|regex:/^\d{9,17}$/',
            'router_name' => 'nullable|required_with:service',
            'service' => 'nullable|required_with:router_name',
            'interface' => 'nullable|required_if:service,static',
            'ip_address' => 'nullable|required_if:service,static|ip',
            'bandwidth' => ['nullable', 'required_if:service,static', 'regex:/^\d+[KMGkmg]\/\d+[KMGkmg]$/'],
            'caller_id' => 'nullable|mac_address',
            'queue_name' => 'nullable|required_if:service,static|string|max:25',
            'profile' => 'nullable|required_if:service,pppoe|string|max:25',
            'password' => ($this->service === 'pppoe') ? 'required|string|min:3|max:25' : 'nullable|string|min:3|max:25',
            'username' => [
                'nullable',
                'required_if:service,pppoe',
                'string',
                'max:25',
                function ($attribute, $value, $fail) {
                    $customer = CustomersInfo::with('pppUser')
                        ->where('customer_unique_id', decrypt($this->customerId))
                        ->first();

                    if ($customer && $customer->pppUser) {
                        // Check if the new username is different from the current one
                        $currentUsername = $customer->pppUser->username ?? null;

                        if ($currentUsername !== $value) {
                            $exists = CustomersInfo::whereHas('pppUser', function ($query) use ($value) {
                                $query->where('username', $value);
                            })->exists();

                            if ($exists) {
                                $fail("The username '{$value}' is already taken within PPP users.");
                            }
                        }
                    }
                },
            ],
            'monthly_rent' => 'required|numeric',
            'connected_by' => 'required',
            'billing_type' => 'required',
            'connection_type' => 'required',
            'connectivity_type' => 'required',
            'status' => 'required',
            'auto_disable_month' => 'required',
            'auto_disable_date' => 'required|date',
        ];

        // Add dynamic address rules if they exist
        if ($this->addressFields) {
            foreach ($this->addressFields as $addressField) {
                if ($addressField->required == true) {
                    $rules[$addressField->label] = 'required|string|min:2';
                }
            }
        }
        // Proceed with updating customer data if validation passes
        $customer = CustomersInfo::where('customer_unique_id', decrypt($this->customerId))
            ->with('billing', 'customerAddress', 'official', 'pppUser')
            ->first();

        // Validate the specific field being updated
        $validation = Validator::make([], []); // initialize to prevent undefined variable error
        if (str_contains($field, '.')) {
            [$relation, $attribute] = explode('.', $field, 2);
            // status lives on customers_info directly, not on official relation
            if ($attribute === 'status') {
                $validation = Validator::make(['status' => $value], ['status' => 'required'], $this->messages);
            } elseif ($relation && $customer->$relation) {
                $validation = Validator::make([$attribute => $value], [
                    $attribute => $rules[$attribute] ?? 'nullable', // Apply the rule if it exists, otherwise allow nullable
                ], $this->messages);
            }
        } else {
            $validation = Validator::make([$field => $value], [
                $field => $rules[$field] ?? 'nullable', // Apply the rule if it exists, otherwise allow nullable
            ], $this->messages);
        }

        if ($validation->fails()) {
            // If validation fails, show error message
            flash()->error($validation->errors()->first());

            return;
        }

        if ($customer) {
            if (auth()->user()->hasRole('Reseller')) {
                $reseller = auth()->user()->reseller;
                if (! $reseller || $customer->reseller_id !== $reseller->id) {
                    abort(403, 'Unauthorized action.');
                }
            }
            if (str_contains($field, '.')) {
                [$relation, $attribute] = explode('.', $field, 2);
                if ($relation === 'official' && $attribute === 'reseller_id') {
                    if (! hasAccess(['Super Admin'], ['create-reseller'])) {
                        abort(403, 'Unauthorized action.');
                    }
                    $customer->reseller_id = !empty($value) ? $value : null;
                    $customer->save();
                    
                    $this->loadCustomerData($this->customerId);
                    $this->loadPackageLists($customer);
                    
                    flash()->success('Reseller updated successfully!');
                    return;
                }
                if ($relation == 'customerAddress') {
                    $addressField = AddressField::where('label', $attribute)->select('input_type')->get();
                    $addressUpdateCreate = CustomersAddress::where('customer_address_unique_id', decrypt($this->customerId))->where('label_name', $attribute)->first();
                    if ($addressUpdateCreate) {
                        $addressUpdateCreate->update([
                            'input_type_'.$addressField->first()->input_type => $value,
                        ]);
                    } else {
                        CustomersAddress::create([
                            'customer_address_unique_id' => decrypt($this->customerId),
                            'label_name' => $attribute,
                            'input_type_'.$addressField->first()->input_type => $value,
                        ]);
                    }
                    flash()->success(ucwords(str_replace('_', ' ', $attribute)).' updated successfully!');
                    data_set($this->fields, $field, $value);
                } elseif ($relation == 'pppUser' && ($attribute == 'connection_date' || $attribute == 'package_name')) {
                    if ($attribute == 'package_name') {
                        if ($customer->reseller_id) {
                            $reseller = Reseller::find($customer->reseller_id);
                            $pkg = PackageList::where('package', $value)
                                ->where(function ($q) use ($reseller) {
                                    $q->whereIn('id', $reseller->assignedPackages->pluck('id'))
                                        ->orWhere('reseller_id', $reseller->id);
                                })
                                ->first();
                        } else {
                            $router = $customer->pppUser->router_name ?? null;
                            $pkg = PackageList::where('package', $value)
                                ->where('router_name', ! empty($router) ? $router : null)
                                ->first();
                        }
                        $customer->package_id = $pkg?->id;
                    } else {
                        $customer->connection_date = date('Y-m-d', strtotime($value));
                    }
                    $customer->save();
                    data_set($this->fields, $field, $value); // Update the specific field in the 'customer'
                    flash()->success(ucwords(str_replace('_', ' ', $field)).' updated successfully!');
                } elseif ($relation == 'pppUser' && ($attribute == 'auto_disable_date' || $attribute == 'auto_disable_month')) {
                    $customer->billing->$attribute = ($attribute == 'auto_disable_date') ? date('Y-m-d', strtotime($value)) : (($value != '') ? $value : null);
                    $customer->billing->save();

                    data_set($this->fields, $field, $value);
                    flash()->success(ucwords(str_replace('_', ' ', $attribute)).' updated successfully!');
                } elseif ($relation == 'pppUser' && in_array($attribute, ['username', 'password', 'service', 'profile', 'caller_id', 'comment', 'ppp_remote_ip', 'bandwidth', 'queue_name', 'router_name', 'interface', 'ip_address'], true)) {
                    $pppFieldMap = [
                        'username' => 'name',
                        'password' => 'password',
                        'service' => 'service',
                        'profile' => 'profile',
                        'caller_id' => 'caller-id',
                        'comment' => 'comment',
                        'ppp_remote_ip' => 'remote-address',
                    ];

                    $staticQueueFieldMap = [
                        'username' => 'name',
                        'queue_name' => 'name',
                        'bandwidth' => 'max-limit',
                        'ppp_remote_ip' => 'target',
                        'ip_address' => 'target',
                        'comment' => 'comment',
                    ];

                    try {
                        $mikrotikCtrl = app(MikrotikController::class);
                        $isStatic = ($customer->pppUser->service ?? 'pppoe') === 'static';

                        if (! $isStatic && isset($pppFieldMap[$attribute])) {
                            $mikrotikCtrl->updatePPPSecret($customer->pppUser->router_name, $customer->pppUser->username, $pppFieldMap[$attribute], $value);
                        } elseif ($isStatic && isset($staticQueueFieldMap[$attribute])) {
                            $queueField = $staticQueueFieldMap[$attribute];
                            $mikrotikCtrl->singleWrite(
                                $customer->pppUser->router_name,
                                "/queue simple set {$queueField}=".$mikrotikCtrl->mtQuote($value).' [find name='.$mikrotikCtrl->mtQuote($customer->pppUser->username).']'
                            );
                        }

                        $relatedModel = $customer->$relation;
                        if ($relatedModel && $relatedModel->isFillable($attribute)) {
                            $relatedModel->$attribute = $value;
                            $relatedModel->save();
                            data_set($this->fields, $field, $value);
                            flash()->success(ucwords(str_replace('_', ' ', $attribute)).' updated successfully!');
                        } else {
                            flash()->error('Field not found or not fillable on the related model.');
                        }
                    } catch (\Exception $e) {
                        \Log::error('Failed to update PPP/Static Secret '.$attribute.' on router: '.$e->getMessage());
                        flash()->error('Failed to update on Mikrotik: '.$e->getMessage());
                    }
                } elseif ($relation == 'official' && $attribute == 'status') {
                    try {
                        DB::beginTransaction();

                        if ($value == 'disable') {
                            if ($customer->ppp_user_id != null && $customer->pppUser) {
                                app(MikrotikController::class)->disableCustomerConnection(
                                    $customer->customer_unique_id,
                                    $customer->pppUser
                                );
                                PPPSecrets::where('id', $customer->ppp_user_id)->update(['status' => 'disable']);
                            }
                            $customer->status = 'disable';
                            $customer->save();
                            data_set($this->fields, $field, 'disable');

                            DB::commit();
                            flash()->success('Status updated to Disable successfully!');
                        } elseif ($value == 'free') {
                            ProRataBridgeService::markCustomerFree($customer);
                            $customer->refresh();

                            data_set($this->fields, $field, 'free');
                            if ($customer->billing) {
                                $this->fields['billing']['monthly_rent'] = $customer->billing->monthly_rent;
                                $this->fields['billing']['total_amount'] = $customer->billing->total_amount;
                            }

                            DB::commit();
                            flash()->success('Customer marked as Free and monthly bill set to 0.');
                        } else {
                            $customer->$attribute = $value;
                            $customer->save();
                            data_set($this->fields, $field, $value);

                            DB::commit();
                            flash()->success(ucwords(str_replace('_', ' ', $attribute)).' updated successfully!');
                        }
                    } catch (\Exception $e) {
                        DB::rollBack();
                        \Log::error('Failed to update status for customer '.$customer->customer_unique_id.': '.$e->getMessage());
                        flash()->error('Failed to update status on router: '.$e->getMessage());
                    }
                } elseif ($relation && $customer->$relation) {
                    $relatedModel = $customer->$relation;

                    if ($relatedModel && $relatedModel->isFillable($attribute)) {
                        if ($attribute == 'billing_type') {
                            $customer->billing->billing_type = $value;
                            $customer->billing->save();
                        }
                        $relatedModel->$attribute = $value;
                        $relatedModel->save();

                        $autoActivatedFree = false;
                        if ($relation === 'billing' && in_array($attribute, ['monthly_rent', 'additional_charge', 'discount', 'advance', 'previous_due', 'vat'], true)) {
                            ProRataBridgeService::recalculateBillingTotals($relatedModel);
                            $this->fields['billing']['total_amount'] = $relatedModel->total_amount;

                            if ($attribute === 'monthly_rent' && $customer->status === 'free' && (float) $value > 0) {
                                $autoActivatedFree = ProRataBridgeService::activateFreeCustomerIfBilled($customer, $relatedModel);
                                if ($autoActivatedFree) {
                                    $this->fields['official']['status'] = 'active';
                                }
                            }
                        }

                        if ($attribute === 'connected_by') {
                            $userName = $this->userLists->where('id', $value)->first()->name ?? '';
                            data_set($this->fields, $field, $userName);
                        } else {
                            data_set($this->fields, $field, $value);
                        }

                        if ($autoActivatedFree) {
                            flash()->success('Monthly Rent updated and Free customer automatically activated!');
                        } else {
                            flash()->success(ucwords(str_replace('_', ' ', $attribute)).' updated successfully!');
                        }
                    } else {
                        flash()->error('Field not found or not fillable on the related model.');
                    }
                } else {
                    flash()->error('Related model not found or not initialized.');
                }
            } else {
                $customer->$field = $value;
                $customer->save();
                data_set($this->fields['customer'], $field, $value); // Update the specific field in the 'customer'

                flash()->success(ucwords(str_replace('_', ' ', $field)).' updated successfully!');
            }
        } else {
            flash()->error('Customer not found.');
        }
    }

    public function render()
    {
        return view('livewire.edit-customer')->layout('layouts.app');
    }
}
