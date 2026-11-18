<script setup>
import { ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { useTheme } from '@/Composables/useTheme';

/*
 * A preview of the shared design system (@cscro8/ui) as PROCTAD receives it:
 * every token, in the light and dark themes, plus motion and the shared
 * utilities. Local development only (routes/web.php) — it is a review aid for
 * the IMIS design adaptation, not a page anyone uses.
 */
const { theme, themes, setTheme } = useTheme();

const surfaces = [
    ['bg-surface', 'surface'],
    ['bg-surface-muted', 'surface-muted'],
    ['bg-primary', 'primary'],
    ['bg-primary-hover', 'primary-hover'],
    ['bg-brand', 'brand'],
    ['bg-accent', 'accent (decoration)'],
    ['bg-border', 'border'],
    ['bg-border-strong', 'border-strong'],
];

// Spelled out in full: Tailwind only generates classes it can read in the source.
const feedback = [
    { tone: 'success', box: 'border-success-border bg-success-bg', fg: 'text-success-fg', fill: 'bg-success' },
    { tone: 'warning', box: 'border-warning-border bg-warning-bg', fg: 'text-warning-fg', fill: 'bg-warning' },
    { tone: 'danger', box: 'border-danger-border bg-danger-bg', fg: 'text-danger-fg', fill: 'bg-danger' },
    { tone: 'info', box: 'border-info-border bg-info-bg', fg: 'text-info-fg', fill: 'bg-info' },
];

const animations = [
    ['fade-in', 'animate-fade-in'], ['rise', 'animate-rise'], ['pop', 'animate-pop'],
    ['shake', 'animate-shake'], ['breathe', 'animate-breathe'], ['ping-soft', 'animate-ping-soft'],
];
const replayKey = ref(0);
const replay = () => replayKey.value++;
</script>

<template>
    <Head title="Design System" />

    <div class="min-h-screen bg-surface-muted text-text">
        <div class="mx-auto max-w-6xl space-y-8 px-4 py-8 sm:px-6 lg:px-8">
            <header class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-semibold">Design System</h1>
                    <p class="mt-1 text-sm text-text-muted">
                        @cscro8/ui as PROCTAD receives it — shared with IMIS. Local development only.
                    </p>
                </div>
                <div class="flex gap-1 rounded-lg border border-border bg-surface p-1" role="group" aria-label="Theme">
                    <button
                        v-for="choice in themes"
                        :key="choice"
                        type="button"
                        class="rounded-md px-3 py-1.5 text-sm capitalize transition-colors"
                        :class="theme === choice ? 'bg-primary text-white shadow-sheen' : 'text-text-muted hover:text-text'"
                        :aria-pressed="theme === choice"
                        @click="setTheme(choice)"
                    >
                        {{ choice }}
                    </button>
                </div>
            </header>

            <section class="rounded-lg border border-border bg-surface p-5">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-text-muted">Surfaces and brand</h2>
                <div class="stagger mt-4 grid gap-3 sm:grid-cols-4">
                    <div v-for="[cls, label] in surfaces" :key="cls" class="overflow-hidden rounded-lg border border-border">
                        <div class="h-14" :class="cls" />
                        <p class="px-3 py-2 text-compact">{{ label }}</p>
                    </div>
                </div>
            </section>

            <section class="rounded-lg border border-border bg-surface p-5">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-text-muted">Text</h2>
                <p class="mt-3 text-text">text-text — body copy and headings.</p>
                <p class="text-text-muted">text-text-muted — secondary copy, captions, table headers.</p>
                <p><a href="#" class="text-link underline">text-link — links</a></p>
                <p class="mt-2 text-2xs text-text-muted">text-2xs · dense captions</p>
                <p class="text-compact">text-compact · tables and menus</p>
                <p class="text-stat font-semibold">1,234 <span class="text-sm font-normal text-text-muted">text-stat</span></p>
            </section>

            <section class="rounded-lg border border-border bg-surface p-5">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-text-muted">Feedback</h2>
                <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div v-for="f in feedback" :key="f.tone" class="rounded-lg border p-3" :class="f.box">
                        <p class="font-semibold capitalize" :class="f.fg">{{ f.tone }}</p>
                        <p class="text-compact" :class="f.fg">-bg / -border / -fg</p>
                        <button type="button" class="ripple mt-3 rounded-md px-3 py-1.5 text-sm font-medium text-white shadow-sheen" :class="f.fill">
                            Fill
                        </button>
                    </div>
                </div>
            </section>

            <section class="rounded-lg border border-border bg-surface p-5">
                <div class="flex items-center justify-between">
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-text-muted">Motion</h2>
                    <button type="button" class="text-sm text-link underline" @click="replay">Replay</button>
                </div>
                <div :key="replayKey" class="mt-4 grid gap-3 sm:grid-cols-6">
                    <div v-for="[name, cls] in animations" :key="name" class="flex flex-col items-center gap-2">
                        <span class="h-10 w-10 rounded-lg bg-primary" :class="cls" />
                        <span class="text-2xs text-text-muted">{{ name }}</span>
                    </div>
                </div>
                <div class="mt-5 h-1 overflow-hidden rounded-full bg-border">
                    <div class="h-full w-1/3 animate-indeterminate rounded-full bg-primary" />
                </div>
            </section>

            <section class="grid gap-4 lg:grid-cols-2">
                <div class="rounded-lg border border-border bg-surface p-5">
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-text-muted">Form controls</h2>
                    <input type="text" placeholder="form-control" class="form-control mt-3 block w-full px-3 py-2">
                    <input type="text" value="aria-invalid" aria-invalid="true" class="form-control mt-3 block w-full px-3 py-2">
                    <select class="filter-control mt-3"><option>filter-control</option></select>
                </div>
                <div class="rounded-lg border border-border bg-surface p-5">
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-text-muted">Loading and cards</h2>
                    <div class="mt-3 space-y-2">
                        <div class="skeleton h-4 w-3/4" />
                        <div class="skeleton h-4 w-1/2" />
                    </div>
                    <a href="#" class="card-interactive mt-4 block rounded-lg border border-border bg-surface p-4">
                        <p class="font-medium">card-interactive</p>
                        <p class="text-compact text-text-muted">Hover: the border warms and the card rises 1px.</p>
                    </a>
                </div>
            </section>

            <section class="table-card">
                <table class="data-table" data-stack>
                    <thead><tr><th>PROCTAD ID</th><th>Name</th><th>Status</th></tr></thead>
                    <tbody>
                        <tr><td data-label="PROCTAD ID">PROCTAD-CSCRO8-2A90C</td><td data-label="Name">CRUZ, JUAN D.</td><td data-label="Status"><span class="rounded-full bg-success-bg px-2 py-0.5 text-2xs font-medium text-success-fg">Active</span></td></tr>
                        <tr data-selected><td data-label="PROCTAD ID">PROCTAD-CSCRO8-7K3PQ</td><td data-label="Name">REYES, ANA L.</td><td data-label="Status"><span class="rounded-full bg-warning-bg px-2 py-0.5 text-2xs font-medium text-warning-fg">Pending</span></td></tr>
                    </tbody>
                </table>
            </section>
        </div>
    </div>
</template>
