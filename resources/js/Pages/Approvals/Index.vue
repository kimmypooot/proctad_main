<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import AppIcon from '@/Components/AppIcon.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseCard from '@/Components/BaseCard.vue';
import BaseModal from '@/Components/BaseModal.vue';
import BasePagination from '@/Components/BasePagination.vue';
import BaseTable from '@/Components/BaseTable.vue';
import DashboardPageHeader from '@/Components/DashboardPageHeader.vue';
import EmptyState from '@/Components/EmptyState.vue';
import IconButton from '@/Components/IconButton.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatCard from '@/Components/StatCard.vue';
import TextArea from '@/Components/TextArea.vue';
import TextInput from '@/Components/TextInput.vue';

const props = defineProps({
    /** Paginated: the queue can hold thousands (an imported backlog). */
    pending: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    stats: { type: Object, required: true },
    releasing: { type: Number, default: 0 },
    types: { type: Array, required: true },
    testingCenters: { type: Array, default: null },
});

const rows = computed(() => props.pending.data);

/* --- Filters (server-side) --- */
const search = ref(props.filters.search ?? '');
const typeFilter = ref(props.filters.type ?? '');
const testingCenterFilter = ref(props.filters.testing_center_id ? String(props.filters.testing_center_id) : '');
const loading = ref(false);

const filterParams = () => ({
    search: search.value || undefined,
    type: typeFilter.value || undefined,
    testing_center_id: testingCenterFilter.value || undefined,
});

const applyFilters = () => {
    clearSelection();
    router.get('/approvals', filterParams(), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['pending', 'filters'],
        onStart: () => (loading.value = true),
        onFinish: () => (loading.value = false),
    });
};

let debounce = null;
const onSearchInput = () => {
    clearTimeout(debounce);
    debounce = setTimeout(applyFilters, 350);
};

const hasActiveFilters = computed(() => !!(search.value || typeFilter.value || testingCenterFilter.value));
const resetFilters = () => {
    search.value = '';
    typeFilter.value = '';
    testingCenterFilter.value = '';
    applyFilters();
};

const waitingVariant = (days) => (days >= 5 ? 'warning' : days >= 2 ? 'brand' : 'neutral');

/* --- Bulk selection --- */
// A Set: each row asks "is this one ticked?" on every render, which an array
// answered by scanning the whole selection.
const selected = ref(new Set());
// Every request matching the filters, across all pages — not just the ticked rows.
const allMatching = ref(false);
const selectedCount = computed(() => (allMatching.value ? props.pending.total : selected.value.size));

const allOnPageSelected = computed(() => rows.value.length > 0 && rows.value.every((c) => selected.value.has(c.id)));

const toggleSelectPage = () => {
    allMatching.value = false;
    const next = new Set(selected.value);
    rows.value.forEach((c) => (allOnPageSelected.value ? next.delete(c.id) : next.add(c.id)));
    selected.value = next;
};

const toggleOne = (id) => {
    allMatching.value = false;
    const next = new Set(selected.value);
    next.has(id) ? next.delete(id) : next.add(id);
    selected.value = next;
};

function clearSelection() {
    selected.value = new Set();
    allMatching.value = false;
}

/** What a bulk action covers: the ticked rows, or every match of the filters. */
const bulkPayload = () => (allMatching.value
    ? { all_matching: true, ...filterParams() }
    : { certificate_ids: [...selected.value] });

/* --- PDF preview --- */
const previewing = ref(null);
const openPreview = (certificate) => (previewing.value = certificate);

/* --- Single approve/disapprove --- */
const approving = ref(null);
const approveForm = useForm({});

const openApprove = (certificate) => (approving.value = certificate);

const forget = (id) => {
    const next = new Set(selected.value);
    next.delete(id);
    selected.value = next;
};

const confirmApprove = () => approveForm.post(`/certificates/${approving.value.id}/approve`, {
    preserveScroll: true,
    onSuccess: () => {
        forget(approving.value.id);
        approving.value = null;
    },
});

const disapproving = ref(null);
const disapproveForm = useForm({ remarks: '' });

const openDisapprove = (certificate) => {
    disapproving.value = certificate;
    disapproveForm.reset();
    disapproveForm.clearErrors();
};

const confirmDisapprove = () => disapproveForm.post(`/certificates/${disapproving.value.id}/disapprove`, {
    preserveScroll: true,
    onSuccess: () => {
        forget(disapproving.value.id);
        disapproving.value = null;
    },
});

/* --- Bulk approve/disapprove --- */
const showBulkApprove = ref(false);
const bulkApproveForm = useForm({});

