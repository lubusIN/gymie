const pending = new Map()

function hasErrors($wire, path) {
    return $wire.$errors.keys().some((key) => key.startsWith(path + '.'))
}

function schedule(id, job) {
    clearTimeout(job.timer)

    if (job.inFlight || !job.paths.size) return

    job.timer = setTimeout(() => {
        pending.delete(id)

        if (job.$wire.$el.isConnected && [...job.paths].some((path) => hasErrors(job.$wire, path))) {
            job.$wire.$refresh().catch(() => {})
        }
    }, 400)
}

window.gymieSyncInvalidForm = ($wire, path) => {
    const id = $wire.$id
    const job = pending.get(id) ?? { $wire, paths: new Set(), inFlight: 0, syncing: 0 }

    if (job.syncing || !hasErrors($wire, path)) return

    pending.set(id, job)
    job.paths.add(path)
    schedule(id, job)
}

document.addEventListener('livewire:init', () => {
    Livewire.interceptMessage(({ message, onSend, onSuccess, onFinish }) => {
        const { $wire } = message.component
        const id = $wire.$id
        let job
        let syncing = false

        onSend(() => {
            job = pending.get(id) ?? { $wire, paths: new Set(), inFlight: 0, syncing: 0 }
            pending.set(id, job)
            // The outgoing message already carries edits made before it was sent.
            clearTimeout(job.timer)
            job.paths.clear()
            job.inFlight++
        })

        onSuccess(() => {
            if (!job) return

            syncing = true
            job.syncing++
        })

        onFinish(() => {
            if (!job) return

            job.inFlight--
            if (syncing) job.syncing--

            if (!job.inFlight && !job.paths.size) {
                pending.delete(id)
                return
            }

            schedule(id, job)
        })
    })
})
