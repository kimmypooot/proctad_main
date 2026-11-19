<script setup>
import { computed } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import Dropdown from '@cscro8/ui/Components/UI/Dropdown.vue';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';

/**
 * The top-bar bell in the shared IMIS look: a count on the bell, a panel with
 * the latest notifications (unread ones tinted, with a dot), "Mark all as
 * read" and a way to the full list. The bell holds only the latest few, so
 * the last link is the only way into the history.
 *
 * `notifications` is the shared `{ unread_count, items }` prop; opening an
 * unread one marks it read first, then follows its link.
 */
const props = defineProps({
    notifications: { type: Object, required: true },
});

const count = computed(() => props.notifications.unread_count ?? 0);
const badge = computed(() => (count.value > 99 ? '99+' : String(count.value)));

// Each kind keeps its colour (an approval is green, a disapproval red); read ones go quiet.
const TONES = {
    brand: 'bg-info-bg text-link',
    accent: 'bg-danger-bg text-danger-fg',
    amber: 'bg-warning-bg text-warning-fg',
    emerald: 'bg-success-bg text-success-fg',
    slate: 'bg-surface-muted text-text-muted',
};
const chip = (item) => (item.read_at ? 'bg-surface-muted text-text-muted' : TONES[item.tone] ?? TONES.brand);

const open = (item, close) => {
    close();

    if (item.read_at) {
        if (item.url) router.visit(item.url);

        return;
    }

    router.post(`/notifications/${item.id}/read`, {}, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            if (item.url) router.visit(item.url);
        },
    });
};

const markAllRead = () => router.post('/notifications/read-all', {}, { preserveScroll: true, preserveState: true });
</script>

<template>
    <Dropdown align="right" panel-class="flex w-[22rem] max-w-[calc(100vw-1rem)] flex-col">
        <template #trigger="{ open: isOpen, toggle, setTrigger, panelId }">
            <button
                :ref="setTrigger"
                type="button"
                class="relative rounded-md p-2 text-text-muted hover:bg-surface-muted hover:text-text focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring"
                :class="{ 'bg-surface-muted text-text': isOpen }"
                :aria-label="count ? `Notifications, ${count} unread` : 'Notifications'"
                aria-haspopup="true"
                :aria-expanded="isOpen"
                :aria-controls="panelId"
                @click="toggle"
            >
                <Icon name="bell" size="md" />
                <span
                    v-if="count"
                    class="absolute -right-0.5 -top-0.5 min-w-[1.1rem] animate-pop rounded-full bg-danger px-1 text-center text-2xs font-bold leading-[1.1rem] text-white motion-reduce:animate-none"
                    aria-hidden="true"
                >{{ badge }}</span>
            </button>
        </template>

        <template #default="{ close }">
            <div class="flex shrink-0 items-center justify-between gap-3 border-b border-border px-3 py-2">
                <h2 class="flex items-center gap-2 text-compact font-semibold text-text">
                    Notifications
                    <span v-if="count" class="rounded-full bg-info-bg px-2 py-0.5 text-2xs font-medium text-link">{{ badge }} new</span>
                </h2>
                <button
                    v-if="count"
                    type="button"
                    class="rounded-sm text-xs text-link hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring"
                    @click="markAllRead"
                >Mark all as read</button>
            </div>

            <div class="max-h-96 min-h-0 flex-1 overflow-y-auto" aria-live="polite">
                <p v-if="!notifications.items?.length" class="px-3 py-6 text-center text-xs text-text-muted">You're all caught up.</p>
                <ul v-else class="divide-y divide-border">
                    <li v-for="item in notifications.items" :key="item.id">
                        <button
                            type="button"
                            class="flex w-full gap-3 px-3 py-3 text-left hover:bg-surface-muted focus:outline-none focus-visible:bg-surface-muted focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-focus-ring"
                            :class="item.read_at ? '' : 'bg-info-bg/40'"
                            @click="open(item, close)"
                        >
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full" :class="chip(item)" aria-hidden="true">
                                <Icon :name="item.icon ?? 'bell'" size="sm" />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="flex items-start justify-between gap-2">
                                    <span class="block text-compact leading-snug text-text" :class="item.read_at ? '' : 'font-semibold'">
                                        {{ item.title }}<span v-if="!item.read_at" class="sr-only"> (unread)</span>
                                    </span>
                                    <span v-if="!item.read_at" class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-primary" aria-hidden="true" />
                                </span>
                                <span class="line-clamp-2 block text-xs leading-snug text-text-muted">{{ item.body }}</span>
                                <span class="mt-0.5 block text-2xs text-text-muted">{{ item.created_at }}</span>
                            </span>
                        </button>
                    </li>
                </ul>
            </div>

            <Link
                href="/notifications"
                class="shrink-0 border-t border-border px-3 py-2 text-center text-xs font-medium text-link hover:bg-surface-muted focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-focus-ring"
                @click="close"
            >Show all notifications</Link>
        </template>
    </Dropdown>
</template>
