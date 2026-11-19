<script setup>
import { computed } from 'vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseCard from '@/Components/BaseCard.vue';
import BaseTable from '@/Components/BaseTable.vue';
import EmptyState from '@/Components/EmptyState.vue';

const props = defineProps({
    examination: { type: Object, required: true },
    assignments: { type: Array, required: true },
    can: { type: Object, required: true },
});

const groupColumns = [
    { label: 'Role Group' },
    { label: 'Total' },
    { label: 'Confirmed' },
    { label: 'Pending' },
    { label: 'Declined' },
    { label: 'No Venue Yet' },
];

const groups = computed(() => {
    const byGroup = new Map();

    for (const assignment of props.assignments) {
        const key = assignment.role_group_label;
        if (!byGroup.has(key)) {
            byGroup.set(key, { label: key, total: 0, confirmed: 0, pending: 0, declined: 0, unassignedVenue: 0 });
        }
        const bucket = byGroup.get(key);
        bucket.total += 1;
        if (assignment.status === 'confirmed') bucket.confirmed += 1;
        else if (assignment.status === 'declined') bucket.declined += 1;
        else bucket.pending += 1;
        if (!assignment.venue) bucket.unassignedVenue += 1;
    }

    return [...byGroup.values()];
});

const totals = computed(() => props.assignments.reduce(
    (acc, a) => {
        acc.total += 1;
        if (a.status === 'confirmed') acc.confirmed += 1;
        else if (a.status === 'declined') acc.declined += 1;
        else acc.pending += 1;
        if (!a.attended) acc.notYetAttended += 1;
        return acc;
    },
    { total: 0, confirmed: 0, pending: 0, declined: 0, notYetAttended: 0 },
));
</script>

<template>
    <BaseCard padding="none" class="p-5">
        <h2 class="text-base font-semibold text-text">Step 4 · Review Roster</h2>
        <p class="mt-1 text-sm text-text-muted">
            Read-only summary of who is assigned to this examination and their confirmation status.
        </p>

        <div v-if="assignments.length" class="mt-5 space-y-5">
            <!-- Overall totals -->
            <div class="grid gap-3 sm:grid-cols-4">
                <div class="rounded-lg border border-border bg-surface-muted/60 p-3">
                    <p class="text-xs font-medium uppercase tracking-wide text-text-muted">Total Assigned</p>
                    <p class="mt-1 text-xl font-bold text-text">{{ totals.total }}</p>
                </div>
                <div class="rounded-lg border border-success-border bg-success-bg p-3">
                    <p class="text-xs font-medium uppercase tracking-wide text-success-fg">Confirmed</p>
                    <p class="mt-1 text-xl font-bold text-success-fg">{{ totals.confirmed }}</p>
                </div>
                <div class="rounded-lg border border-warning-border bg-warning-bg p-3">
                    <p class="text-xs font-medium uppercase tracking-wide text-warning-fg">Pending</p>
                    <p class="mt-1 text-xl font-bold text-warning-fg">{{ totals.pending }}</p>
                </div>
                <div class="rounded-lg border border-danger-border bg-danger-bg p-3">
                    <p class="text-xs font-medium uppercase tracking-wide text-danger-fg">Declined</p>
                    <p class="mt-1 text-xl font-bold text-danger-fg">{{ totals.declined }}</p>
                </div>
            </div>

            <!-- Breakdown by role group -->
            <BaseTable :columns="groupColumns">
                <tr v-for="group in groups" :key="group.label" class="transition-colors hover:bg-info-bg/40">
                    <td class="px-3 py-2 font-medium text-text">{{ group.label }}</td>
                    <td class="px-3 py-2 text-text-muted">{{ group.total }}</td>
                    <td class="px-3 py-2">
                        <BaseBadge variant="success">{{ group.confirmed }}</BaseBadge>
                    </td>
                    <td class="px-3 py-2">
                        <BaseBadge variant="warning">{{ group.pending }}</BaseBadge>
                    </td>
                    <td class="px-3 py-2">
                        <BaseBadge :variant="group.declined ? 'accent' : 'neutral'">{{ group.declined }}</BaseBadge>
                    </td>
                    <td class="px-3 py-2 text-text-muted">
                        <span :class="group.unassignedVenue ? 'text-warning-fg' : 'text-text-muted'">
                            {{ group.unassignedVenue }}
                        </span>
                    </td>
                </tr>
            </BaseTable>

            <p v-if="totals.notYetAttended > 0" class="rounded-lg border border-border bg-surface-muted/60 px-3 py-2 text-sm text-text-muted">
                {{ totals.notYetAttended }} assignment{{ totals.notYetAttended === 1 ? '' : 's' }} not yet marked present on exam day.
            </p>

            <div v-if="can.assign" class="flex justify-end">
                <BaseButton :href="`/scanner?examination_id=${examination.id}`" variant="primary" size="sm" icon="qr-code">
                    Scan Attendance
                </BaseButton>
            </div>
        </div>

        <EmptyState
            v-else
            class="mt-5"
            icon="clipboard-check"
            title="No one assigned yet"
            description="Go back to Step 2 to assign PROCTAD members before reviewing the roster."
        />
    </BaseCard>
</template>
