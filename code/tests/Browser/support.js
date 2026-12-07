import { expect } from '@playwright/test'

export const PORT = process.env.MARCAI_PORT || '8081'
export const PASSWORD = 'password'

export function central(path = '') {
    return `http://localhost:${PORT}${path}`
}

export function tenant(slug, path = '') {
    return `http://${slug}.localhost:${PORT}${path}`
}

const ignoredMessages = [
    'WebSocket connection to',
    'favicon',
    'manifest.webmanifest',
    '[vite]',
]

export function watchForErrors(page) {
    const errors = []

    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`))
    page.on('console', (message) => {
        if (message.type() !== 'error') {
            return
        }

        const text = message.text()

        if (ignoredMessages.some((ignored) => text.includes(ignored))) {
            return
        }

        errors.push(`console: ${text}`)
    })

    return errors
}

export async function signIn(page, origin, login) {
    await page.goto(`${origin}/login`, { waitUntil: 'networkidle' })

    const field = page.locator('input[autocomplete="username"]')

    await field.waitFor({ state: 'visible', timeout: 30000 })
    await field.fill(login)
    await page.locator('input[autocomplete="current-password"]').fill(PASSWORD)
    await page.getByRole('button', { name: /entrar/i }).click()
    await expect(page).not.toHaveURL(/\/login/, { timeout: 15000 })
}

export async function expectRendered(page) {
    const body = await page.locator('#app').innerText()

    expect(
        body.trim().length,
        'a tela carregou mas nao renderizou conteudo nenhum (quebra de render do Vue)'
    ).toBeGreaterThan(80)
}

export async function expectNoSideScroll(page) {
    const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth
    )

    expect(overflow, 'a tela rola para o lado no celular').toBe(0)
}

export async function expectDrawerHidden(page) {
    const box = await page.locator('aside.dock').boundingBox()

    expect(box.x + box.width, 'a gaveta do menu fechada aparece na borda da tela').toBeLessThanOrEqual(0)
}

export async function collectTruncated(page) {
    return page.evaluate(() => {
        const found = []

        for (const element of document.querySelectorAll('body *')) {
            if (element.closest('[data-truncate-ok]') || ['INPUT', 'TEXTAREA', 'SELECT', 'OPTION'].includes(element.tagName)) {
                continue
            }

            const style = getComputedStyle(element)

            if (style.display === 'none' || style.visibility === 'hidden') {
                continue
            }

            const rect = element.getBoundingClientRect()

            if (rect.width === 0 || rect.height === 0) {
                continue
            }

            const ellipsis = style.textOverflow === 'ellipsis' && element.scrollWidth > element.clientWidth + 1
            const clamp = style.webkitLineClamp && style.webkitLineClamp !== 'none' && element.scrollHeight > element.clientHeight + 1
            const ownText = [...element.childNodes].some((node) => node.nodeType === Node.TEXT_NODE && node.textContent.trim() !== '')
            const spills = ownText
                && style.overflowX === 'visible'
                && style.display !== 'inline'
                && element.scrollWidth > element.clientWidth + 1

            if (ellipsis || clamp || spills) {
                const kind = spills ? 'transborda' : 'cortado'

                found.push(`${kind}: "${element.textContent.trim().replace(/\s+/g, ' ').slice(0, 80)}" <${element.tagName.toLowerCase()} class="${element.className}">`)
            }
        }

        return found
    })
}

export async function expectNothingTruncated(page, label = '') {
    const found = await collectTruncated(page)

    expect(found, `texto cortado ou transbordando ${label} (dado principal quebra linha; secundário cortado precisa de data-truncate-ok)`).toEqual([])
}

export async function visit(page, url, errors) {
    const response = await page.goto(url, { waitUntil: 'networkidle' })

    expect(response.status(), `${url} respondeu ${response.status()}`).toBeLessThan(400)
    await expectRendered(page)
    expect(errors, `erro de JavaScript em ${url}`).toEqual([])
}
