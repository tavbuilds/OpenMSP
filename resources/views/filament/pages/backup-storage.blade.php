<x-filament-panels::page>
    <div class="omsp-stack">
        <p class="omsp-prose">
            {{ __('Backups of WordPress sites go to this server, each in its own restic repository. restic encrypts everything with AES-256 before it leaves OpenMSP, so the Storage Box only holds ciphertext. Show the recovery password once and keep it somewhere safe.') }}
        </p>

        @if ($status = $this->wordfenceStatus())
            <p class="omsp-prose">{{ $status }}</p>
        @endif

        <form wire:submit="save">
            {{ $this->form }}
        </form>

        <p class="omsp-prose" style="font-size: 0.8rem; opacity: 0.7;">
            {{ __('Vulnerability data provided by Wordfence Intelligence.') }}
        </p>
    </div>
</x-filament-panels::page>
