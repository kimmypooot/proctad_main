<script setup>
import { Link } from '@inertiajs/vue3';

/**
 * The page footer in the shared IMIS look: the office and system on the left,
 * a row of quiet links on the right.
 */
defineProps({
    imisUrl: { type: String, default: null },
});

const year = new Date().getFullYear();
const linkClass = 'rounded-sm text-xs text-text-muted hover:text-link hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring';
</script>

<template>
    <footer class="mt-auto border-t border-border bg-surface">
        <div class="flex flex-col gap-3 px-4 py-4 sm:px-6 md:flex-row md:items-center md:justify-between lg:px-8">
            <p class="text-xs text-text-muted">
                &copy; {{ year }} Civil Service Commission Regional Office VIII
                <span class="whitespace-nowrap">· PROCTAD</span>
            </p>

            <nav aria-label="Footer" class="flex flex-wrap gap-x-5 gap-y-1">
                <Link href="/faqs" :class="linkClass">FAQs</Link>
                <Link href="/privacy-policy" :class="linkClass">Privacy notice</Link>
                <Link href="/terms-and-conditions" :class="linkClass">Terms and conditions</Link>
                <a v-if="imisUrl" :href="imisUrl" :class="linkClass">Back to IMIS</a>
            </nav>
        </div>
    </footer>
</template>
