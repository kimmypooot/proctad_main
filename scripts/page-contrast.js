/**
 * Design adaptation, Phase 6: paste into the browser console (or run through
 * automation) on any page to list visible text below WCAG AA contrast.
 * Resolves the background by walking up to the first opaque ancestor and
 * blending translucent layers; skips text over images and gradients (reported
 * as "unknown" — check those by eye). Returns { checked, failures, unknown }.
 */
(() => {
    const parse = (c) => {
        const m = c.match(/rgba?\(([^)]+)\)/);
        if (!m) return null;
        const [r, g, b, a = 1] = m[1].split(/[ ,/]+/).filter(Boolean).map(Number);
        return [r, g, b, a];
    };
    // Computed colours may come back as oklab/color-mix; let the browser convert.
    const probe = document.createElement('canvas').getContext('2d');
    const toRgb = (c) => {
        const direct = parse(c);
        if (direct) return direct;
        probe.fillStyle = '#000';
        probe.fillStyle = c;
        probe.fillRect(0, 0, 1, 1);
        const d = probe.getImageData(0, 0, 1, 1).data;
        probe.clearRect(0, 0, 1, 1);
        return [d[0], d[1], d[2], d[3] / 255];
    };
    const blend = (top, under) => {
        const a = top[3];
        return [0, 1, 2].map((i) => top[i] * a + under[i] * (1 - a)).concat(1);
    };
    const lum = ([r, g, b]) => {
        const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; };
        return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
    };
    const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };

    const background = (el) => {
        const layers = [];
        for (let node = el; node; node = node.parentElement) {
            const s = getComputedStyle(node);
            if (s.backgroundImage !== 'none') return null;
            const bg = toRgb(s.backgroundColor);
            if (bg[3] > 0) layers.push(bg);
            if (bg[3] >= 1) break;
        }
        let out = [255, 255, 255, 1];
        if (layers.length && layers[layers.length - 1][3] >= 1) out = layers.pop();
        while (layers.length) out = blend(layers.pop(), out);
        return out;
    };

    const failures = [];
    let checked = 0;
    let unknown = 0;
    const seen = new Set();
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        const text = walker.currentNode.textContent.trim();
        const el = walker.currentNode.parentElement;
        if (!text || !el || seen.has(el)) continue;
        seen.add(el);
        const s = getComputedStyle(el);
        const rect = el.getBoundingClientRect();
        if (s.visibility === 'hidden' || s.display === 'none' || rect.width === 0 || rect.height === 0) continue;
        if (el.closest('[aria-hidden="true"], .sr-only, svg, [disabled], .opacity-50, .opacity-60, .opacity-70')) continue;
        if (Number(s.opacity) < 1) continue;
        const bg = background(el);
        if (!bg) { unknown++; continue; }
        const fg = blend(toRgb(s.color), bg);
        const size = parseFloat(s.fontSize);
        const bold = Number(s.fontWeight) >= 700;
        const min = size >= 24 || (bold && size >= 18.66) ? 3 : 4.5;
        const r = ratio(fg, bg);
        checked++;
        if (r < min) failures.push({ ratio: +r.toFixed(2), min, text: text.slice(0, 50), cls: el.className?.toString().slice(0, 120) });
    }
    return { checked, unknown, failures };
})();
