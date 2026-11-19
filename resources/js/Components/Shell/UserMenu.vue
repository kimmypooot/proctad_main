<script setup>
import Dropdown from '@cscro8/ui/Components/UI/Dropdown.vue';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';
import UserAvatar from '@cscro8/ui/Components/UI/UserAvatar.vue';
import { useTheme } from '@/Composables/useTheme';

/**
 * The account menu in the shared IMIS look: avatar, name over role, and the
 * account's actions — switching between the staff console and "my PROCTAD"
 * for staff who also hold an accreditation, the way back to IMIS for those
 * who came from it, and signing out (confirmed by the layout).
 *
 * Appearance (light / dark / system) is offered only in local development
 * until the page sweep has moved every page onto the theme tokens; offered
 * earlier, dark would show half-converted pages.
 */
defineProps({
    user: { type: Object, required: true },
    roleLabel: { type: String, required: true },
    canSwitchWorkspace: { type: Boolean, default: false },
    inMemberWorkspace: { type: Boolean, default: false },
    imisUrl: { type: String, default: null },
});

const emit = defineEmits(['switch-workspace', 'sign-out']);

const { theme, setTheme } = useTheme();
const showAppearance = import.meta.env.DEV;
const themeOptions = [
    { value: 'light', label: 'Light', icon: 'sun' },
    { value: 'dark', label: 'Dark', icon: 'moon' },
    { value: 'system', label: 'System', icon: 'desktop' },
];

const itemClass = 'flex w-full items-center gap-2.5 px-3 py-2 text-left text-sm text-text hover:bg-surface-muted focus:bg-surface-muted focus:outline-none';
</script>

<template>
    <Dropdown align="right" panel-class="w-64 py-1">
        <template #trigger="{ open, toggle, setTrigger, panelId }">
            <button
                :ref="setTrigger"
                type="button"
                class="group flex items-center gap-2 rounded-md px-2 py-1.5 text-sm hover:bg-surface-muted focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring"
                :aria-label="`Account menu for ${user.name}`"
                :aria-expanded="open"
                :aria-controls="panelId"
                @click="toggle"
            >
                <UserAvatar :name="user.name" :photo-url="user.avatar_url ?? null" highlight />
                <span class="hidden flex-col whitespace-nowrap text-left leading-tight sm:flex">
                    <span class="font-semibold text-text">{{ user.name }}</span>
                    <span class="text-xs text-text-muted">{{ roleLabel }}</span>
                </span>
                <Icon name="chevronDown" size="sm" class="shrink-0 text-text-muted transition-transform duration-150" :class="{ 'rotate-180': open }" />
            </button>
        </template>

        <template #default="{ close }">
            <div class="border-b border-border px-3 py-2">
                <!-- The trigger already shows name and role from sm up. -->
                <div class="sm:hidden">
                    <p class="break-words text-sm font-semibold text-text">{{ user.name }}</p>
                    <p class="text-xs text-text-muted">{{ roleLabel }}</p>
                </div>
                <p class="break-all text-xs text-text-muted">{{ user.email }}</p>
            </div>

            <div v-if="canSwitchWorkspace || imisUrl" class="border-b border-border py-1">
                <button
                    v-if="canSwitchWorkspace"
                    type="button"
                    :class="itemClass"
                    @click="close(); emit('switch-workspace', inMemberWorkspace ? 'staff' : 'member')"
                >
                    <Icon :name="inMemberWorkspace ? 'building-office' : 'identification'" size="sm" class="text-text-muted" />
                    {{ inMemberWorkspace ? 'Back to staff console' : 'Switch to my PROCTAD' }}
                </button>
                <!-- Staff and CSC employees arrive from IMIS; give them the way back. -->
                <a v-if="imisUrl" :href="imisUrl" :class="itemClass" @click="close()">
                    <Icon name="arrowLeft" size="sm" class="text-text-muted" />
                    Back to IMIS
                </a>
            </div>

            <div v-if="showAppearance" class="border-b border-border px-3 py-2" role="group" aria-label="Appearance">
                <p class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-text-muted">Appearance <span class="normal-case">(preview)</span></p>
                <div class="grid grid-cols-3 gap-1 rounded-md bg-surface-muted p-1">
                    <button
                        v-for="option in themeOptions"
                        :key="option.value"
                        type="button"
                        class="flex items-center justify-center gap-1 rounded px-2 py-1 text-xs font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring"
                        :class="theme === option.value ? 'bg-surface text-link shadow-xs' : 'text-text-muted hover:text-text'"
                        :aria-pressed="theme === option.value"
                        @click="setTheme(option.value)"
                    >
                        <Icon :name="option.icon" size="sm" />
                        {{ option.label }}
                    </button>
                </div>
            </div>

            <div class="pt-1">
                <button type="button" :class="itemClass" @click="close(); emit('sign-out')">
                    <Icon name="logout" size="sm" class="text-text-muted" />
                    Sign out
                </button>
            </div>
        </template>
    </Dropdown>
</template>
