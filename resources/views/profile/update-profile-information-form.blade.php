<div>
    <div class="prof-section-banner">
        <i class="bi bi-pencil-square text-primary"></i> {{ __('Edit Personal Information') }}
    </div>

    <form wire:submit="updateProfileInformation">
        <!-- Profile Photo -->
        @if (Laravel\Jetstream\Jetstream::managesProfilePhotos())
            <div class="prof-box-dashed mb-4 d-flex align-items-center gap-3 flex-wrap" x-data="{photoName: null, photoPreview: null}">
                <input type="file" id="photo" class="d-none"
                    wire:model.live="photo"
                    x-ref="photo"
                    x-on:change="
                        photoName = $refs.photo.files[0].name;
                        const reader = new FileReader();
                        reader.onload = (e) => {
                            photoPreview = e.target.result;
                        };
                        reader.readAsDataURL($refs.photo.files[0]);
                    " />

                <!-- Current Profile Photo -->
                <div x-show="! photoPreview">
                    <img src="{{ $this->user->profile_photo_url }}" alt="{{ $this->user->name }}" style="width: 60px; height: 60px; border-radius: 50%; object-fit: cover; border: 2px solid #6CB5F0;">
                </div>

                <!-- New Profile Photo Preview -->
                <div x-show="photoPreview" style="display: none;">
                    <img :src="photoPreview" alt="Profile Photo Preview" class="profileImagePreview" style="width: 60px; height: 60px; border-radius: 50%; object-fit: cover; border: 2px solid #6CB5F0;" />
                </div>

                <div class="flex-grow-1">
                    <div class="prof-text-dark" style="font-weight: 700; font-size: 0.88rem; color: #1e293b;">{{ __('Change Profile Image') }}</div>
                    <div class="prof-text-muted mb-2" style="font-size: 0.78rem; color: #64748b;">{{ __('Update your account\'s profile photo (JPG, PNG, GIF, WEBP).') }}</div>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" x-on:click.prevent="$refs.photo.click()" style="display: inline-flex; align-items: center; gap: 5px; background: #2563eb; color: #ffffff; border: none; padding: 5px 12px; border-radius: 5px; font-weight: 600; font-size: 0.80rem; cursor: pointer;">
                            <i class="bi bi-upload"></i> {{ __('Select New Photo') }}
                        </button>

                        @if ($this->user->profile_photo_path)
                            <button type="button" wire:click="deleteProfilePhoto" style="display: inline-flex; align-items: center; gap: 5px; background: #ef4444; color: #ffffff; border: none; padding: 5px 12px; border-radius: 5px; font-weight: 600; font-size: 0.80rem; cursor: pointer;">
                                <i class="bi bi-trash"></i> {{ __('Remove Photo') }}
                            </button>
                        @endif
                    </div>
                    <x-input-error for="photo" class="mt-2" />
                </div>
            </div>
        @endif

        <div class="d-flex flex-column gap-2">
            <!-- Name -->
            <div class="row align-items-center mb-2">
                <label for="name" class="col-md-4 col-lg-3 col-form-label prof-form-label mb-md-0">{{ __('Name') }} <span class="text-danger">*</span></label>
                <div class="col-md-8 col-lg-9">
                    <input id="name" type="text" class="form-control prof-form-input" wire:model="state.name" required autocomplete="name" />
                    <x-input-error for="name" class="mt-1" />
                </div>
            </div>

            <!-- Email -->
            <div class="row align-items-center mb-2">
                <label for="email" class="col-md-4 col-lg-3 col-form-label prof-form-label mb-md-0">{{ __('Email') }} <span class="text-danger">*</span></label>
                <div class="col-md-8 col-lg-9">
                    <input id="email" type="email" class="form-control prof-form-input" wire:model="state.email" required autocomplete="username" />
                    <x-input-error for="email" class="mt-1" />

                    @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::emailVerification()) && ! $this->user->hasVerifiedEmail())
                        <small class="d-block mt-2 text-muted">
                            {{ __('Your email address is unverified.') }}
                            <a class="btn btn-link p-0 text-sm text-primary" wire:click.prevent="sendEmailVerification">
                                {{ __('Click here to re-send the verification email.') }}
                            </a>
                        </small>

                        @if ($this->verificationLinkSent)
                            <p class="mt-2 fw-semibold text-success small mb-0">
                                {{ __('A new verification link has been sent to your email address.') }}
                            </p>
                        @endif
                    @endif
                </div>
            </div>

            <!-- Mobile -->
            <div class="row align-items-center mb-2">
                <label for="mobile" class="col-md-4 col-lg-3 col-form-label prof-form-label mb-md-0">{{ __('Mobile') }}</label>
                <div class="col-md-8 col-lg-9">
                    <div wire:ignore>
                        <input id="mobile" type="text" class="form-control prof-form-input w-100" x-data="intlTelInput('state.mobile')" value="{{ $this->state['mobile'] ?? '' }}" autocomplete="tel" />
                    </div>
                    <x-input-error for="mobile" class="mt-1" />
                </div>
            </div>

            <!-- Address -->
            <div class="row align-items-start mb-2">
                <label for="address" class="col-md-4 col-lg-3 col-form-label prof-form-label mb-md-0">{{ __('Address') }}</label>
                <div class="col-md-8 col-lg-9">
                    <textarea id="address" class="form-control prof-form-input" wire:model="state.address" rows="3"></textarea>
                    <x-input-error for="address" class="mt-1" />
                </div>
            </div>

            <div class="row mt-2">
                <div class="col-md-8 col-lg-9 offset-md-4 offset-lg-3 d-flex align-items-center gap-3">
                    <button type="submit" wire:loading.attr="disabled" wire:target="photo" class="prof-btn-primary">
                        <i class="bi bi-check-lg"></i> {{ __('Save Changes') }}
                    </button>

                    <x-action-message class="text-success fw-semibold small" on="saved">
                        {{ __('Saved.') }}
                    </x-action-message>
                </div>
            </div>
        </div>
    </form>
</div>
