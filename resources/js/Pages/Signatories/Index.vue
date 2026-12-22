<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseCard from '@/Components/BaseCard.vue';
import BaseModal from '@/Components/BaseModal.vue';
import BaseTable from '@/Components/BaseTable.vue';
import CheckboxInput from '@/Components/CheckboxInput.vue';
import DashboardPageHeader from '@/Components/DashboardPageHeader.vue';
import EmptyState from '@/Components/EmptyState.vue';
import FormErrorSummary from '@/Components/FormErrorSummary.vue';
import { useFormErrors } from '@/Composables/useFormErrors';
import IconButton from '@/Components/IconButton.vue';
import SelectInput from '@/Components/SelectInput.vue';
import TextInput from '@/Components/TextInput.vue';

const props = defineProps({
    signatories: { type: Array, required: true },
    fieldOffices: { type: Array, required: true },
    testingCenters: { type: Array, required: true },
    imis: { type: Boolean, required: true },
    imisSignatories: { type: Array, required: true },
    can: { type: Object, required: true },
});

const showForm = ref(false);
const editing = ref(null);
const deleting = ref(null);

const form = useForm({
    name: '',
    position: '',
    field_office_id: '',
    testing_center_id: '',
    source_id: '',
    active: true,
    signature: null,
    remove_signature: false,
});

useFormErrors(form);

/** Local object URL for previewing a freshly picked file before it's uploaded. */
const signaturePreview = ref(null);
const setSignaturePreview = (file) => {
    if (signaturePreview.value) URL.revokeObjectURL(signaturePreview.value);
    signaturePreview.value = file ? URL.createObjectURL(file) : null;
};

const onSignaturePicked = (event) => {
    const file = event.target.files?.[0] ?? null;
    form.signature = file;
    form.remove_signature = false;
    setSignaturePreview(file);
};

/** Clears both a pending pick and an already-stored image. */
const clearSignature = () => {
    form.signature = null;
    form.remove_signature = true;
    setSignaturePreview(null);
};

onBeforeUnmount(() => setSignaturePreview(null));

const scopeOptions = [
    { value: 'region', label: 'Region-wide (default for all Field Offices)' },
    ...props.fieldOffices.map((fo) => ({ value: fo.id, label: fo.name })),
];

const openCreate = () => {
    editing.value = null;
    form.reset();
    form.clearErrors();
    setSignaturePreview(null);
    // FO admins can only assign their single office; preselect it.
    form.field_office_id = props.fieldOffices.length === 1 ? props.fieldOffices[0].id : 'region';
    showForm.value = true;
};

const openEdit = (signatory) => {
    editing.value = signatory;
    form.clearErrors();
    form.name = signatory.name;
    form.position = signatory.position;
    form.field_office_id = signatory.field_office_id ?? 'region';
    form.testing_center_id = signatory.testing_center_id ?? '';
    form.active = signatory.active;
    form.signature = null;
    form.remove_signature = false;
    setSignaturePreview(null);
    showForm.value = true;
};

/** Existing stored image, unless the user has just replaced or cleared it. */
const currentSignatureUrl = computed(() => {
    if (signaturePreview.value) return signaturePreview.value;
    if (form.remove_signature) return null;
    return editing.value?.signature_url ?? null;
});

/** An IMIS entry: only its e-signature is edited here. */
const locked = computed(() => !!editing.value?.from_imis);
/** With IMIS connected, adding means giving a testing center to one of its signatories. */
const assigning = computed(() => props.imis && !editing.value);

const syncForm = useForm({});
const sync = () => syncForm.post('/signatories/sync-imis', { preserveScroll: true });

const submit = () => {
    const transform = (data) => ({
        ...data,
        field_office_id: data.field_office_id === 'region' ? null : data.field_office_id,
        testing_center_id: data.testing_center_id || null,
        // PHP can't parse a multipart PUT body, so edits go out as POST with
        // Laravel's method override — required now that this form carries a file.
        ...(editing.value ? { _method: 'put' } : {}),
    });

    const options = { preserveScroll: true, onSuccess: () => (showForm.value = false) };
    const url = editing.value ? `/signatories/${editing.value.id}` : '/signatories';

    form.transform(transform).post(url, options);
};

const destroyForm = useForm({});
const confirmDelete = () => {
    destroyForm.delete(`/signatories/${deleting.value.id}`, {
        preserveScroll: true,
        onSuccess: () => (deleting.value = null),
    });
};
</script>

