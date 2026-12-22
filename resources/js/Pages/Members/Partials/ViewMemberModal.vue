<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import AppIcon from '@/Components/AppIcon.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseCard from '@/Components/BaseCard.vue';
import BaseModal from '@/Components/BaseModal.vue';
import BaseTable from '@/Components/BaseTable.vue';
import CheckboxInput from '@/Components/CheckboxInput.vue';
import EditMemberModal from './EditMemberModal.vue';
import EmptyState from '@/Components/EmptyState.vue';
import MemberIdCard from '@/Components/MemberIdCard.vue';
import QrCode from '@/Components/QrCode.vue';
import StepTabs from '@/Components/StepTabs.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import { useDetailsResource } from '@/Composables/useDetailsResource';

const props = defineProps({
    show: { type: Boolean, required: true },
    memberId: { type: Number, default: null },
});

const emit = defineEmits(['close']);

const { loading, data: raw, error, load } = useDetailsResource(
    () => `/members/${props.memberId}/details`,
    'Could not load member details.',
);

const member = () => raw.value?.member ?? null;
const requirements = () => raw.value?.requirements ?? [];
const compliedCount = () => raw.value?.compliedCount ?? 0;
const serviceHistory = () => raw.value?.serviceHistory ?? [];
const idCard = () => raw.value?.idCard ?? null;
const can = () => raw.value?.can ?? { update: false };

const showEditModal = ref(false);
const showDeleteModal = ref(false);
const deleting = ref(false);

const openEditModal = () => {
    showEditModal.value = true;
};

const onEditSaved = () => {
    if (props.memberId) {
        fetchMember();
    }
};

const rows = reactive({});

const activeTab = ref('details');

const tabs = computed(() => [
    { key: 'details', label: 'Details' },
    {
        key: 'requirements',
        label: `Requirements (${compliedCount()}/${requirements().length})`,
        complete: requirements().length > 0 && compliedCount() === requirements().length,
    },
    { key: 'id', label: 'Digital ID' },
    { key: 'history', label: `Service History (${serviceHistory().length})` },
]);

const fetchMember = async () => {
    const json = await load();

    for (const key of Object.keys(rows)) {
        delete rows[key];
    }

    if (json === null) return;

    for (const req of json.requirements) {
        rows[req.key] = {
            complied: req.complied,
            remarks: req.remarks ?? '',
            file: null,
            saving: false,
        };
    }
};

/*
 * `immediate` so a modal that is *already* open on its first render loads too.
 * A plain watcher only fires on a change, so arriving at /members?view=<id> —
 * where `show` starts true and never transitions — left the fetch unrun: no
 * request, no spinner, just the empty fallback reading "Could not load member
 * details." The existing guard covers the closed case this now also runs for.
 *
 * Declared below fetchMember on purpose: an immediate watcher runs during
 * setup, so a callback placed above it would hit the const's dead zone the
 * moment the modal did start open — turning the silent failure into a crash.
 */
watch(() => props.show, (open) => {
    if (open && props.memberId) {
        activeTab.value = 'details';
        fetchMember();
    }
}, { immediate: true });

const deleteMember = () => {
    deleting.value = true;
    router.delete(`/members/${props.memberId}`, {
        onFinish: () => {
            deleting.value = false;
            showDeleteModal.value = false;
            emit('close');
        },
    });
};

const saveRequirement = (req) => {
    const row = rows[req.key];
    row.saving = true;
    router.post(`/members/${props.memberId}/requirements/${req.key}`, {
        _method: 'put',
        complied: row.complied,
        remarks: row.remarks || null,
        file: row.file,
    }, {
        forceFormData: true,
        preserveScroll: true,
        onFinish: () => {
            row.saving = false;
            row.file = null;
        },
    });
};

const onFileChange = (req, event) => {
    rows[req.key].file = event.target.files[0] ?? null;
};

const printCard = () => window.print();

const emailing = ref(false);
const emailCard = () => {
    emailing.value = true;
    router.post(`/members/${props.memberId}/id-card/email`, {}, {
        preserveScroll: true,
        onFinish: () => (emailing.value = false),
    });
};

const qrRef = ref(null);
const showQrModal = ref(false);

const downloadQr = () => {
    const dataUrl = qrRef.value?.toDataUrl();
    if (!dataUrl) return;

    const link = document.createElement('a');
    link.href = dataUrl;
    link.download = `PROCTAD-${member().proctad_id}-QR.png`;
    link.click();
};

