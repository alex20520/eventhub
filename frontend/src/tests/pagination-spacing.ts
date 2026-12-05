import { expect } from 'vitest'
import { page } from 'vitest/browser'

export async function expectPaginationSpacing(pagination: Element) {
    const original = { width: window.innerWidth, height: window.innerHeight }
    const content = pagination.previousElementSibling
    expect(content).not.toBeNull()

    try {
        for (const width of [390, 767, 768, 1280]) {
            await page.viewport(width, 900)
            expect(pagination.checkVisibility()).toBe(true)
            expect(
                pagination.getBoundingClientRect().top - content!.getBoundingClientRect().bottom,
            ).toBe(width < 768 ? 16 : 32)
        }
    } finally {
        await page.viewport(original.width, original.height)
    }
}
