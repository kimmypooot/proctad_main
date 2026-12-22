<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import CreateMemberModal from './Partials/CreateMemberModal.vue';
import ViewMemberModal from './Partials/ViewMemberModal.vue';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseCard from '@/Components/BaseCard.vue';
import BasePagination from '@/Components/BasePagination.vue';
import BaseTable from '@/Components/BaseTable.vue';
import DashboardPageHeader from '@/Components/DashboardPageHeader.vue';
import EmptyState from '@/Components/EmptyState.vue';
import SelectInput from '@/Components/SelectInput.vue';
import IconButton from '@/Components/IconButton.vue';
import TextInput from '@/Components/TextInput.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import { useToasts } from '@/Composables/useToasts';
import { messageFor, SessionExpiredError } from '@/Composables/useJsonFetch';

const props = defineProps({
    members: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    fieldOffices: { type: Array, default: null },
    statuses: { type: Array, required: true },
    /** ?view=<id> — open this member's detail modal on arrival. */
    viewMemberId: { type: Number, default: null },
    /** ?register=<user id> — open the create form seeded from that account. */
    registerAccountId: { type: Number, default: null },
    /** IMIS-cleared test administrators not in the registry: a count, and the list when asked for. */
    unregistered: { type: Object, default: () => ({ count: 0, people: [] }) },
    can: { type: Object, required: true },
});

const { push: pushToast } = useToasts();

const viewingMemberId = ref(props.viewMemberId);
const showMemberModal = ref(props.viewMemberId !== null);

const viewMember = (id) => {
    viewingMemberId.value = id;
    showMemberModal.value = true;
};

/*
 * Closing drops the deep-link parameter from the address bar, via replaceState
 * rather than a visit: reloading a page whose modal you have already dismissed
 * should not reopen it, and re-fetching the whole list to forget one query
 * parameter would throw away the filters and scroll position the modal was
 * opened over.
 */
const dropQueryParam = (name) => {
    const url = new URL(window.location.href);

    if (url.searchParams.has(name)) {
        url.searchParams.delete(name);
        window.history.replaceState(window.history.state, '', url);
    }
};

const closeMemberModal = () => {
    showMemberModal.value = false;
    dropQueryParam('view');
};

/* --- Create --- */
const registeringAccountId = ref(props.registerAccountId);
const showCreateModal = ref(props.registerAccountId !== null);

const openCreate = () => {
    registeringAccountId.value = null;
    showCreateModal.value = true;
};

const closeCreateModal = () => {
    showCreateModal.value = false;
    dropQueryParam('register');
};

// No toast here: store() redirects with a flash message, which DashboardLayout
// already turns into one. Raising a second would double it.
const onMemberCreated = () => {
    registeringAccountId.value = null;
};

const search = ref(props.filters.search ?? '');
const status = ref(props.filters.status ?? '');
const fieldOfficeId = ref(props.filters.field_office_id ?? '');
const loading = ref(false);

// The "cleared in IMIS, not registered yet" list is a view over the registry,
// not part of it, so it is toggled from a chip and kept in the address bar.
const showUnregistered = ref(new URLSearchParams(window.location.search).get('unregistered') === '1');

let debounce = null;

const applyFilters = () => {
    router.get('/members', {
        search: search.value || undefined,
        status: status.value || undefined,
        field_office_id: fieldOfficeId.value || undefined,
        unregistered: showUnregistered.value ? 1 : undefined,
    }, {
        preserveState: true,
        replace: true,
        only: ['members', 'filters', 'unregistered'],
        onStart: () => (loading.value = true),
        onFinish: () => (loading.value = false),
    });
};

watch(search, () => {
    clearTimeout(debounce);
    debounce = setTimeout(applyFilters, 350);
});
watch([status, fieldOfficeId], applyFilters);

const toggleUnregistered = () => {
    showUnregistered.value = !showUnregistered.value;
    applyFilters();
};

/* A cleared person who has already signed in has an account to register against,
 * exactly as the Users page does it. One who has not has nothing to link yet. */