<template>
    <Head title="Signatories" />

    <DashboardLayout>
        <DashboardPageHeader
            title="Signatories"
            subtitle="Authorized signatories for PROCTAD IDs and certificates. Changes never affect previously issued documents."
        >
            <template v-if="can.create" #actions>
                <BaseButton v-if="can.sync" variant="outline" size="sm" :loading="syncForm.processing" :disabled="syncForm.processing" @click="sync">
                    Sync from IMIS
                </BaseButton>
                <BaseButton variant="primary" size="sm" icon="plus" @click="openCreate">
                    {{ imis ? 'Assign to Testing Center' : 'Add Signatory' }}
                </BaseButton>
            </template>
        </DashboardPageHeader>

        <!-- Mobile (below md): a card per signatory so the edit/remove actions stay on screen. -->
        <div v-if="signatories.length" class="mt-6 space-y-3 md:hidden">
            <BaseCard
                v-for="signatory in signatories"
                :key="`m-${signatory.id}`"
                padding="sm"
            >
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-medium text-text">{{ signatory.name }}</p>
                        <p class="text-xs text-text-muted">{{ signatory.position }}</p>
                    </div>
                    <BaseBadge :variant="signatory.active ? 'success' : 'neutral'" class="shrink-0">
                        {{ signatory.active ? 'Active' : 'Inactive' }}
                    </BaseBadge>
                </div>
                <div class="mt-2 flex items-center gap-3">
                    <BaseBadge :variant="signatory.field_office ? 'neutral' : 'brand'">
                        {{ signatory.testing_center?.name ?? signatory.field_office?.name ?? 'Region-wide' }}
                    </BaseBadge>
                    <img
                        v-if="signatory.signature_url"
                        :src="signatory.signature_url"
                        :alt="`${signatory.name} signature`"
                        class="h-8 w-auto max-w-[140px] object-contain"
                    >
                    <BaseBadge
                        v-else-if="signatory.active"
                        variant="warning"
                        title="No e-signature uploaded — certificates issued now will have a blank signature line."
                    >
                        No e-signature
                    </BaseBadge>
                    <span v-else class="text-xs text-text-muted">Signed by hand</span>
                </div>
                <div v-if="signatory.can_manage" class="mt-3 flex flex-wrap gap-1 border-t border-border pt-3">
                    <IconButton icon="pencil" label="Edit" @click="openEdit(signatory)" />
                    <IconButton v-if="!signatory.from_imis || signatory.testing_center_id" icon="trash" label="Remove" variant="danger" @click="deleting = signatory" />
                </div>
            </BaseCard>
        </div>

        <BaseTable
            v-if="signatories.length"
            class="mt-6 hidden md:block"
            :columns="[
                { label: 'Name' },
                { label: 'Position', class: 'hidden sm:table-cell' },
                { label: 'E-Signature', class: 'hidden lg:table-cell' },
                { label: 'Scope', class: 'hidden md:table-cell' },
                { label: 'Status' },
                { label: 'Actions', align: 'center' },
            ]"
        >
                    <tr v-for="signatory in signatories" :key="signatory.id" class="transition-colors hover:bg-info-bg/40">
                        <td class="px-3 py-2 font-medium text-text">
                            {{ signatory.name }}
                            <p class="text-xs font-normal text-text-muted sm:hidden">{{ signatory.position }}</p>
                        </td>
                        <td class="hidden px-3 py-2 text-text-muted sm:table-cell">{{ signatory.position }}</td>
                        <td class="hidden px-3 py-2 lg:table-cell">
                            <img
                                v-if="signatory.signature_url"
                                :src="signatory.signature_url"
                                :alt="`${signatory.name} signature`"
                                class="h-8 w-auto max-w-[140px] object-contain"
                            />
                            <BaseBadge
                        v-else-if="signatory.active"
                        variant="warning"
                        title="No e-signature uploaded — certificates issued now will have a blank signature line."
                    >
                        No e-signature
                    </BaseBadge>
                    <span v-else class="text-xs text-text-muted">Signed by hand</span>
                        </td>
                        <td class="hidden px-3 py-2 md:table-cell">
                            <BaseBadge :variant="signatory.field_office ? 'neutral' : 'brand'">
                                {{ signatory.testing_center?.name ?? signatory.field_office?.name ?? 'Region-wide' }}
                            </BaseBadge>
                        </td>
                        <td class="px-3 py-2">
                            <BaseBadge :variant="signatory.active ? 'success' : 'neutral'">
                                {{ signatory.active ? 'Active' : 'Inactive' }}
                            </BaseBadge>
                        </td>
                        <td class="px-3 py-2 text-center">
                            <div v-if="signatory.can_manage" class="inline-flex gap-1">
                                <IconButton icon="pencil" label="Edit" @click="openEdit(signatory)" />
                                <IconButton v-if="!signatory.from_imis || signatory.testing_center_id" icon="trash" label="Remove" variant="danger" @click="deleting = signatory" />
                            </div>
                        </td>
                    </tr>
        </BaseTable>

        <div v-else class="mt-6">
            <EmptyState
                icon="identification"
                title="No signatories yet"
                description="Add the officials whose names appear on PROCTAD IDs and certificates."
            />
        </div>

        <!-- Create / edit modal -->
        <BaseModal :show="showForm" :title="editing ? 'Edit Signatory' : (imis ? 'Assign to Testing Center' : 'Add Signatory')" @close="showForm = false">
            <form id="signatory-form" class="space-y-4" novalidate @submit.prevent="submit">
                <FormErrorSummary
                    :errors="form.errors"
                    :labels="{ name: 'Full Name', field_office_id: 'Field Office', signature: 'Signature Image' }"
                />
                <p v-if="locked" class="rounded-lg border border-border bg-surface-muted p-3 text-sm text-text-muted">
                    <strong class="text-text">{{ editing.name }}</strong>, {{ editing.position }}. Name and position come from IMIS.
                </p>
                <template v-else-if="assigning">
                    <SelectInput
                        v-model="form.source_id" name="source_id" label="Signatory (from IMIS)" required
                        :options="imisSignatories.map((person) => ({ value: person.id, label: `${person.name} - ${person.position}` }))"
                        :error="form.errors.source_id"
                    />
                    <SelectInput
                        v-model="form.testing_center_id" name="testing_center_id" label="Testing Center" required
                        :options="testingCenters.map((center) => ({ value: center.id, label: center.name }))"
                        :error="form.errors.testing_center_id"
                    />
                </template>
                <template v-else>
                    <TextInput v-model="form.name" name="name" label="Full Name" required :error="form.errors.name" placeholder="e.g. Atty. Juana D. Reyes" />
                    <TextInput v-model="form.position" name="position" label="Position" required :error="form.errors.position" placeholder="e.g. Director IV" />
                    <SelectInput
                        v-model="form.field_office_id" name="field_office_id"
                        label="Scope"
                        required
                        :options="scopeOptions"
                        :error="form.errors.field_office_id"
                    />
                    <SelectInput
                        v-model="form.testing_center_id" name="testing_center_id"
                        label="Testing Center"
                        optional
                        placeholder="Not specific to a testing center"
                        :options="testingCenters.map((center) => ({ value: center.id, label: center.name }))"
                        :error="form.errors.testing_center_id"
                    />
                </template>

                <div>
                    <p class="mb-1.5 block text-sm font-medium text-text">
                        E-Signature <span class="font-normal text-text-muted">(optional)</span>
                    </p>

                    <div v-if="currentSignatureUrl" class="mb-2 flex items-center gap-3 rounded-lg border border-border bg-surface-muted p-3">
                        <img :src="currentSignatureUrl" alt="Signature preview" class="h-12 w-auto max-w-[60%] object-contain" />
                        <button type="button" class="ml-auto text-xs font-semibold text-danger-fg hover:text-danger-fg" @click="clearSignature">
                            Remove
                        </button>
                    </div>

                    <input
                        type="file"
                        accept="image/png"
                        class="block w-full text-sm text-text-muted file:mr-3 file:rounded-lg file:border-0 file:bg-info-bg file:px-3 file:py-2 file:text-sm file:font-medium file:text-link hover:file:bg-info-bg"
                        @change="onSignaturePicked"
                    />

                    <p v-if="form.errors.signature" class="mt-1.5 text-sm text-danger-fg" role="alert">
                        {{ form.errors.signature }}
                    </p>
                    <p v-else class="mt-1.5 text-xs leading-relaxed text-text-muted">
                        Transparent PNG, max 2&nbsp;MB. Printed above the name on certificates. Leave empty to keep
                        signing by hand. Certificates already issued keep the signature they were released with.
                    </p>
                </div>

                <CheckboxInput v-if="!locked && !assigning" v-model="form.active" name="active">Active (used on newly issued IDs and certificates)</CheckboxInput>
            </form>
            <template #footer>
                <BaseButton variant="outline" size="sm" @click="showForm = false">Cancel</BaseButton>
                <BaseButton
                    type="submit"
                    form="signatory-form"
                    variant="primary"
                    size="sm"
                    :loading="form.processing"
                    :disabled="form.processing"
                >
                    {{ editing ? 'Save Changes' : (imis ? 'Assign' : 'Add Signatory') }}
                </BaseButton>
            </template>
        </BaseModal>

        <!-- Delete confirm -->
        <BaseModal :show="!!deleting" title="Remove signatory" @close="deleting = null">
            <p class="text-sm leading-relaxed text-text-muted">
                Remove <strong>{{ deleting?.name }}</strong> from the signatory list?
                Previously issued IDs and certificates are not affected.
            </p>
            <template #footer>
                <BaseButton variant="outline" size="sm" @click="deleting = null">Cancel</BaseButton>
                <BaseButton variant="accent" size="sm" :loading="destroyForm.processing" @click="confirmDelete">
                    Remove
                </BaseButton>
            </template>
        </BaseModal>
    </DashboardLayout>
</template>
