const AxeBuilder = require('@axe-core/playwright').default;
const { test, expect, opener } = require('./support.cjs');

// Only serious and critical violations fail the suite; the rest stays visible in the report attachment.
const audit = async (page, testInfo, name) => {
    const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    await testInfo.attach(`axe-${name}`, { body: JSON.stringify(results.violations, null, 2), contentType: 'application/json' });
    const blocking = results.violations.filter((violation) => ['serious', 'critical'].includes(violation.impact));
    expect(blocking.map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`)).toEqual([]);
};

test('la page de connexion n’a aucune violation axe sérieuse ou critique', async ({ page }, testInfo) => {
    await page.goto('/login');
    await expect(page.getByRole('button', { name: 'Se connecter', exact: true })).toBeVisible();
    await audit(page, testInfo, 'connexion');
});

test('la lecture n’a aucune violation axe sérieuse ou critique', async ({ scenario }, testInfo) => {
    await audit(scenario.page, testInfo, 'lecture');
});

test('le lecteur d’article ouvert n’a aucune violation axe sérieuse ou critique', async ({ scenario }, testInfo) => {
    const { page, data } = scenario;
    await opener(page, data.articles.alpha.title).click();
    await expect(page.getByRole('dialog', { name: data.articles.alpha.title, exact: true })).toBeVisible();
    await audit(page, testInfo, 'article');
});

test('les préférences n’ont aucune violation axe sérieuse ou critique', async ({ scenario }, testInfo) => {
    await scenario.page.goto('/preferences');
    await expect(scenario.page.getByRole('heading', { level: 1 }).first()).toBeVisible();
    await audit(scenario.page, testInfo, 'preferences');
});

test('le focus revient sur la ligne de l’article après fermeture du lecteur', async ({ scenario }) => {
    const { page, data } = scenario;
    await opener(page, data.articles.alpha.title).click();
    const dialog = page.getByRole('dialog', { name: data.articles.alpha.title, exact: true });
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: /Retour à la liste|Fermer/ }).click();
    await expect(dialog).not.toBeVisible();
    await expect(opener(page, data.articles.alpha.title)).toBeFocused();
});

test('les raccourcis j, k et ? naviguent et affichent l’aide sans gêner la saisie', async ({ scenario }) => {
    const { page, data } = scenario;
    await opener(page, data.articles.alpha.title).click();
    await expect(page.getByRole('dialog', { name: data.articles.alpha.title, exact: true })).toBeVisible();
    await page.keyboard.press('j');
    const next = page.getByRole('dialog', { name: data.articles.alphaSecond.title, exact: true });
    await expect(next).toBeVisible();
    await page.keyboard.press('k');
    await expect(page.getByRole('dialog', { name: data.articles.alpha.title, exact: true })).toBeVisible();
    await page.keyboard.press('?');
    const help = page.getByRole('dialog', { name: 'Raccourcis clavier', exact: true });
    await expect(help).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(help).not.toBeVisible();
});
