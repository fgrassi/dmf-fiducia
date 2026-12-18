{{-- Tempo restante da sessão (inatividade): renova com o uso, clique renova na hora e ao zerar volta para o login. O prazo vale para todas as abas. --}}
<div
    x-data="{
        timeout: {{ (int) config('session.lifetime') * 60 }},
        warning: 300,
        key: 'dmf_session_expires_at',
        remaining: 0,
        lastPing: 0,
        expiresAt() {
            return parseInt(localStorage.getItem(this.key)) || 0
        },
        renewLocal() {
            localStorage.setItem(this.key, Date.now() + this.timeout * 1000)
        },
        async ping(force = false) {
            if (! force && Date.now() - this.lastPing < 60000) return

            this.lastPing = Date.now()

            const response = await fetch('{{ route('session.keep-alive') }}', { headers: { Accept: 'application/json' }, cache: 'no-store' })

            if (response.ok) this.renewLocal()
            else if (response.status === 401) window.location.reload()
        },
        tick() {
            this.remaining = Math.ceil((this.expiresAt() - Date.now()) / 1000)

            if (this.remaining <= 0) window.location.reload()
        },
        format() {
            const s = Math.max(this.remaining, 0)
            const p = (n) => String(n).padStart(2, '0')

            return p(Math.floor(s / 3600)) + ':' + p(Math.floor((s % 3600) / 60)) + ':' + p(s % 60)
        },
    }"
    x-init="renewLocal(); tick(); setInterval(() => tick(), 1000)"
    x-on:click.document="ping()"
    x-on:keydown.document="ping()"
    style="display: flex; align-items: center; white-space: nowrap;"
>
    <button
        type="button"
        title="Tempo restante da sessão. Clique para renovar."
        x-on:click.stop="ping(true)"
        x-bind:style="{ color: remaining <= 60 ? 'var(--danger-600)' : (remaining <= warning ? 'var(--warning-600)' : '') }"
        style="display: inline-flex; flex-direction: row; align-items: center; gap: 0.375rem; padding: 0 0.5rem; font-size: 0.875rem; font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap;"
        class="text-gray-500 dark:text-gray-400"
    >
        <x-filament::icon icon="heroicon-o-clock" style="width: 1.25rem; height: 1.25rem; flex: none;" />
        <span x-text="format()">--:--:--</span>
    </button>
</div>
