export async function copyText(text: string): Promise<void> {
    const previousFocus = document.activeElement

    if (typeof navigator.clipboard?.writeText === 'function') {
        try {
            await navigator.clipboard.writeText(text)
            return
        } catch {
            // Older browsers and HTTP deployments may only support a selection copy.
        }
    }

    const input = document.createElement('textarea')
    input.value = text
    input.readOnly = true
    input.tabIndex = -1
    input.setAttribute('aria-hidden', 'true')
    Object.assign(input.style, { position: 'fixed', top: '0', left: '0', opacity: '0' })
    document.body.append(input)

    try {
        input.select()
        input.setSelectionRange(0, text.length)

        // oxlint-disable-next-line typescript/no-deprecated -- HTTP contexts may lack Clipboard API.
        if (!document.execCommand('copy')) {
            throw new Error('Clipboard copy failed')
        }
    } finally {
        input.remove()

        if (previousFocus instanceof HTMLElement) {
            previousFocus.focus({ preventScroll: true })
        }
    }
}