const confirmBulkApprove = () => {
    bulkApproveForm
        .transform(() => bulkPayload())
        .post('/certificates/bulk-approve', {
            preserveScroll: true,
            onSuccess: () => {
                clearSelection();
                showBulkApprove.value = false;
            },
        });
};

const showBulkDisapprove = ref(false);
const bulkDisapproveForm = useForm({ remarks: '' });

const openBulkDisapprove = () => {
    showBulkDisapprove.value = true;
    bulkDisapproveForm.reset();
    bulkDisapproveForm.clearErrors();
};

const confirmBulkDisapprove = () => {
    bulkDisapproveForm
        .transform((data) => ({ ...bulkPayload(), remarks: data.remarks }))
        .post('/certificates/bulk-disapprove', {
            preserveScroll: true,
            onSuccess: () => {
                clearSelection();
                showBulkDisapprove.value = false;
            },
        });
};
</script>

<template>
    <Head title="Approvals" />

    <DashboardLayout>
        <DashboardPageHeader
            title="Pending Approvals"
            subtitle="Certificate and Designation Order requests awaiting your decision — oldest first."
        />

        <div v-if="releasing" class="mt-6 flex items-center gap-2 rounded-lg border border-success-border bg-success-bg px-4 py-3 text-sm text-success-fg" role="status">
            <AppIcon name="clock" class="h-4 w-4 shrink-0" />
            {{ releasing }} approved certificate(s) are being released and emailed in the background.
        </div>

        <template v-if="stats.total">
            <!-- Stats -->
            <div class="mt-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard compact label="Total Pending" :value="stats.total" icon="clipboard-check" />
                <StatCard
                    compact
                    label="Longest Waiting"
                    :value="`${Math.floor(Number(stats.oldest_waiting_days))} ${Math.floor(Number(stats.oldest_waiting_days)) === 1 ? 'day' : 'days'}`"
                    icon="clock"
                    :accent="stats.oldest_waiting_days >= 5 ? 'amber' : 'brand'"
                />
                <StatCard
                    v-for="type in stats.by_type"
                    :key="type.value"
                    compact
                    :label="type.label"
                    :value="type.count"
                    icon="document-check"
                    accent="emerald"
                />
            </div>

            <!-- Filters -->
            <BaseCard padding="sm" class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <TextInput v-model="search" label="Search" placeholder="Member name or PROCTAD ID" @input="onSearchInput" />
                <SelectInput
                    v-model="typeFilter"
                    label="Type"
                    placeholder="All types"
                    :options="[{ value: '', label: 'All types' }, ...types]"
                    @update:model-value="applyFilters"
                />
                <SelectInput
                    v-if="testingCenters"
                    v-model="testingCenterFilter"
                    label="Testing Center"
                    placeholder="All testing centers"
                    :options="[{ value: '', label: 'All testing centers' }, ...testingCenters.map((tc) => ({ value: String(tc.id), label: tc.name }))]"
                    @update:model-value="applyFilters"
                />
            </BaseCard>
            <div v-if="hasActiveFilters" class="mt-2 flex items-center justify-between text-sm text-text-muted">
                <span>{{ pending.total }} of {{ stats.total }} request(s) match</span>
                <BaseButton variant="link" size="sm" @click="resetFilters">Clear filters</BaseButton>
            </div>

            <!-- Offer the whole match once the page is ticked: an imported backlog
                 runs to thousands, and approving it page by page is not workable. -->
            <div
                v-if="allOnPageSelected && pending.total > rows.length && !allMatching"
                class="mt-4 rounded-lg border border-border bg-surface px-4 py-2 text-center text-sm text-text-muted"
            >
                All {{ rows.length }} on this page are selected.
                <BaseButton variant="link" size="sm" @click="allMatching = true">
                    Select all {{ pending.total }} matching request(s)
                </BaseButton>
            </div>

            <!-- Bulk action bar -->
            <div v-if="selectedCount" class="sticky top-2 z-10 mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-info-border bg-info-bg px-4 py-3 shadow-sm">
                <p class="text-sm font-medium text-link">
                    {{ selectedCount }} request(s) selected<span v-if="allMatching"> — every match across all pages</span>
                </p>
                <div class="flex flex-wrap gap-2">
                    <BaseButton variant="outline" size="sm" @click="clearSelection">Clear</BaseButton>
                    <BaseButton variant="outline" size="sm" @click="openBulkDisapprove">
                        Disapprove Selected
                    </BaseButton>
                    <BaseButton variant="primary" size="sm" @click="showBulkApprove = true" icon="check-circle">
                        Approve & Release Selected
                    </BaseButton>
                </div>
            </div>

            <!-- Queue table -->
            <BaseTable v-if="rows.length" class="mt-4" :class="{ 'opacity-60': loading }">
                <template #head>
                        <tr>
                            <th class="w-8 px-3 py-2">
                                <input
                                    type="checkbox"
                                    class="h-4 w-4 rounded border-border-strong text-link accent-primary"
                                    :checked="allOnPageSelected"
                                    aria-label="Select all requests on this page"
                                    @change="toggleSelectPage"
                                >
                            </th>
                            <th class="px-3 py-2">Member</th>
                            <th class="hidden px-3 py-2 sm:table-cell">Type</th>
                            <th class="hidden px-3 py-2 lg:table-cell">Testing Center</th>
                            <th class="hidden px-3 py-2 xl:table-cell">Source</th>
                            <th class="px-3 py-2">Waiting</th>
                            <th class="px-3 py-2 text-center">Actions</th>
                        </tr>
                </template>
                        <tr v-for="certificate in rows" :key="certificate.id" class="transition-colors hover:bg-info-bg/40">
                            <td class="px-3 py-2">
                                <input
                                    type="checkbox"
                                    class="h-4 w-4 rounded border-border-strong text-link accent-primary"
                                    :checked="allMatching || selected.has(certificate.id)"
                                    :aria-label="`Select ${certificate.type_label} for ${certificate.member.name}`"
                                    @change="toggleOne(certificate.id)"
                                >
                            </td>
                            <td class="px-3 py-2">
                                <p class="font-medium text-text">{{ certificate.member.name }}</p>
                                <p class="font-mono text-xs text-link">{{ certificate.member.proctad_id }}</p>
                                <p v-if="certificate.service" class="mt-0.5 max-w-[18rem] text-xs text-text-muted">{{ certificate.service }}</p>
                                <p class="mt-0.5 text-xs text-text-muted sm:hidden">{{ certificate.type_label }}</p>
                            </td>
                            <td class="hidden whitespace-nowrap px-3 py-2 text-text-muted sm:table-cell">{{ certificate.type_label }}</td>
                            <td class="hidden max-w-[10rem] truncate px-3 py-2 text-text-muted lg:table-cell" :title="certificate.testing_center ?? ''">
                                {{ certificate.testing_center ?? '—' }}
                            </td>
                            <td class="hidden max-w-[12rem] truncate px-3 py-2 text-text-muted xl:table-cell" :title="certificate.source">
                                {{ certificate.source }}
                                <span v-if="certificate.source_date" class="text-text-muted"> · {{ certificate.source_date }}</span>
                            </td>
                            <td class="whitespace-nowrap px-3 py-2">
                                <BaseBadge :variant="waitingVariant(certificate.waiting_days)" size="xs">{{ certificate.requested_ago }}</BaseBadge>
                                <p class="mt-1 text-xs text-text-muted">{{ certificate.requested_by }}</p>
                                <!-- Allowed (a Director must be able to cover for an absent
                                     FO Admin), but surfaced so it stays a conscious act. -->
                                <p v-if="certificate.self_requested" class="mt-0.5 inline-flex items-center gap-1 text-xs font-medium text-warning-fg">
                                    <AppIcon name="exclamation-triangle" class="h-3 w-3 shrink-0" />
                                    You requested this
                                </p>
                            </td>
                            <td class="px-3 py-2 text-center">
                                <div class="inline-flex gap-1">
                                    <IconButton icon="eye" label="Preview" @click="openPreview(certificate)" />
                                    <IconButton
                                        icon="check-circle"
                                        label="Approve & Release"
                                        @click="openApprove(certificate)"
                                    />
                                    <IconButton
                                        icon="x-circle"
                                        label="Disapprove"
                                        variant="danger"
                                        @click="openDisapprove(certificate)"
                                    />
                                </div>
                            </td>
                        </tr>
            </BaseTable>
            <BasePagination v-if="rows.length" class="mt-4" :links="pending.links" />
            <div v-if="!rows.length" class="mt-4">
                <EmptyState
                    icon="clipboard-check"
                    title="No requests match your filters"
                    description="Try adjusting or clearing the filters above."
                />
            </div>
        </template>

        <div v-else class="mt-6">
            <EmptyState
                icon="clipboard-check"
                title="Nothing pending"
                description="You're all caught up — no approval requests waiting on your decision."
            />
        </div>

        <!-- Preview modal -->
        <BaseModal :show="!!previewing" title="Certificate Preview (not yet released)" max-width="3xl" @close="previewing = null">
            <div v-if="previewing" class="-mx-6 -my-5 overflow-hidden rounded-b-xl bg-surface-muted">
                <p class="bg-warning-bg px-4 py-2 text-xs text-warning-fg">
                    Live preview using the current signatory and letterhead — watermarked, and nothing is saved. The
                    final certificate is only generated once you approve this request.
                </p>
                <iframe
                    :key="previewing.id"
                    :src="`/certificates/${previewing.id}/preview`"
                    :title="`${previewing.type_label} preview`"
                    class="h-[75vh] w-full border-0"
                />
            </div>
            <template #footer>
                <BaseButton variant="outline" size="sm" @click="previewing = null">Close</BaseButton>
                <BaseButton
                    v-if="previewing"
                    variant="primary"
                    size="sm"
                    @click="openApprove(previewing); previewing = null" icon="check-circle"
                >
                    Approve & Release
                </BaseButton>
            </template>
        </BaseModal>

        <!-- Approve modal (single) -->
        <BaseModal :show="!!approving" title="Approve & release certificate" @close="approving = null">
            <p class="text-sm leading-relaxed text-text-muted text-justify indent-6">
                Approve and immediately release <strong>{{ approving?.type_label }}</strong> for
                <strong>{{ approving?.member.name }}</strong>? This mints the certificate number, renders the PDF,
                and emails it to the member right away — this cannot be undone.
            </p>
            <template #footer>
                <BaseButton variant="outline" size="sm" @click="approving = null">Cancel</BaseButton>
                <BaseButton
                    variant="primary"
                    size="sm"
                    :loading="approveForm.processing"
                    :disabled="approveForm.processing"
                    @click="confirmApprove" icon="check-circle"
                >
                    Approve & Release
                </BaseButton>
            </template>
        </BaseModal>

        <!-- Approve modal (bulk) -->
        <BaseModal :show="showBulkApprove" title="Approve & release selected" @close="showBulkApprove = false">
            <p class="text-sm leading-relaxed text-text-muted text-justify indent-6">
                Approve <strong>{{ selectedCount }}</strong> request(s)? They leave this queue now and are released in
                the background: each certificate number is minted, its PDF rendered and emailed to the member within
                a few minutes. This cannot be undone.
            </p>
            <template #footer>
                <BaseButton variant="outline" size="sm" @click="showBulkApprove = false">Cancel</BaseButton>
                <BaseButton
                    variant="primary"
                    size="sm"
                    :loading="bulkApproveForm.processing"
                    :disabled="bulkApproveForm.processing"
                    @click="confirmBulkApprove" icon="check-circle"
                >
                    Approve & Release {{ selectedCount }}
                </BaseButton>
            </template>
        </BaseModal>

        <!-- Disapprove modal (single) -->
        <BaseModal :show="!!disapproving" title="Disapprove request" @close="disapproving = null">
            <p class="text-sm leading-relaxed text-text-muted text-justify indent-6">
                Disapproving <strong>{{ disapproving?.type_label }}</strong> for
                <strong>{{ disapproving?.member.name }}</strong> requires a reason. The requester will be able to
                see this remark.
            </p>
            <TextArea
                v-model="disapproveForm.remarks"
                label="Reason for disapproval"
                required
                class="mt-4"
                placeholder="Explain why this request is being disapproved."
                :error="disapproveForm.errors.remarks"
            />
            <template #footer>
                <BaseButton variant="outline" size="sm" @click="disapproving = null">Cancel</BaseButton>
                <BaseButton
                    variant="accent"
                    size="sm"
                    :loading="disapproveForm.processing"
                    :disabled="disapproveForm.processing"
                    @click="confirmDisapprove"
                >
                    Disapprove
                </BaseButton>
            </template>
        </BaseModal>

        <!-- Disapprove modal (bulk) -->
        <BaseModal :show="showBulkDisapprove" title="Disapprove selected requests" @close="showBulkDisapprove = false">
            <p class="text-sm leading-relaxed text-text-muted text-justify indent-6">
                Disapproving <strong>{{ selectedCount }}</strong> request(s) requires one shared reason, applied to
                all of them. Each requester will be able to see this remark.
            </p>
            <TextArea
                v-model="bulkDisapproveForm.remarks"
                label="Reason for disapproval"
                required
                class="mt-4"
                placeholder="Explain why these requests are being disapproved."
                :error="bulkDisapproveForm.errors.remarks"
            />
            <template #footer>
                <BaseButton variant="outline" size="sm" @click="showBulkDisapprove = false">Cancel</BaseButton>
                <BaseButton
                    variant="accent"
                    size="sm"
                    :loading="bulkDisapproveForm.processing"
                    :disabled="bulkDisapproveForm.processing"
                    @click="confirmBulkDisapprove"
                >
                    Disapprove {{ selectedCount }}
                </BaseButton>
            </template>
        </BaseModal>
    </DashboardLayout>
</template>
