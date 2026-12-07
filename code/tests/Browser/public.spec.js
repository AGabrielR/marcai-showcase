import { test, expect } from '@playwright/test'
import { central, tenant, watchForErrors, expectNoSideScroll, expectNothingTruncated, expectRendered } from './support.js'

test.describe('telas publicas', () => {
    test('a landing comercial abre inteira', async ({ page }) => {
        const errors = watchForErrors(page)

        await page.goto(central('/'), { waitUntil: 'networkidle' })
        await expectRendered(page)

        await expect(page.getByText('Marca aí que a gente cuida do resto.')).toBeVisible()
        expect(errors).toEqual([])
    })

    test('a landing nao rola para o lado no celular', async ({ page }) => {
        await page.setViewportSize({ width: 375, height: 812 })
        await page.goto(central('/'), { waitUntil: 'networkidle' })
        await expectNoSideScroll(page)
    })

    test('o assistente de agendamento chega ate os horarios', async ({ page }) => {
        const errors = watchForErrors(page)

        await page.setViewportSize({ width: 375, height: 812 })
        await page.goto(tenant('barbearia', '/'), { waitUntil: 'networkidle' })
        await expectRendered(page)

        const hasSlots = async () => /\b\d{2}:\d{2}\b/.test(await page.locator('main').innerText())

        const settled = () => expect(page.locator('main')).not.toContainText('Carregando', { timeout: 10000 })

        for (let step = 0; step < 6 && (await settled(), !(await hasSlots())); step++) {
            const option = page.locator('main button:not([disabled])').first()

            await expect(
                option,
                `o passo ${step + 1} do assistente nao ofereceu nenhuma opcao`
            ).toBeVisible()

            const before = await page.locator('main').innerText()

            await option.click()
            await expect.poll(() => page.locator('main').innerText(), { timeout: 10000 }).not.toBe(before)
            await page.waitForLoadState('networkidle')
        }

        expect(
            await hasSlots(),
            'o assistente nao chegou a oferecer horario nenhum — a agenda publica esta quebrada'
        ).toBe(true)

        expect(errors).toEqual([])
    })

    test('sem preferencia de profissional junta os horarios da equipe', async ({ page }) => {
        const errors = watchForErrors(page)

        await page.setViewportSize({ width: 375, height: 812 })
        await page.goto(tenant('barbearia', '/'), { waitUntil: 'networkidle' })

        const locations = page.getByRole('button', { name: /Unidade Centro/ })

        if (await locations.count()) {
            await locations.first().click()
        }

        await page.locator('[data-any-professional]').click()
        await page.locator('main button:not([disabled])').first().click()
        await expect(page.locator('main')).not.toContainText('Carregando', { timeout: 10000 })
        await page.locator('main .grid-cols-7 button:not([disabled])').first().click()
        await expect(page.locator('main')).toContainText(/\b\d{2}:\d{2}\b/, { timeout: 10000 })
        await expectNoSideScroll(page)

        expect(errors).toEqual([])
    })

    test('leitor de tela: o foco vai para o titulo de cada passo, o dia diz o dia da semana e a foto nao repete o nome', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 })
        await page.goto(tenant('barbearia', '/'), { waitUntil: 'networkidle' })

        const focusedTitle = () => page.evaluate(() => document.activeElement?.hasAttribute('data-step-title') && document.activeElement.tagName === 'H1')
        let checkedDay = false
        let checkedImage = false

        for (let step = 0; step < 6; step++) {
            const images = page.locator('main button img')

            if (!checkedImage && (await images.count()) > 0) {
                expect(await images.first().getAttribute('alt'), 'a foto repete o nome do servico para o leitor de tela').toBe('')
                checkedImage = true
            }

            const days = page.locator('main button[aria-label*=" de "]:not([disabled])')

            if (await days.count()) {
                expect(await days.first().getAttribute('aria-label')).toMatch(/^(domingo|segunda|terça|quarta|quinta|sexta|sábado), \d+ de [a-zç]+/)
                checkedDay = true
                break
            }

            await page.locator('main button:not([disabled])').first().click()
            await page.waitForTimeout(700)
            expect(await focusedTitle(), 'o foco nao foi para o titulo do passo').toBe(true)
        }

        expect(checkedDay, 'nao chegou ao calendario').toBe(true)
    })

    test('quem volta no mesmo aparelho repete o da ultima vez', async ({ page, browser }) => {
        const errors = watchForErrors(page)
        const name = `Fumaca ${Math.random().toString(36).slice(2, 7)}`
        const hasSlots = async () => /\b\d{2}:\d{2}\b/.test(await page.locator('main').innerText())
        const pickSlotAndContinue = async () => {
            await page.locator('main button:not([disabled])').filter({ hasText: /^\s*\d{2}:\d{2}\s*$/ }).first().click()
            await page.getByRole('button', { name: 'Continuar' }).click()
        }

        await page.setViewportSize({ width: 375, height: 812 })
        await page.goto(tenant('barbearia', '/'), { waitUntil: 'networkidle' })
        await expect(page.locator('[data-returning]')).toHaveCount(0)

        for (let step = 0; step < 6 && !(await hasSlots()); step++) {
            await page.locator('main button:not([disabled])').first().click()
            await page.waitForTimeout(700)
        }

        await pickSlotAndContinue()

        const service = (await page.locator('main section p.font-semibold').first().innerText()).trim()

        await page.locator('input[autocomplete="name"]').fill(name)
        await page.locator('input[autocomplete="tel"]').fill('67991234567')
        await page.getByRole('button', { name: 'Confirmar agendamento' }).click()

        await expect(page).toHaveURL(/\/agendamento\//)
        await expect(page.locator('[data-device-notice]')).toBeVisible()

        await page.goto(tenant('barbearia', '/'), { waitUntil: 'networkidle' })

        const shortcut = page.locator('[data-shortcut="last"]')

        await expect(shortcut, 'o aparelho que acabou de agendar nao foi reconhecido').toBeVisible()
        await expect(page.locator('[data-returning]')).toContainText(`Oi, ${name.split(' ')[0]}!`)
        await expect(shortcut).toContainText(service)

        await shortcut.click()
        await expect(page.getByText('Data', { exact: true }), 'o atalho nao levou direto para a escolha do dia').toBeVisible()

        await page.locator('main .grid button:not([disabled])').first().click()
        await expect.poll(hasSlots, { message: 'o atalho nao chegou a oferecer horario' }).toBe(true)
        await pickSlotAndContinue()

        await expect(page.locator('main section p.font-semibold').first()).toHaveText(service)
        await expect(page.locator('input[autocomplete="name"]')).toHaveValue(name)
        await expect(page.locator('input[autocomplete="tel"]')).toHaveValue('(67) 99123-4567')
        await expectNoSideScroll(page)

        const stranger = await browser.newContext({ viewport: { width: 375, height: 812 } })
        const other = await stranger.newPage()

        await other.goto(tenant('barbearia', '/'), { waitUntil: 'networkidle' })
        await expectRendered(other)
        await expect(other.locator('[data-returning]'), 'outro aparelho, sem cookie, viu o atalho').toHaveCount(0)
        await stranger.close()

        await page.goto(tenant('barbearia', '/'), { waitUntil: 'networkidle' })
        await page.locator('[data-forget-device]').click()
        await expect(page.locator('[data-returning]'), '"Nao e voce?" nao esqueceu o aparelho').toHaveCount(0)

        expect(errors).toEqual([])
    })

    for (const slug of ['barbearia', 'cookies']) {
        test(`a pagina publica de ${slug} nao corta nem rola para o lado em 320px`, async ({ page }) => {
            await page.setViewportSize({ width: 320, height: 700 })
            await page.goto(tenant(slug, '/'), { waitUntil: 'networkidle' })
            await expectRendered(page)
            await expectNoSideScroll(page)
            await expectNothingTruncated(page, `na pagina publica de ${slug} a 320px`)

            if (slug === 'barbearia') {
                await page.locator('main button:not([disabled])').first().click()
                await page.waitForTimeout(700)
                await expectNoSideScroll(page)
                await expectNothingTruncated(page, `no segundo passo de ${slug} a 320px`)
            }
        })
    }

    for (const mode of ['servicos', 'pedidos']) {
        for (const width of [375, 320]) {
            test(`o guia de ${mode} abre inteiro e nao corta nem rola em ${width}px`, async ({ page }) => {
                const errors = watchForErrors(page)

                await page.setViewportSize({ width, height: 812 })
                await page.goto(central(`/guia/${mode}`), { waitUntil: 'networkidle' })
                await expectRendered(page)

                expect(await page.locator('[data-guide-section]').count()).toBeGreaterThan(12)
                await expectNoSideScroll(page)
                await expectNothingTruncated(page)

                await page.locator('[data-guide-search]').fill('ferias')
                await expect(page.locator('[data-guide-results]')).toContainText('1 parte do guia')
                await expect(page.locator('[data-guide-section]')).toHaveCount(1)

                expect(errors).toEqual([])
            })
        }
    }

    test('o link de uma parte do guia abre direto nela', async ({ page }) => {
        await page.setViewportSize({ width: 375, height: 812 })
        await page.goto(central('/guia/servicos#assinaturas'), { waitUntil: 'networkidle' })

        await expect.poll(async () => Math.round((await page.locator('#assinaturas').boundingBox()).y), { timeout: 5000 }).toBeLessThan(120)
    })

    test('as paginas legais abrem nos dois contextos', async ({ page }) => {
        for (const url of [central('/termos'), central('/privacidade'), tenant('barbearia', '/privacidade')]) {
            const response = await page.goto(url, { waitUntil: 'networkidle' })
            expect(response.status(), `${url} respondeu ${response.status()}`).toBeLessThan(400)
            await expectRendered(page)
        }
    })
})