const registerPerson = (person) => {
    registeringAccountId.value = person.user_id;
    showCreateModal.value = true;
};

/* Region-wide members have no single center; saying so beats a bare dash. */
const placeLabel = (member) => member.testing_center?.name
    ?? (member.region_wide ? 'Region-wide (Region VIII)' : '—');

// Bulk ID card download — selection resets whenever the underlying rows change
// (new filters/page) so a stale selection can't silently apply to a new list.
const selectedIds = ref([]);
watch(() => props.members.data, () => {
    selectedIds.value = [];
});

const allOnPageSelected = computed(() => (
    props.members.data.length > 0 && selectedIds.value.length === props.members.data.length
));

const toggleSelectAll = () => {
    selectedIds.value = allOnPageSelected.value ? [] : props.members.data.map((member) => member.id);
};

const toggleSelected = (id) => {
    const index = selectedIds.value.indexOf(id);
    if (index === -1) {
        selectedIds.value.push(id);
    } else {
        selectedIds.value.splice(index, 1);
    }
};

const downloadingIds = ref(false);

const readCookie = (name) => {
    const match = document.cookie.match(new RegExp(`(?:^|; )${name}=([^;]*)`));
    return match ? decodeURIComponent(match[1]) : null;
};

const downloadSelectedIdCards = async () => {
    if (!selectedIds.value.length || downloadingIds.value) return;

    downloadingIds.value = true;
    try {
        const response = await fetch('/members/id-cards/download-bulk', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/pdf',
                'X-XSRF-TOKEN': readCookie('XSRF-TOKEN'),
            },
            body: JSON.stringify({ ids: selectedIds.value }),
        });

        if (response.redirected) throw new SessionExpiredError();

        if (!response.ok) {
            // Surface the server's reason (e.g. the 200-per-batch cap) instead of
            // a generic failure, so the user knows to select fewer members.
            const message = response.headers.get('Content-Type')?.includes('application/json')
                ? (await response.json()).message
                : null;
            throw new Error(message || 'Download failed');
        }

        // Guard against a redirect-to-HTML being saved as a .pdf: fetch() follows
        // redirects transparently, so response.ok alone does not prove this is a PDF.
        if (!response.headers.get('Content-Type')?.includes('application/pdf')) {
            throw new Error('Download failed');
        }

        const blob = await response.blob();
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = 'proctad-ids-bulk.pdf';
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    } catch (error) {
        pushToast('error', messageFor(
            error,
            error.message && error.message !== 'Download failed'
                ? error.message
                : 'Could not download ID cards. Please try again.',
        ));
    } finally {
        downloadingIds.value = false;
    }
};
</script>

