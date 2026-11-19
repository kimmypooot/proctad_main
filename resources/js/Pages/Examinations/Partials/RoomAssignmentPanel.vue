<script setup>
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AppIcon from '@/Components/AppIcon.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseCard from '@/Components/BaseCard.vue';
import BaseTable from '@/Components/BaseTable.vue';
import EmptyState from '@/Components/EmptyState.vue';
import SelectInput from '@/Components/SelectInput.vue';
import Tooltip from '@/Components/Tooltip.vue';

const props = defineProps({
    examination: { type: Object, required: true },
    venues: { type: Array, required: true },
    can: { type: Object, required: true },
    /** Grid columns, driven by which designations carry a room slot. */
    roomRoleFields: { type: Array, default: () => [] },
});

/**
 * A designation covering several rooms is anchored at the first room of each
 * group (see StaffingRandomizer) — only that row is editable, which the server
 * marks per slot.
 */
const slotFor = (room, key) => room.slots?.find((slot) => slot.key === key) ?? null;

const venuesWithRooms = computed(() => props.venues.filter((v) => v.rooms.length));

const venueFilter = ref('');
const statusFilter = ref('all');

const venueOptions = computed(() => [
    { value: '', label: 'All Venues' },
    ...venuesWithRooms.value.map((v) => ({ value: String(v.id), label: v.school_name })),
]);

const statusOptions = [
    { value: 'all', label: 'All Rooms' },
    { value: 'complete', label: 'Complete Only' },
    { value: 'incomplete', label: 'Incomplete Only' },
];

const filteredVenues = computed(() => venuesWithRooms.value.filter(
    (v) => !venueFilter.value || String(v.id) === venueFilter.value,
));

const roomsMatchingStatus = (venue) => venue.room_breakdown.filter((room) => (
    statusFilter.value === 'all' || (statusFilter.value === 'complete' ? room.complete : !room.complete)
));

const overallStats = computed(() => {
    const rooms = filteredVenues.value.flatMap((v) => v.room_breakdown);
    const complete = rooms.filter((r) => r.complete).length;
    return { total: rooms.length, complete, incomplete: rooms.length - complete };
});

const progressVariant = (venue) => {
    const ratio = venue.staffing.ratio;
    if (!venue.rooms_count || !ratio) return 'neutral';
    if (ratio >= 100) return 'success';
    if (ratio >= 50) return 'warning';
    return 'accent';
};

const exportUrl = computed(() => {
    const params = new URLSearchParams();
    if (venueFilter.value) params.set('venue_id', venueFilter.value);
    if (statusFilter.value !== 'all') params.set('status', statusFilter.value);
    const query = params.toString();
    return `/examinations/${props.examination.id}/room-assignments/export${query ? `?${query}` : ''}`;
});

/* --- Inline assign / unassign directly from the breakdown table --- */
const canEditField = (room, fieldKey) => slotFor(room, fieldKey)?.editable ?? false;

const assignRoomForm = useForm({ exam_room_id: null });
const savingCell = ref(null);

const assignToRoom = (room, fieldKey, assignmentId) => {
    if (!assignmentId) return;
    savingCell.value = `${room.id}:${fieldKey}`;
    assignRoomForm
        .transform(() => ({ exam_room_id: room.id }))
        .patch(`/assignments/${assignmentId}/room`, { preserveScroll: true, onFinish: () => (savingCell.value = null) });
};

const clearRoom = (room, fieldKey) => {
    const assignmentId = slotFor(room, fieldKey)?.assignment_id;
    if (!assignmentId) return;
    savingCell.value = `${room.id}:${fieldKey}`;
    assignRoomForm
        .transform(() => ({ exam_room_id: null }))
        .patch(`/assignments/${assignmentId}/room`, { preserveScroll: true, onFinish: () => (savingCell.value = null) });
};
</script>

