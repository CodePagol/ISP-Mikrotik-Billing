<div>
    <div class="prof-section-banner">
        <i class="bi bi-pc-display text-primary"></i> {{ __('Browser Sessions') }}
    </div>

    <div class="mb-3">
        <h5 class="prof-text-dark fw-bold mb-1" style="font-size: 1rem; color: #1e293b;">
            {{ __('Manage and log out your active sessions on other browsers and devices.') }}
        </h5>
        <p class="prof-text-muted mb-3" style="font-size: 0.86rem; color: #64748b; line-height: 1.5;">
            {{ __('If necessary, you may log out of all of your other browser sessions across all of your devices. Some of your recent sessions are listed below; however, this list may not be exhaustive. If you feel your account has been compromised, you should also update your password.') }}
        </p>

        @if (count($this->sessions) > 0)
            <div class="d-flex flex-column gap-1 mb-3">
                @foreach ($this->sessions as $session)
                    <div class="prof-session-item">
                        <div class="me-2" style="color: #64748b; line-height: 1;">
                            @if ($session->agent->isDesktop())
                                <i class="bi bi-display" style="font-size: 1rem;"></i>
                            @else
                                <i class="bi bi-phone" style="font-size: 1rem;"></i>
                            @endif
                        </div>

                        <div class="flex-grow-1 d-flex flex-wrap align-items-center justify-content-between gap-2">
                            <span class="prof-text-dark fw-semibold" style="font-size: 0.78rem; color: #1e293b;">
                                {{ $session->agent->platform() ? $session->agent->platform() : __('Unknown') }} - {{ $session->agent->browser() ? $session->agent->browser() : __('Unknown') }}
                            </span>
                            <span class="prof-text-muted" style="font-size: 0.72rem; color: #64748b;">
                                {{ $session->ip_address }} &bull;
                                @if ($session->is_current_device)
                                    <span style="color: #16a34a; font-weight: 700;">● {{ __('This device') }}</span>
                                @else
                                    <span>{{ __('Last active') }} {{ $session->last_active }}</span>
                                @endif
                            </span>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif

        <div class="d-flex align-items-center gap-3">
            <button type="button" wire:click="confirmLogout" wire:loading.attr="disabled" class="prof-btn-slate">
                <i class="bi bi-box-arrow-right"></i> {{ __('Log Out Other Browser Sessions') }}
            </button>

            <x-action-message class="text-success fw-semibold small" on="loggedOut">
                {{ __('Done.') }}
            </x-action-message>
        </div>

        <!-- Log Out Other Devices Confirmation Modal -->
        <x-dialog-modal wire:model.live="confirmingLogout">
            <x-slot name="title">
                {{ __('Log Out Other Browser Sessions') }}
            </x-slot>

            <x-slot name="content">
                {{ __('Please enter your password to confirm you would like to log out of your other browser sessions across all of your devices.') }}

                <div class="mt-4" x-data="{}" x-on:confirming-logout-other-browser-sessions.window="setTimeout(() => $refs.password.focus(), 250)">
                    <x-input type="password" class="mt-1 block w-3/4"
                                autocomplete="current-password"
                                placeholder="{{ __('Password') }}"
                                x-ref="password"
                                wire:model="password"
                                wire:keydown.enter="logoutOtherBrowserSessions" />

                    <x-input-error for="password" class="mt-2" />
                </div>
            </x-slot>

            <x-slot name="footer">
                <x-button-secondary wire:click="$toggle('confirmingLogout')" wire:loading.attr="disabled">
                    {{ __('Cancel') }}
                </x-button-secondary>

                <x-button-success class="ms-3"
                            wire:click="logoutOtherBrowserSessions"
                            wire:loading.attr="disabled">
                    {{ __('Log Out Other Browser Sessions') }}
                </x-button-success>
            </x-slot>
        </x-dialog-modal>
    </div>
</div>
