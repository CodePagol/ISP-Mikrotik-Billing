<div>
    <div class="prof-section-banner">
        <i class="bi bi-lock-fill text-primary"></i> {{ __('Change Security Password') }}
    </div>

    <p class="prof-text-muted mb-3" style="font-size: 0.85rem; color: #64748b;">
        {{ __('Ensure your account is using a long, random password to stay secure.') }}
    </p>

    <form wire:submit="updatePassword">
        <div class="d-flex flex-column gap-2">
            <div class="row align-items-center mb-2">
                <label for="current_password" class="col-md-4 col-lg-3 col-form-label prof-form-label mb-md-0">{{ __('Current Password') }} <span class="text-danger">*</span></label>
                <div class="col-md-8 col-lg-9">
                    <input id="current_password" type="password" class="form-control prof-form-input" wire:model="state.current_password" autocomplete="current-password" placeholder="{{ __('Enter your current password') }}" />
                    <x-input-error for="current_password" class="mt-1" />
                </div>
            </div>

            <div class="row align-items-center mb-2">
                <label for="password" class="col-md-4 col-lg-3 col-form-label prof-form-label mb-md-0">{{ __('New Password') }} <span class="text-danger">*</span></label>
                <div class="col-md-8 col-lg-9">
                    <input id="password" type="password" class="form-control prof-form-input" wire:model="state.password" autocomplete="new-password" placeholder="{{ __('Enter new password') }}" />
                    <x-input-error for="password" class="mt-1" />
                </div>
            </div>

            <div class="row align-items-center mb-2">
                <label for="password_confirmation" class="col-md-4 col-lg-3 col-form-label prof-form-label mb-md-0">{{ __('Confirm Password') }} <span class="text-danger">*</span></label>
                <div class="col-md-8 col-lg-9">
                    <input id="password_confirmation" type="password" class="form-control prof-form-input" wire:model="state.password_confirmation" autocomplete="new-password" placeholder="{{ __('Re-enter new password') }}" />
                    <x-input-error for="password_confirmation" class="mt-1" />
                </div>
            </div>

            <div class="row mt-2">
                <div class="col-md-8 col-lg-9 offset-md-4 offset-lg-3 d-flex align-items-center gap-3">
                    <button type="submit" class="prof-btn-primary">
                        <i class="bi bi-key"></i> {{ __('Change Password') }}
                    </button>

                    <x-action-message class="text-success fw-semibold small" on="saved">
                        {{ __('Saved.') }}
                    </x-action-message>
                </div>
            </div>
        </div>
    </form>
</div>