<template>
    <div class="space-y-6">
        <BaseCard padding="none" class="p-5">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 class="text-base font-semibold text-text">Step 3 · Assign Rooms</h2>
                    <p class="mt-1 text-sm text-text-muted">
                        Assign an unassigned Proctor, Room Examiner, or Supervising Examiner directly from the breakdown
                        below, or open a school's Exam Rooms workspace to generate rooms, override designations, or
                        auto-assign staffing in bulk.
                    </p>
                </div>
                <BaseButton v-if="venuesWithRooms.length" :href="exportUrl" external variant="secondary" size="sm" icon="arrow-down-tray">
                    Export to Excel
                </BaseButton>
            </div>
        </BaseCard>

        <template v-if="venuesWithRooms.length">
            <BaseCard padding="none" class="p-4">
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_auto]">
                    <SelectInput v-model="venueFilter" label="Venue" placeholder="All Venues" :options="venueOptions" />
                    <SelectInput v-model="statusFilter" label="Room Status" placeholder="All Rooms" :options="statusOptions" />
                    <div class="flex items-end gap-2 pb-0.5">
                        <div class="min-w-[4.5rem] rounded-lg border border-success-border bg-success-bg px-3 py-2 text-center">
                            <p class="text-lg font-bold text-success-fg">{{ overallStats.complete }}</p>
                            <p class="text-[11px] font-medium uppercase tracking-wide text-success-fg">Complete</p>
                        </div>
                        <div class="min-w-[4.5rem] rounded-lg border border-warning-border bg-warning-bg px-3 py-2 text-center">
                            <p class="text-lg font-bold text-warning-fg">{{ overallStats.incomplete }}</p>
                            <p class="text-[11px] font-medium uppercase tracking-wide text-warning-fg">Incomplete</p>
                        </div>
                    </div>
                </div>
            </BaseCard>

            <div v-for="venue in filteredVenues" :key="venue.id" class="overflow-hidden rounded-xl border border-border bg-surface">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-border p-4">
                    <div class="min-w-0">
                        <p class="truncate font-semibold text-text">{{ venue.school_name }}</p>
                        <p class="text-xs text-text-muted">{{ venue.rooms_count }} room(s)<template v-if="venue.municipality"> · {{ venue.municipality }}</template></p>
                    </div>
                    <div class="flex items-center gap-2">
                        <BaseBadge :variant="progressVariant(venue)" size="xs">
                            {{ venue.staffing.assigned_total }} / {{ venue.staffing.required_total }} staffed
                        </BaseBadge>
                        <BaseButton :href="`/venues/${venue.id}/rooms`" variant="outline" size="sm">
                            Manage Rooms
                            <AppIcon name="arrow-right" class="h-4 w-4" />
                        </BaseButton>
                    </div>
                </div>

                <BaseTable v-if="roomsMatchingStatus(venue).length" bare>
                    <template #head>
                            <tr>
                                <th class="px-3 py-2">Room</th>
                                <th class="hidden px-3 py-2 sm:table-cell">Designation</th>
                                <th v-for="field in roomRoleFields" :key="field.key" class="px-3 py-2">
                                    <span class="inline-flex items-center gap-1">
                                        {{ field.label }}
                                        <Tooltip
                                            v-if="field.is_anchored"
                                            wrap
                                            :text="`One ${field.label} covers a group of up to ${field.rooms_per_slot} rooms. Only the group's first (‘anchor’) room is editable here — the others display the same name, read-only.`"
                                        >
                                            <AppIcon name="information-circle" class="h-3.5 w-3.5 cursor-help text-text-muted hover:text-text-muted" />
                                        </Tooltip>
                                    </span>
                                </th>
                                <th class="px-3 py-2 text-center">
                                    <span class="inline-flex items-center gap-1">
                                        Status
                                        <Tooltip wrap :text="`Complete means this room has every staffing designation filled: ${roomRoleFields.map((f) => f.label).join(', ')}.`">
                                            <AppIcon name="information-circle" class="h-3.5 w-3.5 cursor-help text-text-muted hover:text-text-muted" />
                                        </Tooltip>
                                    </span>
                                </th>
                            </tr>
                    </template>

                            <tr
                                v-for="room in roomsMatchingStatus(venue)"
                                :key="room.id"
                                class="transition-colors hover:bg-info-bg/40"
                                :class="!room.complete && 'bg-warning-bg/30'"
                            >
                                <td class="whitespace-nowrap px-3 py-2 font-medium text-text">{{ room.room_number }}</td>
                                <td class="hidden px-3 py-2 text-text-muted sm:table-cell">{{ room.designation ?? '—' }}</td>

                                <td v-for="field in roomRoleFields" :key="field.key" class="max-w-[10rem] px-3 py-2">
                                    <div v-if="slotFor(room, field.key)?.member_name" class="flex items-center gap-1.5">
                                        <span class="truncate text-text" :title="slotFor(room, field.key)?.member_name">{{ slotFor(room, field.key)?.member_name }}</span>
                                        <button
                                            v-if="can.assign && canEditField(room, field.key)"
                                            type="button"
                                            class="-my-1 inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-text-muted transition-colors hover:bg-danger-bg hover:text-danger-fg disabled:pointer-events-none disabled:opacity-40"
                                            :disabled="savingCell === `${room.id}:${field.key}`"
                                            :aria-label="`Unassign ${slotFor(room, field.key)?.member_name} as ${field.label}`"
                                            @click="clearRoom(room, field.key)"
                                        >
                                            <AppIcon name="x-mark" class="h-3.5 w-3.5" />
                                        </button>
                                    </div>
                                    <select
                                        v-else-if="can.assign && canEditField(room, field.key) && venue.unassigned_pool[field.key]?.length"
                                        class="w-full max-w-[9.5rem] rounded-md border border-border-strong bg-surface px-2 py-1 text-xs text-text focus:border-primary focus:outline-none focus:ring-1 focus:ring-info-border disabled:opacity-50"
                                        :disabled="savingCell === `${room.id}:${field.key}`"
                                        @change="assignToRoom(room, field.key, $event.target.value); $event.target.value = ''"
                                    >
                                        <option value="" disabled selected>Assign…</option>
                                        <option v-for="opt in venue.unassigned_pool[field.key]" :key="opt.id" :value="opt.id">{{ opt.name }}</option>
                                    </select>
                                    <span v-else class="font-medium text-warning-fg">Unassigned</span>
                                </td>

                                <td class="px-3 py-2 text-center">
                                    <BaseBadge :variant="room.complete ? 'success' : 'warning'" size="xs">
                                        {{ room.complete ? 'Complete' : 'Incomplete' }}
                                    </BaseBadge>
                                </td>
                            </tr>
                </BaseTable>
                <p v-else class="px-4 py-6 text-center text-sm text-text-muted">
                    No rooms match the current status filter.
                </p>
            </div>
        </template>

        <EmptyState
            v-else
            icon="building-office"
            title="No rooms to staff yet"
            description="Go back to Step 1 and generate rooms for at least one school before assigning room staffing."
        />
    </div>
</template>
