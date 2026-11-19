#!/usr/bin/env node
/**
 * Design adaptation, Phase 6: WCAG contrast of the theme's text / background
 * token pairs, in light and dark. Reads @cscro8/ui's tokens.css.
 *
 *   node scripts/token-contrast.cjs
 *
 * Text needs 4.5:1 (AA); icons, borders of controls and large text 3:1.
 */
const fs = require('fs');
const path = require('path');

const css = fs.readFileSync(path.resolve(__dirname, '../node_modules/@cscro8/ui/css/tokens.css'), 'utf8');

const block = (start) => {
    const at = css.indexOf(start);
    if (at < 0) throw new Error(`not found: ${start}`);
    let depth = 0;
    for (let i = css.indexOf('{', at); i < css.length; i++) {
        if (css[i] === '{') depth++;
        if (css[i] === '}' && --depth === 0) return css.slice(at, i);
    }
    throw new Error('unbalanced');
};
const vars = (text) => Object.fromEntries([...text.matchAll(/--color-([a-z0-9-]+):\s*([^;]+);/g)].map((m) => [m[1], m[2].trim()]));

const light = vars(block('@theme'));
const dark = { ...light, ...vars(block(":root[data-theme='dark']")) };

const resolve = (theme, name, seen = 0) => {
    const value = theme[name];
    if (!value || seen > 10) throw new Error(`unknown token ${name}`);
    const ref = value.match(/^var\(--color-([a-z0-9-]+)\)$/);
    return ref ? resolve(theme, ref[1], seen + 1) : value;
};
const rgb = (hex) => {
    const h = hex.replace('#', '');
    const full = h.length === 3 ? [...h].map((c) => c + c).join('') : h;
    return [0, 2, 4].map((i) => parseInt(full.slice(i, i + 2), 16) / 255);
};
const lum = (hex) => {
    const [r, g, b] = rgb(hex).map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};
const ratio = (a, b) => {
    const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p);
    return (x + 0.05) / (y + 0.05);
};

// [foreground, background, minimum] — the pairs the pages actually use.
const PAIRS = [
    ...['text', 'text-muted', 'link'].flatMap((fg) => ['surface', 'surface-muted'].map((bg) => [fg, bg, 4.5])),
    ['text', 'info-bg', 4.5], ['text-muted', 'info-bg', 4.5], ['link', 'info-bg', 4.5],
    ['success-fg', 'success-bg', 4.5], ['warning-fg', 'warning-bg', 4.5], ['danger-fg', 'danger-bg', 4.5], ['info-fg', 'info-bg', 4.5],
    ['success-fg', 'surface', 4.5], ['warning-fg', 'surface', 4.5], ['danger-fg', 'surface', 4.5],
    ['text', 'warning-bg', 4.5], ['text', 'success-bg', 4.5], ['text', 'danger-bg', 4.5],
    // White text on fills (buttons, chips, the sidebar).
    ...['primary', 'primary-hover', 'danger', 'success', 'warning', 'brand'].map((bg) => ['#ffffff', bg, 4.5]),
    // Non-text: control borders and focus rings.
    ['border-strong', 'surface', 3], ['border-strong', 'surface-muted', 3], ['focus-ring', 'surface', 3],
];

let failures = 0;
for (const [label, theme] of [['light', light], ['dark', dark]]) {
    console.log(`\n${label}`);
    for (const [fg, bg, min] of PAIRS) {
        const f = fg.startsWith('#') ? fg : resolve(theme, fg);
        const b = resolve(theme, bg);
        const r = ratio(f, b);
        const ok = r >= min;
        if (!ok) failures++;
        console.log(`  ${ok ? 'ok  ' : 'FAIL'} ${r.toFixed(2).padStart(5)}:1 (≥${min})  ${fg} on ${bg}`);
    }
}
console.log(`\n${failures} below the minimum.`);
process.exitCode = failures ? 1 : 0;
