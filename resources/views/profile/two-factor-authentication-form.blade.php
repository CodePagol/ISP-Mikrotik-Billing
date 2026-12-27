<div>
    <div class="prof-section-banner">
        <i class="bi bi-shield-check text-primary"></i> {{ __('Two-Factor Authentication') }}
    </div>

    <div class="mb-3">
        <h5 class="prof-text-dark fw-bold mb-1" style="font-size: 1rem; color: #1e293b;">
            {{ __('Add additional security to your account using two factor authentication.') }}
        </h5>
        <p class="prof-text-muted mb-3" style="font-size: 0.86rem; color: #64748b; line-height: 1.5;">
            {{ __('When two factor authentication is enabled, you will be prompted for a secure, random token during authentication. You may retrieve this token from your phone\'s Google Authenticator application.') }}
        </p>

        @if ($this->enabled)
            <div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 14px 16px; margin-bottom: 16px; display: flex; align-items: center; gap: 10px;">
                <i class="bi bi-check-circle-fill fs-4" style="color: #16a34a;"></i>
                <div>
                    <div style="font-weight: 700; color: #166534; font-size: 0.90rem;">
                        @if ($showingConfirmation)
                            {{ __('Finish enabling two factor authentication.') }}
                        @else
                            {{ __('You have enabled two factor authentication.') }}
                        @endif
                    </div>
                    <div style="font-size: 0.80rem; color: #15803d;">
                        {{ __('Your account is protected with two-factor authentication tokens.') }}
                    </div>
                </div>
            </div>
        @else
            <div style="background: #fefce8; border: 1px solid #fef08a; border-radius: 8px; padding: 14px 16px; margin-bottom: 16px; display: flex; align-items: center; gap: 10px;">
                <i class="bi bi-exclamation-triangle-fill fs-4" style="color: #ca8a04;"></i>
                <div>
                    <div style="font-weight: 700; color: #854d0e; font-size: 0.90rem;">{{ __('You have not enabled two factor authentication.') }}</div>
                    <div style="font-size: 0.80rem; color: #a16207;">{{ __('Enable two-factor authentication to add extra protection to your account.') }}</div>
                </div>
            </div>
        @endif

        @if ($this->enabled)
            @if ($showingQrCode)
                <div style="background: #f8fafc; border: 2px dashed #93c5fd; border-radius: 8px; padding: 18px; margin-bottom: 16px;">
                    <div class="fw-bold mb-2" style="color: #1e3a8a; font-size: 0.92rem;">
                        <i class="bi bi-qr-code me-1"></i> {{ __('Scan QR Code with Authenticator') }}
                    </div>
                    <p style="font-size: 0.84rem; color: #475569; margin-bottom: 14px;">
                        @if ($showingConfirmation)
                            {{ __('To finish enabling two factor authentication, scan the following QR code using your phone\'s authenticator application or enter the setup key and provide the generated OTP code.') }}
                        @else
                            {{ __('Two factor authentication is now enabled. Scan the following QR code using your phone\'s authenticator application or enter the setup key.') }}
                        @endif
                    </p>

                    <div class="d-flex flex-wrap gap-3 align-items-start">
                        <div class="bg-white p-2 rounded border shadow-sm d-inline-block">
                            {!! $this->user->twoFactorQrCodeSvg() !!}
                        </div>

                        <div class="flex-grow-1" style="min-width: 220px;">
                            <div class="mb-3">
                                <span style="font-size: 0.78rem; color: #64748b; font-weight: 700; text-transform: uppercase;">{{ __('Setup Key') }}:</span>
                                <div class="font-monospace bg-white border rounded p-2 mt-1 fw-bold text-dark text-break">
                                    {{ decrypt($this->user->two_factor_secret) }}
                                </div>
                            </div>

                            @if ($showingConfirmation)
                                <div>
                                    <label for="code" class="prof-form-label">{{ __('Code') }}</label>
                                    <input id="code" type="text" name="code" class="form-control prof-form-input text-center fw-bold" style="max-width: 220px; letter-spacing: 4px;" inputmode="numeric" autofocus autocomplete="one-time-code"
                                        wire:model="code"
                                        wire:keydown.enter="confirmTwoFactorAuthentication"
                                        placeholder="123456" />
                                    <x-input-error for="code" class="mt-1" />
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            @endif

            @if ($showingRecoveryCodes)
                <div class="prof-box-soft mb-3">
                    <div class="prof-text-dark fw-bold mb-1" style="font-size: 0.88rem; color: #1e293b;">
                        <i class="bi bi-key text-warning me-1"></i> {{ __('Emergency Recovery Codes') }}
                    </div>
                    <p class="prof-text-muted mb-3" style="font-size: 0.82rem; color: #64748b;">
                        {{ __('Store these recovery codes in a secure password manager. They can be used to recover access to your account if your two factor authentication device is lost.') }}
                    </p>

                    <div class="prof-recovery-grid">
                        @foreach (json_decode(decrypt($this->user->two_factor_recovery_codes), true) as $code)
                            <div class="prof-recovery-item">{{ $code }}</div>
                        @endforeach
                    </div>
                </div>
            @endif
        @endif

        <div class="d-flex flex-wrap gap-2 mt-3">
            @if (! $this->enabled)
                <x-confirms-password wire:then="enableTwoFactorAuthentication">
                    <button type="button" wire:loading.attr="disabled" class="prof-btn-primary">
                        <i class="bi bi-lock-fill"></i> {{ __('Enable Two-Factor Authentication') }}
                    </button>
                </x-confirms-password>
            @else
                @if ($showingRecoveryCodes)
                    <x-confirms-password wire:then="regenerateRecoveryCodes">
                        <button type="button" class="prof-btn-secondary">
                            <i class="bi bi-arrow-repeat"></i> {{ __('Regenerate Recovery Codes') }}
                        </button>
                    </x-confirms-password>
                @elseif ($showingConfirmation)
                    <x-confirms-password wire:then="confirmTwoFactorAuthentication">
                        <button type="button" wire:loading.attr="disabled" class="prof-btn-success">
                            <i class="bi bi-check-lg"></i> {{ __('Confirm') }}
                        </button>
                    </x-confirms-password>
                @else
                    <x-confirms-password wire:then="showRecoveryCodes">
                        <button type="button" class="prof-btn-secondary">
                            <i class="bi bi-eye"></i> {{ __('Show Recovery Codes') }}
                        </button>
                    </x-confirms-password>
                @endif

                @if ($showingConfirmation)
                    <x-confirms-password wire:then="disableTwoFactorAuthentication">
                        <button type="button" wire:loading.attr="disabled" class="prof-btn-secondary">
                            {{ __('Cancel') }}
                        </button>
                    </x-confirms-password>
                @else
                    <x-confirms-password wire:then="disableTwoFactorAuthentication">
                        <button type="button" wire:loading.attr="disabled" class="prof-btn-danger">
                            <i class="bi bi-slash-circle"></i> {{ __('Disable Two-Factor') }}
                        </button>
                    </x-confirms-password>
                @endif
            @endif
        </div>
    </div>
</div>
