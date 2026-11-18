<script setup>
import { Link } from '@inertiajs/vue3';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';

/**
 * Laravel's numbered pagination in the shared kit's look (@cscro8/ui
 * Pagination): bordered buttons on the surface that warm to the brand on
 * hover and press in, the current page filled. PROCTAD keeps Laravel's
 * `links[]` (the kit's own Pagination takes prev/next URLs); the classes are
 * the kit's, in the same idle/current split.
 */
defineProps({
    /** Laravel paginator links: [{ url, label, active }] */
    links: { type: Array, required: true },
});

const clean = (label) => label.replace(/&laquo;|&raquo;/g, '').trim();

const PAGER = 'inline-flex min-h-10 min-w-10 items-center justify-center rounded-md border px-3 py-1.5 text-sm font-medium transition duration-150 active:scale-95 focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring sm:min-h-9 sm:min-w-9';
const IDLE = 'border-border bg-surface text-text hover:border-primary/40 hover:bg-info-bg hover:text-link';
const CURRENT = 'border-primary bg-primary text-white';
const UNAVAILABLE = 'cursor-not-allowed border-border bg-surface text-text-muted opacity-50';
</script>

<template>
    <nav v-if="links.length > 3" aria-label="Pagination" class="flex flex-wrap items-center justify-center gap-1">
        <template v-for="(link, index) in links" :key="index">
            <span v-if="!link.url" :class="[PAGER, UNAVAILABLE]" aria-disabled="true">
                <Icon v-if="index === 0" name="chevronLeft" size="sm" />
                <Icon v-else-if="index === links.length - 1" name="chevronRight" size="sm" />
                <span v-else>{{ clean(link.label) }}</span>
            </span>
            <Link
                v-else
                :href="link.url"
                :class="[PAGER, link.active ? CURRENT : IDLE]"
                :aria-current="link.active ? 'page' : undefined"
            >
                <Icon v-if="index === 0" name="chevronLeft" size="sm" />
                <Icon v-else-if="index === links.length - 1" name="chevronRight" size="sm" />
                <span v-else>{{ clean(link.label) }}</span>
            </Link>
        </template>
    </nav>
</template>
