const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');

const css = fs.readFileSync('assets/styles/app.css', 'utf8');

const luminance = (hex) => {
    const channels = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255)
        .map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
    return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
};
const contrast = (a, b) => {
    const [high, low] = [luminance(a), luminance(b)].sort((x, y) => y - x);
    return (high + 0.05) / (low + 0.05);
};
const declarations = (block) => Object.fromEntries([...block.matchAll(/--([a-z-]+):\s*(#[0-9A-Fa-f]{6})/g)].map((m) => [m[1], m[2]]));

const surfaces = {
    light: declarations(css.match(/:root\s*{[^}]*}/)[0]),
    dark: declarations(css.match(/:root\[data-theme="dark"\]\s*{[^}]*}/)[0]),
};
const accents = {
    light: [...css.matchAll(/^:root\[data-accent="([a-z]+)"\]\s*{([^}]*)}/gm)].map((m) => [m[1], declarations(m[2])]),
    dark: [...css.matchAll(/^:root\[data-theme="dark"\]\[data-accent="([a-z]+)"\]\s*{([^}]*)}/gm)].map((m) => [m[1], declarations(m[2])]),
};

test('the ten accents are defined for both themes', () => {
    assert.equal(accents.light.length, 10);
    assert.equal(accents.dark.length, 10);
});

test('the system dark theme repeats the explicit dark accents', () => {
    const system = [...css.matchAll(/:root:not\(\[data-theme="light"\]\):not\(\[data-theme="dark"\]\)\[data-accent="([a-z]+)"\]\s*{([^}]*)}/g)]
        .map((m) => [m[1], declarations(m[2])]);
    assert.deepEqual(system, accents.dark);
});

for (const theme of ['light', 'dark']) {
    test(`accents reach WCAG AA contrast in the ${theme} theme`, () => {
        const failures = [];
        const palettes = [['default', { accent: surfaces[theme].accent, 'accent-soft': surfaces[theme]['accent-soft'], 'accent-foreground': surfaces[theme]['accent-foreground'] }], ...accents[theme]];
        for (const [name, accent] of palettes) {
            const checks = [
                ['accent on background', accent.accent, surfaces[theme].background],
                ['accent on surface', accent.accent, surfaces[theme].surface],
                ['accent on accent-soft', accent.accent, accent['accent-soft']],
                ['accent-foreground on accent', accent['accent-foreground'], accent.accent],
            ];
            for (const [label, foreground, background] of checks) {
                const ratio = contrast(foreground, background);
                if (ratio < 4.5) failures.push(`${theme}/${name}: ${label} = ${ratio.toFixed(2)}`);
            }
        }
        assert.deepEqual(failures, []);
    });
}
