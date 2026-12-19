<script data-navigate-once data-cfasync="false" @if ($nonce) nonce="{{ $nonce }}" @endif>
    (() => {
        const components = @js($components)

        // Set while a modal is open (the last three only exist on Filament 3).
        const modals = ['mountedActions', 'mountedTableActions', 'mountedTableBulkAction', 'mountedFormComponentActions']

        // Component names waiting for a refresh.
        const pending = new Set()

        const flush = () => {
            if (document.hidden || ! window.Livewire) {
                return
            }

            for (const name of [...pending]) {
                const open = window.Livewire.getByName(name)

                // Don't re-render under an open modal: retried by the timer below.
                if (open.some((wire) => modals.some((property) => wire.$get(property)?.length))) {
                    continue
                }

                pending.delete(name)
                open.forEach((wire) => wire.$refresh())
            }
        }

        const listen = () => window.Echo
            .private(@js($channel))
            .listen(@js('.'.$event), ({ model }) => {
                (components[model] ?? []).forEach((name) => pending.add(name))
                flush()
            })

        window.Echo ? listen() : window.addEventListener('EchoLoaded', listen, { once: true })

        document.addEventListener('visibilitychange', flush)
        setInterval(flush, 5000)
    })()
</script>