<template>
    <Head title="PROCTAD Members" />

    <DashboardLayout>
        <DashboardPageHeader title="PROCTAD Members" subtitle="Master registry of accredited test administrators.">
            <template v-if="can.create" #actions>
                <BaseButton variant="primary" size="sm" icon="user-plus" @click="openCreate">
                    Add Member
                </BaseButton>
            </template>
        </DashboardPageHeader>

        <!-- Filters -->
        <BaseCard padding="sm" class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <TextInput
                v-model="search"
                label="Search"
                placeholder="PROCTAD ID, name, or agency"
            />
            <SelectInput
                v-model="status"
                label="Status"
                placeholder="All statuses"
                :options="[{ value: '', label: 'All statuses' }, ...statuses]"
            />
            <SelectInput
                v-if="fieldOffices"
                v-model="fieldOfficeId"
                label="Field Office"
                placeholder="All field offices"
                :options="[{ value: '', label: 'All field offices' }, ...fieldOffices.map((fo) => ({ value: fo.id, label: fo.name }))]"
            />
        </BaseCard>

        <!-- People IMIS has cleared who are not in the registry yet -->
        <div v-if="unregistered.count > 0" class="mt-3">
            <button
                type="button"
                class="inline-flex items-center gap-2 rounded-full border px-3 py-1.5 text-xs font-medium transition-colors"
                :class="showUnregistered
                    ? 'border-info-border bg-info-bg text-link'
                    : 'border-info-border bg-info-bg text-link hover:bg-info-bg'"
                :aria-pressed="showUnregistered"
                @click="toggleUnregistered"
            >
                {{ unregistered.count }} cleared in IMIS, not registered yet
                <span v-if="showUnregistered" class="text-link">✕</span>
            </button>
        </div>

        <BaseCard v-if="showUnregistered && unregistered.people.length" padding="sm" class="mt-3">
            <p class="mb-3 max-w-3xl text-xs leading-relaxed text-text-muted">
                IMIS has given these employees the test administrator role, but they have no registry
                record, so no PROCTAD ID and no assignments. Someone who has signed in can be registered
                from here; the rest get an account the first time they open PROCTAD from IMIS.
            </p>
            <ul class="divide-y divide-border">
                <li v-for="person in unregistered.people" :key="person.key" class="flex items-center gap-3 py-2">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center overflow-hidden rounded-full bg-info-bg text-xs font-semibold text-link">
                        <UserAvatar :src="person.photo_url" :name="person.name" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-text" :title="person.name">{{ person.name }}</p>
                        <p class="truncate text-xs text-text-muted">
                            {{ [person.position, person.office_label].filter(Boolean).join(' · ') || person.email }}
                        </p>
                    </div>
                    <BaseBadge v-if="person.region_wide" variant="brand" class="hidden sm:inline-flex">Region-wide</BaseBadge>
                    <BaseBadge :variant="person.user_id ? 'warning' : 'neutral'">
                        {{ person.user_id ? 'Signed in, no record' : 'Not signed in yet' }}
                    </BaseBadge>
                    <IconButton
                        v-if="person.user_id && can.create"
                        icon="user-plus"
                        label="Register as test administrator"
                        @click="registerPerson(person)"
                    />
                </li>
            </ul>
        </BaseCard>

        <!-- Bulk actions -->
        <div
            v-if="selectedIds.length"
            class="mt-4 flex items-center justify-between rounded-xl border border-info-border bg-info-bg px-4 py-2.5"
        >
            <p class="text-sm font-medium text-link">{{ selectedIds.length }} member{{ selectedIds.length === 1 ? '' : 's' }} selected</p>
            <div class="flex items-center gap-2">
                <BaseButton variant="ghost" size="sm" @click="selectedIds = []">Clear</BaseButton>
                <BaseButton
                    variant="primary"
                    size="sm"
                    :loading="downloadingIds"
                    :disabled="downloadingIds"
                    @click="downloadSelectedIdCards" icon="identification"
                >
                    Download ID Cards
                </BaseButton>
            </div>
        </div>

        <!-- Results -->
        <BaseTable
            v-if="loading || members.data.length"
            class="mt-6"
            :loading="loading"
            :skeleton-columns="9"
        >
            <template #head>
                    <tr>
                        <th class="w-10 px-3 py-2">
                            <input
                                type="checkbox"
                                class="h-4 w-4 rounded border-border-strong text-link accent-primary"
                                :checked="allOnPageSelected"
                                aria-label="Select all members on this page"
                                @change="toggleSelectAll"
                            >
                        </th>
                        <th class="px-3 py-2">PROCTAD ID</th>
                        <th class="px-3 py-2">Name</th>
                        <th class="hidden px-3 py-2 md:table-cell">Type / Agency</th>
                        <th class="hidden px-3 py-2 sm:table-cell">Serves</th>
                        <th class="hidden px-3 py-2 xl:table-cell">Last Exam Served</th>
                        <th class="hidden px-3 py-2 xl:table-cell">Times Served</th>
                        <th class="hidden px-3 py-2 lg:table-cell">Rating</th>
                        <th class="px-3 py-2">Status</th>
                    </tr>
            </template>
                    <tr
                        v-for="member in members.data"
                        :key="member.id"
                        class="transition-colors hover:bg-info-bg/40"
                        :class="selectedIds.includes(member.id) && 'bg-info-bg/60'"
                    >
                        <td class="px-3 py-2">
                            <input
                                type="checkbox"
                                class="h-4 w-4 rounded border-border-strong text-link accent-primary"
                                :checked="selectedIds.includes(member.id)"
                                :aria-label="`Select ${member.name}`"
                                @change="toggleSelected(member.id)"
                            >
                        </td>
                        <td class="whitespace-nowrap px-3 py-2 font-mono text-xs font-semibold text-link">
                            <button @click="viewMember(member.id)" class="hover:underline">
                                {{ member.proctad_id }}
                            </button>
                        </td>
                        <td class="max-w-[16rem] px-3 py-2">
                            <div class="flex items-center gap-3">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center overflow-hidden rounded-full bg-info-bg text-xs font-semibold text-link">
                                    <UserAvatar :src="member.photo_url" :name="member.name" />
                                </span>
                                <div class="min-w-0">
                                    <button class="block max-w-full truncate text-left font-medium text-text hover:underline" :title="member.name" @click="viewMember(member.id)">
                                        {{ member.name }}
                                    </button>
                                    <p class="truncate text-xs font-normal text-text-muted" :title="member.email">{{ member.email }}</p>
                                    <p class="truncate text-xs font-normal text-text-muted sm:hidden">{{ placeLabel(member) }}</p>
                                </div>
                            </div>
                        </td>
                        <td class="hidden max-w-[14rem] px-3 py-2 md:table-cell">
                            <BaseBadge :variant="member.is_csc ? 'brand' : 'neutral'">{{ member.is_csc ? 'CSC employee' : 'External' }}</BaseBadge>
                            <p class="mt-1 truncate text-xs text-text-muted" :title="member.agency">{{ member.agency }}</p>
                        </td>
                        <td class="hidden max-w-[10rem] px-3 py-2 text-text-muted sm:table-cell" :title="member.field_office?.name ?? ''">
                            <p class="truncate">{{ placeLabel(member) }}</p>
                            <p v-if="member.needs_testing_center" class="text-xs text-warning-fg">Needs a testing center</p>
                            <p v-else class="truncate text-xs text-text-muted">{{ member.field_office?.name ?? '—' }}</p>
                        </td>
                        <td class="hidden px-3 py-2 xl:table-cell">
                            <template v-if="member.last_served">
                                <p class="text-text">{{ member.last_served.title }}</p>
                                <p class="text-xs text-text-muted">{{ member.last_served.date }}</p>
                            </template>
                            <span v-else class="text-text-muted">—</span>
                        </td>
                        <td class="hidden px-3 py-2 xl:table-cell">
                            <button v-if="member.times_served" class="text-link hover:underline" :aria-label="`Service history of ${member.name}`" @click="viewMember(member.id)">{{ member.times_served }}</button>
                            <span v-else class="text-text-muted">0</span>
                        </td>
                        <td class="hidden px-3 py-2 lg:table-cell">
                            <BaseBadge v-if="member.rating_label" :variant="member.rating_variant">{{ member.rating_label }}</BaseBadge>
                            <span v-else class="text-text-muted">—</span>
                        </td>
                        <td class="px-3 py-2">
                            <BaseBadge :variant="member.status_variant">{{ member.status_label }}</BaseBadge>
                        </td>
                    </tr>
        </BaseTable>

        <div v-else class="mt-6">
            <EmptyState
                icon="users"
                title="No members found"
                description="No PROCTAD members match your search or filters."
            />
        </div>

        <div class="mt-6">
            <BasePagination :links="members.links" />
        </div>
        <CreateMemberModal
            :show="showCreateModal"
            :account-id="registeringAccountId"
            @close="closeCreateModal"
            @saved="onMemberCreated"
        />

        <ViewMemberModal
            :show="showMemberModal"
            :member-id="viewingMemberId"
            @close="closeMemberModal"
        />
    </DashboardLayout>
</template>
