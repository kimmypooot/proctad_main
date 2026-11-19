#!/usr/bin/env node
/**
 * Design adaptation, Phase 4: rewrite raw Tailwind colour classes in the
 * signed-in pages to the @cscro8/ui theme tokens, so they follow the light /
 * dark theme. Run from the project root:
 *
 *   node scripts/theme-sweep.cjs          # dry run: what would change
 *   node scripts/theme-sweep.cjs --write  # apply
 *
 * Bare `brand` / `accent` are the kit's own tokens and are never touched.
 * Variants (hover:, focus:, group-hover:, md: …) and opacity (/50) are kept.
 * Anything under `print:` is left alone — print must not change.
 *
 * Deliberately unmapped (stay the same in both themes, as in IMIS):
 *   - navy hero surfaces and their text: bg-brand-800/900/950, from/via/to-brand-7xx–9xx,
 *     text-brand-100/200/300 (always on navy);
 *   - text-white, border-white, black overlays, gold seal colours.
 * Never swept (physical renderings and fixed splash screens): ID cards, QR
 * codes, the navy sign-in/out splashes. See EXCLUDE.
 *
 * Phase 4 swept the signed-in pages; Phase 5 widened it to the public site and
 * the scanner, whose verdict colours are themed by hand in scanOutcome.js.
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '../resources/js');
const WRITE = process.argv.includes('--write');

const EXCLUDE = [
    /^Pages\/Dev\//, // already on tokens
    /^Components\/(MemberIdCard|OepIdCard|FlipCard|QrCode)\.vue$/, // printed cards
    /^Components\/(ImisSplash|AuthSplashOverlay)\.vue$/, // navy splash screens
    /^Pages\/Scanner\/Partials\/ScanVerdictOverlay\.vue$/, // drawn on the fixed verdict colour
    /^Components\/Shell\//, // already on tokens
];

/** utility-prefix → { colour-shade → token } */
const MAP = {
    text: {
        'slate-950': 'text', 'slate-900': 'text', 'slate-800': 'text', 'slate-700': 'text',
        'gray-900': 'text', 'gray-800': 'text', 'gray-700': 'text',
        'slate-600': 'text-muted', 'slate-500': 'text-muted', 'slate-400': 'text-muted',
        'gray-600': 'text-muted', 'gray-500': 'text-muted', 'gray-400': 'text-muted',
        // Not border-strong: that is a 3:1 colour for borders and icons, too faint for text.
        'slate-300': 'text-muted',
        'brand-500': 'link', 'brand-600': 'link', 'brand-700': 'link', 'brand-800': 'link', 'brand-900': 'link', 'brand-950': 'link',
        'accent-500': 'danger-fg', 'accent-600': 'danger-fg', 'accent-700': 'danger-fg', 'accent-800': 'danger-fg',
        'red-600': 'danger-fg', 'red-700': 'danger-fg', 'red-800': 'danger-fg', 'red-900': 'danger-fg',
        'rose-600': 'danger-fg', 'rose-700': 'danger-fg', 'rose-800': 'danger-fg',
        'amber-500': 'warning-fg', 'amber-600': 'warning-fg', 'amber-700': 'warning-fg', 'amber-800': 'warning-fg', 'amber-900': 'warning-fg', 'amber-950': 'warning-fg',
        'emerald-500': 'success-fg', 'emerald-600': 'success-fg', 'emerald-700': 'success-fg', 'emerald-800': 'success-fg', 'emerald-900': 'success-fg',
        'green-600': 'success-fg', 'green-700': 'success-fg',
        'sky-600': 'info-fg', 'sky-700': 'info-fg', 'sky-800': 'info-fg',
    },
    bg: {
        white: 'surface',
        'slate-50': 'surface-muted', 'slate-100': 'surface-muted', 'gray-50': 'surface-muted', 'gray-100': 'surface-muted',
        'slate-200': 'border', 'gray-200': 'border',
        'slate-300': 'border-strong', 'slate-400': 'border-strong',
        'brand-50': 'info-bg', 'brand-100': 'info-bg',
        'brand-500': 'primary', 'brand-600': 'primary',
        'brand-700': 'primary-hover',
        'amber-50': 'warning-bg', 'amber-100': 'warning-bg', 'amber-400': 'warning', 'amber-500': 'warning',
        'emerald-50': 'success-bg', 'emerald-100': 'success-bg', 'emerald-500': 'success', 'emerald-600': 'success',
        'accent-50': 'danger-bg', 'accent-100': 'danger-bg', 'red-50': 'danger-bg', 'rose-50': 'danger-bg',
        'accent-500': 'danger', 'accent-600': 'danger',
        'sky-50': 'info-bg',
    },
    border: {
        'slate-100': 'border', 'slate-200': 'border', 'gray-200': 'border', 'gray-100': 'border',
        'slate-300': 'border-strong', 'gray-300': 'border-strong',
        'brand-100': 'info-border', 'brand-200': 'info-border', 'brand-300': 'info-border',
        'brand-400': 'primary', 'brand-500': 'primary', 'brand-600': 'primary',
        'amber-200': 'warning-border', 'amber-300': 'warning-border',
        'emerald-200': 'success-border', 'emerald-300': 'success-border',
        'accent-200': 'danger-border', 'red-200': 'danger-border', 'rose-200': 'danger-border',
        'accent-400': 'danger', 'accent-500': 'danger',
        'sky-200': 'info-border',
    },
    divide: {
        'slate-100': 'border', 'slate-200': 'border', 'brand-100': 'info-border',
    },
    ring: {
        white: 'surface',
        'slate-100': 'border', 'slate-200': 'border',
        'brand-50': 'info-bg', 'brand-100': 'info-border', 'brand-200': 'info-border',
        'brand-500': 'focus-ring', 'brand-600': 'focus-ring',
    },
    accent: { 'brand-600': 'primary', 'accent-600': 'danger' },
    outline: { 'brand-600': 'focus-ring' },
    from: { white: 'surface', 'brand-50': 'info-bg' },
    to: { white: 'surface', 'brand-50': 'info-bg', 'brand-100': 'info-bg' },
    via: { white: 'surface' },
    placeholder: { 'slate-400': 'text-muted', 'slate-500': 'text-muted' },
    fill: { 'slate-200': 'border', 'slate-400': 'text-muted', 'brand-600': 'primary' },
    stroke: { 'slate-200': 'border', 'slate-400': 'text-muted', 'brand-600': 'primary' },
};

