@if($enablingCustomerId && !empty($enablePreview))
    @php
        $pRent = (float) ($enablePreview['monthly_rent'] ?? 0);
        $pMonthlyTotal = (float) ($enablePreview['monthly_total'] ?? $pRent);
        $pPrevDue = (float) ($enablePreview['previous_due'] ?? 0);
        $pAdvance = (float) ($enablePreview['advance'] ?? 0);
        $pGapDays = (int) ($enablePreview['gap_days'] ?? 0);
        $pBridge = max(0, (float) ($enableBridgeAmount ?: 0));
        $pCanBridge = !empty($enablePreview['can_bridge']);
        $pNextDate = !empty($enablePreview['next_cycle_date']) ? \Carbon\Carbon::parse($enablePreview['next_cycle_date'])->format('d M Y') : 'N/A';
        $pNextShort = !empty($enablePreview['next_cycle_date']) ? \Carbon\Carbon::parse($enablePreview['next_cycle_date'])->format('d M') : 'N/A';
        $pNextPlusDate = !empty($enablePreview['next_cycle_plus_month']) ? \Carbon\Carbon::parse($enablePreview['next_cycle_plus_month'])->format('d M Y') : 'N/A';
        $pNextPlusShort = !empty($enablePreview['next_cycle_plus_month']) ? \Carbon\Carbon::parse($enablePreview['next_cycle_plus_month'])->format('d M') : 'N/A';
        $pCollectAmount = $enableBridgeMode === 'bridge_plus_month'
            ? max(0, round($pBridge + $pMonthlyTotal + $pPrevDue - $pAdvance, 2))
            : ($enableBridgeMode === 'bridge_only'
                ? (!empty($enablePreview['crosses_month']) ? max(0, round($pBridge + $pPrevDue - $pAdvance, 2)) : round($pBridge, 2))
                : 0);
        $pResultExpire = match ($enableBridgeMode) {
            'bridge_plus_month' => $enableCollectNow ? $pNextPlusDate : $pNextDate,
            'bridge_only' => $pNextDate,
            default => !empty($enableAutoDisableDate) ? \Carbon\Carbon::parse($enableAutoDisableDate)->format('d M Y') : $pNextDate,
        };
        $pPayableDisplay = $enableBridgeMode === 'bridge_plus_month'
            ? max(0, $pBridge + $pMonthlyTotal + $pPrevDue - $pAdvance)
            : max(0, $pBridge + (!empty($enablePreview['crosses_month']) ? ($pPrevDue - $pAdvance) : 0));
        $pCustomerName = (string) ($enablePreview['customer_name'] ?? 'Customer');
    @endphp
    <div class="modal fade show" tabindex="-1" style="display: block; background: rgba(0, 0, 0, 0.5); z-index: 1060;" aria-modal="true" role="dialog" wire:key="enable-bridge-modal-{{ $enablingCustomerId }}">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header py-2">
                    <h5 class="modal-title fs-6 fw-semibold mb-0 d-flex flex-wrap align-items-center gap-2">
                        <span>{{ __('Enable Customer') }} ({{ $pCustomerName }})</span>
                        <span class="badge bg-secondary fw-normal">{{ $enablePreview['customer_unique_id'] ?? '' }}</span>
                        <span class="badge bg-warning text-dark text-uppercase fw-normal">{{ $enablePreview['status'] ?? '' }}</span>
                    </h5>
                    <button type="button" class="btn-close" wire:click="closeEnableModal" aria-label="{{ __('Close') }}"></button>
                </div>

                <form wire:submit.prevent="confirmEnableWithBridge">
                    <div class="modal-body py-3">
                        {{-- Customer & Billing Info Strip --}}
                        <div class="bg-light border rounded p-2 mb-3">
                            <div class="row g-2 small">
                                <div class="col-6 col-md-3">
                                    <div class="text-muted" style="font-size: 0.72rem;">{{ __('IP/Username:') }}</div>
                                    <div class="fw-semibold text-dark text-truncate" title="{{ ($enablePreview['router_name'] ?? '') . ' / ' . ($enablePreview['username'] ?? '') }}">
                                        @if(!empty($enablePreview['has_ppp']))
                                            {{ $enablePreview['username'] }}
                                        @else
                                            <span class="text-warning">{{ __('No PPPoE / IP Assigned') }}</span>
                                        @endif
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="text-muted" style="font-size: 0.72rem;">{{ __('Monthly Bill') }}</div>
                                    <div class="fw-semibold text-dark">
                                        {{ number_format($pRent, 2) }} {{ __('Tk') }}
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="text-muted" style="font-size: 0.72rem;">{{ __('Fixed Billing Day') }}</div>
                                    <div class="fw-semibold text-primary">
                                        {{ __('Day') }} {{ $enablePreview['cycle_day'] ?? '-' }} ({{ $pNextShort }})
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="text-muted" style="font-size: 0.72rem;">{{ __('Due / Advance') }}</div>
                                    <div class="fw-semibold">
                                        <span class="{{ $pPrevDue > 0 ? 'text-danger' : 'text-dark' }}">{{ number_format($pPrevDue, 0) }}</span>
                                        <span class="text-muted">/</span>
                                        <span class="text-success">{{ number_format($pAdvance, 0) }} {{ __('Tk') }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- Cycle Date & Auto Disable Settings --}}
                        <div class="row g-2 mb-3 align-items-end">
                            <div class="col-sm-5">
                                <label class="form-label small fw-semibold mb-1">{{ __('Auto Disable Date') }}</label>
                                <input type="date" wire:model.live="enableAutoDisableDate" class="form-control form-control-sm">
                                @error('enableAutoDisableDate') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label small fw-semibold mb-1">{{ __('Auto Disable Month') }}</label>
                                <select wire:model.live="enableAutoDisableMonth" class="form-select form-select-sm">
                                    <option value="0">{{ __('Current Month') }}</option>
                                    <option value="1">{{ __('1st Month') }}</option>
                                    <option value="2">{{ __('2nd Month') }}</option>
                                    <option value="3">{{ __('3rd Month') }}</option>
                                    <option value="4">{{ __('4th Month') }}</option>
                                    <option value="5">{{ __('5th Month') }}</option>
                                    <option value="6">{{ __('6th Month') }}</option>
                                    <option value="7">{{ __('7th Month') }}</option>
                                    <option value="8">{{ __('8th Month') }}</option>
                                    <option value="9">{{ __('9th Month') }}</option>
                                    <option value="10">{{ __('10th Month') }}</option>
                                    <option value="11">{{ __('11th Month') }}</option>
                                    <option value="12">{{ __('12th Month') }}</option>
                                </select>
                                @error('enableAutoDisableMonth') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                            </div>
                            <div class="col-sm-3">
                                <label class="form-label small fw-semibold mb-1 d-block">{{ __('Auto Disable') }}</label>
                                <input type="checkbox" class="btn-check" id="enableAutoDisableBtn" wire:model.live="enableAutoDisable" autocomplete="off">
                                <label class="btn btn-sm w-100 {{ $enableAutoDisable ? 'btn-success' : 'btn-outline-secondary' }}" for="enableAutoDisableBtn">
                                    <i class="bi {{ $enableAutoDisable ? 'bi-check-circle-fill' : 'bi-slash-circle' }} me-1"></i>{{ $enableAutoDisable ? __('On') : __('Off') }}
                                </label>
                            </div>
                        </div>

                        {{-- Billing Options (Bootstrap Radio Toggle Buttons Side-by-Side) --}}
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <span class="small fw-semibold text-dark">{{ __('Billing Option') }}</span>
                            <span class="small text-muted">
                                {{ __('Next Expire Date') }}: <strong class="text-primary">{{ $pResultExpire }}</strong>
                            </span>
                        </div>

                        <div class="row g-2 mb-3">
                            {{-- Option 1: Normal Enable --}}
                            <div class="{{ $pCanBridge ? 'col-md-4' : 'col-md-6' }}">
                                <input type="radio" class="btn-check" name="enableBridgeMode" id="enable_mode_skip" wire:model.live="enableBridgeMode" value="skip" autocomplete="off">
                                <label class="btn btn-outline-primary w-100 h-100 text-start p-2" for="enable_mode_skip">
                                    <div class="fw-semibold small">{{ __('Normal Enable') }}</div>
                                    <div class="fw-bold small">{{ number_format($pMonthlyTotal, 2) }} {{ __('Tk') }}</div>
                                    <div class="opacity-75" style="font-size: 0.72rem; line-height: 1.25;">
                                        {{ __('Regular monthly bill, no extra days charge.') }}
                                    </div>
                                </label>
                            </div>

                            @if($pCanBridge)
                                {{-- Option 2: Extra Days Only --}}
                                <div class="col-md-4">
                                    <input type="radio" class="btn-check" name="enableBridgeMode" id="enable_mode_bridge_only" wire:model.live="enableBridgeMode" value="bridge_only" autocomplete="off">
                                    <label class="btn btn-outline-success w-100 h-100 text-start p-2" for="enable_mode_bridge_only">
                                        <div class="fw-semibold small">{{ __('Extra Days Only') }}</div>
                                        <div class="fw-bold small">{{ number_format($pBridge, 2) }} {{ __('Tk') }}</div>
                                        <div class="opacity-75" style="font-size: 0.72rem; line-height: 1.25;">
                                            {{ $pGapDays }} {{ __('days') }} ({{ __('Next:') }} {{ $pNextShort }})
                                        </div>
                                    </label>
                                </div>

                                {{-- Option 3: Extra Days + Full Month --}}
                                <div class="col-md-4">
                                    <input type="radio" class="btn-check" name="enableBridgeMode" id="enable_mode_bridge_plus_month" wire:model.live="enableBridgeMode" value="bridge_plus_month" autocomplete="off">
                                    <label class="btn btn-outline-info w-100 h-100 text-start p-2" for="enable_mode_bridge_plus_month">
                                        <div class="fw-semibold small">{{ __('Extra + Full Month') }}</div>
                                        <div class="fw-bold small">{{ number_format($pBridge + $pMonthlyTotal, 2) }} {{ __('Tk') }}</div>
                                        <div class="opacity-75" style="font-size: 0.72rem; line-height: 1.25;">
                                            {{ $pGapDays }} {{ __('days') }} + 1 {{ __('mo') }} ({{ __('Exp:') }} {{ $pNextPlusShort }})
                                        </div>
                                    </label>
                                </div>
                            @else
                                <div class="col-md-6">
                                    <div class="border rounded p-2 h-100 bg-light d-flex align-items-center small text-muted">
                                        <i class="bi bi-info-circle text-primary me-2"></i>
                                        <span>{{ __('Today matches the cycle date (or rent is 0) — no extra days needed.') }}</span>
                                    </div>
                                </div>
                            @endif
                        </div>

                        {{-- Package, Monthly Bill, Extra Days & Cash Collection --}}
                        <div class="border rounded p-2 bg-light">
                            {{-- Package & Monthly Bill Row (Always Editable) --}}
                            <div class="row g-2 align-items-end">
                                <div class="col-sm-6">
                                    <label class="form-label small fw-semibold mb-1">{{ __('Package') }}</label>
                                    <select wire:model.live="enablePackageId" class="form-select form-select-sm">
                                        <option value="">{{ __('Select Package (Optional)') }}</option>
                                        @foreach($enablePackages as $pkg)
                                            <option value="{{ $pkg['id'] }}">
                                                {{ $pkg['package'] }} ({{ number_format($pkg['price'], 0) }} {{ __('Tk') }})
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('enablePackageId') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                </div>
                                <div class="col-sm-6">
                                    <label class="form-label small fw-semibold mb-1">{{ __('Monthly Bill') }}</label>
                                    <div class="input-group input-group-sm">
                                        <input type="number" min="0" step="0.01" wire:model.live="enableMonthlyRent" class="form-control fw-semibold">
                                        <span class="input-group-text">{{ __('Tk') }}</span>
                                    </div>
                                    @error('enableMonthlyRent') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                </div>
                            </div>

                            {{-- Extra Days Amount, Total & Cash Collection --}}
                            @if($pCanBridge && $enableBridgeMode !== 'skip')
                                <div class="row g-2 align-items-end mt-1 pt-2 border-top">
                                    <div class="col-sm-4">
                                        <label class="form-label small fw-semibold mb-1">
                                            {{ __('Extra Days Charge') }} ({{ $pGapDays }} {{ __('days') }})
                                        </label>
                                        <div class="input-group input-group-sm">
                                            <input type="number" min="0" step="0.01" wire:model.live="enableBridgeAmount" class="form-control">
                                            <span class="input-group-text">{{ __('Tk') }}</span>
                                            <button type="button" wire:click="resetEnableBridgeAmount" class="btn btn-outline-secondary" title="{{ __('Reset to auto-calculated amount') }}">
                                                <i class="bi bi-arrow-counterclockwise"></i>
                                            </button>
                                        </div>
                                        @error('enableBridgeAmount') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                    </div>

                                    <div class="col-sm-4">
                                        <label class="form-label small fw-semibold mb-1">
                                            {{ $enableBridgeMode === 'bridge_plus_month' ? __('Total (Extra + Month)') : __('Total (Extra Days)') }}
                                        </label>
                                        <div class="input-group input-group-sm">
                                            <input type="number" min="0" step="0.01" wire:model.live="enableTotalAmount" class="form-control fw-semibold">
                                            <span class="input-group-text">{{ __('Tk') }}</span>
                                        </div>
                                        @error('enableTotalAmount') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                    </div>

                                    <div class="col-sm-4">
                                        <label class="form-label small fw-semibold mb-1 d-block">{{ __('Collect Cash Now') }}</label>
                                        <input type="checkbox" class="btn-check" id="enableCollectNowBtn" wire:model.live="enableCollectNow" autocomplete="off">
                                        <label class="btn btn-sm w-100 {{ $enableCollectNow ? 'btn-success' : 'btn-outline-secondary' }}" for="enableCollectNowBtn">
                                            @if($enableCollectNow)
                                                <i class="bi bi-check-circle-fill me-1"></i>{{ number_format($pCollectAmount, 2) }} {{ __('Tk') }}
                                            @else
                                                <i class="bi bi-clock me-1"></i>{{ __('Add to due') }}
                                            @endif
                                        </label>
                                    </div>
                                </div>

                                {{-- Inline Summary Line --}}
                                <div class="border-top mt-2 pt-2 d-flex flex-wrap justify-content-between align-items-center gap-2 small">
                                    <div class="text-muted">
                                        <span>{{ __('Extra Days') }}: <strong class="text-dark">{{ number_format($pBridge, 2) }}</strong></span>
                                        @if($enableBridgeMode === 'bridge_plus_month')
                                            <span class="ms-2">+ {{ __('Full Month Bill') }}: <strong class="text-dark">{{ number_format($pMonthlyTotal, 2) }}</strong></span>
                                        @endif
                                        @if($pPrevDue > 0)
                                            <span class="ms-2">+ {{ __('Previous Due') }}: <strong class="text-danger">{{ number_format($pPrevDue, 2) }}</strong></span>
                                        @endif
                                        @if($pAdvance > 0)
                                            <span class="ms-2">− {{ __('Advance Credit') }}: <strong class="text-success">{{ number_format($pAdvance, 2) }}</strong></span>
                                        @endif
                                    </div>
                                    <div>
                                        <span class="text-muted me-1">{{ __('Total Payable') }}:</span>
                                        <strong class="text-success">{{ number_format($pPayableDisplay, 2) }} {{ __('Tk') }}</strong>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>

                    <div class="modal-footer py-2">
                        <button type="button" class="btn btn-sm btn-danger" wire:click="closeEnableModal">
                            {{ __('Close') }}
                        </button>
                        <button type="submit" class="btn btn-sm btn-success" wire:loading.attr="disabled">
                            <span wire:loading.remove wire:target="confirmEnableWithBridge">
                                @if($enableBridgeMode === 'skip')
                                    {{ __('Enable Customer') }}
                                @elseif($enableBridgeMode === 'bridge_only')
                                    {{ $enableCollectNow ? __('Collect & Enable') : __('Add Extra Days & Enable') }}
                                @else
                                    {{ $enableCollectNow ? __('Collect Full & Enable') : __('Bill Full & Enable') }}
                                @endif
                            </span>
                            <span wire:loading wire:target="confirmEnableWithBridge">
                                <span class="spinner-border spinner-border-sm me-1"></span> {{ __('Enabling...') }}
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endif