const detailItems = (m) => [
    ['Sex', m.sex === 'male' ? 'Male' : 'Female'],
    ['Date of Birth', m.date_of_birth ?? '—'],
    ['Email', m.email],
    ['Mobile Number', m.mobile_number],
    ['Agency', m.agency],
    ['Affiliations', m.affiliations ?? '—'],
    ['Periods of Service', m.periods_of_service ?? '—'],
    // The center a member serves is their jurisdiction; the field office only
    // applies to the members who are CSC staff, so it follows rather than
    // standing in for the center.
    ['Testing Center', m.testing_center?.name ?? '—'],
    ['Field Office', m.field_office?.name ?? '—'],
    ['Position', m.position ?? '—'],
    ['Registered', m.created_at],
];
</script>

<template>
    <BaseModal :show="show" title="Member Details" max-width="4xl" @close="emit('close')">
        <div v-if="loading" class="space-y-6 animate-pulse">
            <!-- Header skeleton -->
            <div class="flex items-start justify-between gap-4">
                <div class="flex items-start gap-4">
                    <div class="h-12 w-12 shrink-0 rounded-full bg-border" />
                    <div class="space-y-2">
                        <div class="h-3 w-32 rounded bg-border" />
                        <div class="h-5 w-56 rounded bg-border" />
                        <div class="flex gap-2">
                            <div class="h-5 w-16 rounded-full bg-border" />
                            <div class="h-5 w-28 rounded-full bg-border" />
                        </div>
                    </div>
                </div>
                <div class="flex gap-2">
                    <div class="h-8 w-16 rounded-lg bg-border" />
                    <div class="h-8 w-20 rounded-lg bg-border" />
                </div>
            </div>

            <!-- Tab bar skeleton -->
            <div class="flex gap-4 border-b border-border pb-2">
                <div v-for="i in 4" :key="i" class="h-4 w-24 rounded bg-border" />
            </div>

            <!-- Details tab skeleton -->
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div v-for="i in 8" :key="i" class="space-y-1.5">
                    <div class="h-3 w-16 rounded bg-border" />
                    <div class="h-4 w-28 rounded bg-border" />
                </div>
            </div>
        </div>

        <template v-else-if="raw">
            <div class="-mx-6 -mt-5 space-y-4 border-b border-border px-6 pt-5">
                <!-- Header with photo -->
                <div class="flex items-start justify-between gap-4">
                    <div class="flex min-w-0 items-start gap-4">
                        <div class="shrink-0">
                            <div class="flex h-12 w-12 items-center justify-center overflow-hidden rounded-full bg-info-bg text-sm font-semibold text-link ring-2 ring-border">
                                <UserAvatar
                                    :src="member().photo_url"
                                    :name="member().name"
                                    :initials="`${member().first_name?.[0] ?? ''}${member().last_name?.[0] ?? ''}`"
                                />
                            </div>
                        </div>
                        <div class="min-w-0">
                            <p class="break-words text-xs font-medium uppercase tracking-wide text-link">{{ member().proctad_id }}</p>
                            <h3 class="break-words text-xl font-semibold text-text">{{ member().name }}</h3>
                            <div class="mt-1 flex flex-wrap items-center gap-2">
                                <BaseBadge :variant="member().status_variant">{{ member().status_label }}</BaseBadge>
                                <BaseBadge v-if="member().testing_center" variant="neutral">
                                    <AppIcon name="map-pin" class="h-3.5 w-3.5" />
                                    {{ member().testing_center.name }}
                                </BaseBadge>
                                <!-- Left unplaced by the testing-center backfill — staff
                                     opening the record are the ones who can fix it. -->
                                <BaseBadge v-else-if="member().needs_testing_center" variant="warning">
                                    <AppIcon name="map-pin" class="h-3.5 w-3.5" />
                                    Needs a testing center
                                </BaseBadge>
                                <BaseBadge v-if="member().field_office" variant="neutral">
                                    <AppIcon name="building-office" class="h-3.5 w-3.5" />
                                    {{ member().field_office.name }}
                                </BaseBadge>
                            </div>
                        </div>
                    </div>
                    <div v-if="can().update" class="flex shrink-0 gap-2">
                        <BaseButton variant="outline" size="sm" @click="openEditModal">Edit</BaseButton>
                        <BaseButton variant="ghost" size="sm" @click="showDeleteModal = true">
                            <span class="text-danger-fg">Remove</span>
                        </BaseButton>
                    </div>
                </div>

                <!-- Disqualification banner -->
                <div
                    v-if="member().status === 'disqualified' && member().disqualification_remarks"
                    class="rounded-lg border border-warning-border bg-warning-bg px-4 py-3 text-sm text-warning-fg"
                >
                    <strong>Disqualification remarks:</strong> {{ member().disqualification_remarks }}
                </div>

                <StepTabs v-model="activeTab" :steps="tabs" aria-label="Member details sections" />
            </div>

            <div class="pt-5">
                <!-- Details -->
                <div v-if="activeTab === 'details'">
                    <dl class="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                        <div v-for="[label, value] in detailItems(member())" :key="label" class="min-w-0">
                            <dt class="text-xs font-medium uppercase tracking-wide text-text-muted">{{ label }}</dt>
                            <dd class="mt-0.5 break-words text-text">{{ value }}</dd>
                        </div>
                    </dl>
                </div>

                <!-- Eligibility Requirements -->
                <div v-else-if="activeTab === 'requirements'" class="min-w-0">
                    <div class="flex items-center justify-between">
                        <h4 class="text-base font-semibold text-text">Eligibility Requirements</h4>
                        <BaseBadge :variant="compliedCount() === requirements().length ? 'success' : 'warning'">
                            {{ compliedCount() }} / {{ requirements().length }} complied
                        </BaseBadge>
                    </div>

                    <ul class="mt-4 divide-y divide-border">
                        <li v-for="req in requirements()" :key="req.key" class="py-4">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="flex items-start gap-3">
                                    <span
                                        class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full"
                                        :class="req.complied ? 'bg-success-bg text-success-fg' : 'bg-surface-muted text-text-muted'"
                                    >
                                        <AppIcon :name="req.complied ? 'check' : 'x-mark'" class="h-3.5 w-3.5" />
                                    </span>
                                    <div class="min-w-0">
                                        <p class="break-words text-sm font-medium text-text">{{ req.label }}</p>
                                        <p v-if="!can().update && req.remarks" class="mt-0.5 break-words text-xs text-text-muted">
                                            {{ req.remarks }}
                                        </p>
                                    </div>
                                </div>
                                <a
                                    v-if="req.has_file"
                                    :href="`/members/${member().id}/requirements/${req.key}/download`"
                                    class="inline-flex items-center gap-1 text-xs font-medium text-link hover:underline"
                                >
                                    <AppIcon name="document-text" class="h-4 w-4" />
                                    Download file
                                </a>
                            </div>
    
                            <div v-if="can().update" class="mt-3 grid gap-3 pl-9 sm:grid-cols-[auto_1fr_auto_auto] sm:items-center">
                                <CheckboxInput v-model="rows[req.key].complied">Complied</CheckboxInput>
                                <input
                                    v-model="rows[req.key].remarks"
                                    type="text"
                                    placeholder="Remarks (optional)"
                                    class="rounded-lg border border-border-strong px-3 py-1.5 text-sm text-text placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-info-border"
                                >
                                <label class="min-w-0 cursor-pointer text-xs font-medium text-text-muted hover:text-link">
                                    <input type="file" class="sr-only" accept=".pdf,.jpg,.jpeg,.png" @change="onFileChange(req, $event)">
                                    <span class="flex items-center gap-1">
                                        <AppIcon name="cloud-arrow-up" class="h-4 w-4 shrink-0" />
                                        <span class="truncate" :title="rows[req.key].file?.name">
                                            {{ rows[req.key].file ? rows[req.key].file.name : 'Attach file' }}
                                        </span>
                                    </span>
                                </label>
                                <BaseButton
                                    variant="secondary"
                                    size="sm"
                                    :loading="rows[req.key].saving"
                                    :disabled="rows[req.key].saving"
                                    @click="saveRequirement(req)"
                                >
                                    Save
                                </BaseButton>
                            </div>
                        </li>
                    </ul>
                </div>

                <!-- Digital ID -->
                <div v-else-if="activeTab === 'id'" class="grid gap-6 md:grid-cols-2">
                    <BaseCard padding="none" class="flex min-w-0 flex-col p-6">
                        <div class="flex items-center justify-between gap-2 print:hidden">
                            <h4 class="text-base font-semibold text-text">ID Card</h4>
                            <BaseButton variant="outline" size="sm" @click="printCard">Print ID Card</BaseButton>
                            <BaseButton v-if="can().update" variant="outline" size="sm" :loading="emailing" :disabled="emailing" @click="emailCard">Email ID Card</BaseButton>
                        </div>
                        <div id="print-id-card" class="mt-4 flex flex-1 items-center justify-center">
                            <MemberIdCard :card="idCard()" />
                        </div>
                    </BaseCard>

                    <BaseCard padding="none" class="flex min-w-0 flex-col p-6 print:hidden">
                        <div class="flex items-center justify-between gap-2">
                            <h4 class="text-base font-semibold text-text">QR Code</h4>
                            <div class="flex gap-2">
                                <BaseButton variant="outline" size="sm" @click="showQrModal = true">View</BaseButton>
                                <BaseButton variant="outline" size="sm" @click="downloadQr">Download</BaseButton>
                            </div>
                        </div>
                        <div class="mt-4 flex flex-1 flex-col items-center justify-center gap-3">
                            <QrCode ref="qrRef" :value="idCard().qr_value" :size="200" />
                            <p class="break-all text-center text-xs text-text-muted">{{ idCard().qr_value }}</p>
                        </div>
                    </BaseCard>
                </div>

                <!-- Service History -->
                <div v-else-if="activeTab === 'history'">
                    <div class="flex items-center justify-between">
                        <h4 class="text-lg font-semibold text-text">Service History</h4>
                        <div class="flex gap-2">
                            <BaseButton :href="`/members/${member().id}/service-history/print`" external target="_blank" variant="outline" size="sm">
                                Print
                            </BaseButton>
                            <BaseButton :href="`/members/${member().id}/service-history/export`" external variant="outline" size="sm">
                                Export (Excel)
                            </BaseButton>
                        </div>
                    </div>
                    <BaseTable
                        v-if="serviceHistory().length"
                        class="mt-4"
                        :columns="[
                            { label: 'Examination' },
                            { label: 'Date' },
                            { label: 'Role Performed', class: 'hidden sm:table-cell' },
                            { label: 'Attendance', class: 'hidden md:table-cell' },
                            { label: 'Rating' },
                        ]"
                    >
                                <tr v-for="record in serviceHistory()" :key="record.id" class="transition-colors hover:bg-info-bg/40">
                                    <td class="px-3 py-2">
                                        <p class="font-medium text-text">{{ record.exam_title }}</p>
                                        <p class="text-xs text-text-muted">{{ record.exam_type }}</p>
                                        <p v-if="record.field_office" class="text-xs text-text-muted">{{ record.field_office }}</p>
                                        <p class="text-xs text-text-muted sm:hidden">{{ record.role_label }}</p>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-text-muted">{{ record.exam_date }}</td>
                                    <td class="hidden whitespace-nowrap px-3 py-2 text-text-muted sm:table-cell">{{ record.role_label }}</td>
                                    <td class="hidden px-3 py-2 md:table-cell">
                                        <span v-if="record.attended" class="inline-flex items-center gap-1 text-success-fg">
                                            <AppIcon name="check-circle" class="h-4 w-4" /> Confirmed
                                        </span>
                                        <span v-else class="text-text-muted">Not confirmed</span>
                                    </td>
                                    <td class="px-3 py-2">
                                        <BaseBadge v-if="record.rating_label" :variant="record.rating_variant">
                                            {{ record.rating_label }}
                                        </BaseBadge>
                                        <span v-else class="text-text-muted">—</span>
                                    </td>
                                </tr>
                    </BaseTable>
                    <div v-else class="mt-4">
                        <EmptyState
                            icon="clock"
                            title="No service records yet"
                            description="Examination assignments, roles performed, and performance ratings will appear here once this member is deployed."
                        />
                    </div>
                </div>
            </div>
        </template>

        <div v-else class="py-16 text-center text-sm text-text-muted">
            {{ error ?? 'Could not load member details.' }}
        </div>
    </BaseModal>

    <EditMemberModal
        :show="showEditModal"
        :member-id="memberId"
        @close="showEditModal = false"
        @saved="onEditSaved"
    />

    <!-- Enlarged QR -->
    <BaseModal :show="showQrModal" title="QR Code" @close="showQrModal = false">
        <div class="flex flex-col items-center gap-4">
            <QrCode v-if="raw" :value="idCard().qr_value" :size="320" />
            <p class="break-all text-center text-xs text-text-muted">{{ raw ? idCard().qr_value : '' }}</p>
        </div>
        <template #footer>
            <BaseButton variant="outline" size="sm" @click="showQrModal = false">Close</BaseButton>
            <BaseButton variant="secondary" size="sm" @click="downloadQr">Download PNG</BaseButton>
        </template>
    </BaseModal>

    <!-- Delete confirmation -->
    <BaseModal :show="showDeleteModal" title="Remove member" @close="showDeleteModal = false">
        <p class="text-sm leading-relaxed text-text-muted">
            Remove <strong>{{ member()?.name }}</strong> ({{ member()?.proctad_id }}) from the registry?
            The record is archived and the PROCTAD ID stays permanently reserved — it will never be reissued.
        </p>
        <template #footer>
            <BaseButton variant="outline" size="sm" @click="showDeleteModal = false">Cancel</BaseButton>
            <BaseButton variant="accent" size="sm" :loading="deleting" :disabled="deleting" @click="deleteMember">
                Remove Member
            </BaseButton>
        </template>
    </BaseModal>
</template>

<style>
@media print {
    body * { visibility: hidden; }
    #print-id-card, #print-id-card * { visibility: visible; }
    #print-id-card {
        position: absolute;
        inset: 0;
        padding: 1cm;
    }
}
</style>