const PALETTE = 'slate|gray|zinc|neutral|stone|white|black|red|rose|amber|yellow|orange|emerald|green|teal|sky|blue|indigo|violet|purple|pink|cyan|lime|brand|accent|gold';
// (variants:)(utility)-(colour)(-shade)?(/opacity)?
const CLASS = new RegExp(
    String.raw`(?<![\w-])((?:[a-z0-9-]+:)*)(text|bg|border|divide|ring|accent|outline|from|to|via|placeholder|fill|stroke)-(${PALETTE})(?:-(\d{2,3}))?(\/\d{1,3})?(?![\w-])`,
    'g',
);

const files = [];
(function walk(dir) {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) walk(full);
        else if (entry.name.endsWith('.vue')) files.push(full);
    }
})(ROOT);

const changed = {};
const leftover = {};
let total = 0;

for (const file of files) {
    const rel = path.relative(ROOT, file).split(path.sep).join('/');
    if (EXCLUDE.some((rx) => rx.test(rel))) continue;

    const before = fs.readFileSync(file, 'utf8');
    let count = 0;
    const after = before.replace(CLASS, (match, variants, util, colour, shade, opacity = '') => {
        const key = shade ? `${colour}-${shade}` : colour;
        // Faint white (bg-white/10) is a highlight on navy, not a card surface.
        const tintOnNavy = colour === 'white' && opacity !== '' && Number(opacity.slice(1)) <= 30;
        const token = variants.includes('print:') || tintOnNavy ? undefined : MAP[util]?.[key];
        if (!token) {
            leftover[`${util}-${key}`] = (leftover[`${util}-${key}`] ?? 0) + 1;

            return match;
        }
        count++;

        return `${variants}${util}-${token}${opacity}`;
    });

    if (count) {
        changed[rel] = count;
        total += count;
        if (WRITE) fs.writeFileSync(file, after);
    }
}

console.log(`${WRITE ? 'Rewrote' : 'Would rewrite'} ${total} classes in ${Object.keys(changed).length} files.`);
console.log('Left as is:', Object.entries(leftover).sort((a, b) => b[1] - a[1]).map(([k, v]) => `${k}=${v}`).join(' ') || 'none');
