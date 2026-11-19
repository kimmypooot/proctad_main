<script setup>
import { ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseCard from '@/Components/BaseCard.vue';
import BaseModal from '@/Components/BaseModal.vue';
import EditOepModal from './EditOepModal.vue';
import LoadingSpinner from '@/Components/LoadingSpinner.vue';
import OepIdCard from '@/Components/OepIdCard.vue';
import { useDetailsResource } from '@/Composables/useDetailsResource';

const props = defineProps({
    show: { type: Boolean, required: true },
    oepId: { type: Number, default: null },
});

const emit = defineEmits(['close']);

const { loading, data: raw, error, load } = useDetailsResource(
    () => `/other-examination-personnel/${props.oepId}/details`,
    'Could not load personnel details.',
);

const oep = () => raw.value?.oep ?? null;
const idCard = () => raw.value?.idCard ?? null;
const can = () => raw.value?.can ?? { update: false };

const showEditModal = ref(false);
const showDeleteModal = ref(false);
const deleting = ref(false);

const openEditModal = () => {
    showEditModal.value = true;
};

const onEditSaved = () => {
    if (props.oepId) {
        load();
    }
};

watch(() => props.show, (open) => {
    if (open && props.oepId) {
        load();
    }
});

const deleteOep = () => {
    deleting.value = true;
    router.delete(`/other-examination-personnel/${props.oepId}`, {
        onFinish: () => {
            deleting.value = false;
            showDeleteModal.value = false;
            emit('close');
        },
    });
};

const printCard = () => window.print();
</script>

<template>
    <BaseModal :show="show" title="Other Examination Personnel" max-width="3xl" @close="emit('close')">
        <div v-if="loading" class="flex items-center justify-center py-16">
            <LoadingSpinner class="h-8 w-8 text-border-strong" />
        </div>

        <template v-else-if="raw">
            <div class="space-y-6">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <p class="font-mono text-xs font-semibold text-link">{{ oep().oep_id }}</p>
                        <h3 class="mt-1 text-xl font-bold text-text">{{ oep().name }}</h3>
                        <div class="mt-1">
                            <BaseBadge :variant="oep().is_active ? 'success' : 'neutral'">
                                {{ oep().is_active ? 'Active' : 'Inactive' }}
                            </BaseBadge>
                        </div>
                    </div>
                    <div v-if="can().update" class="flex shrink-0 gap-2">
                        <BaseButton variant="outline" size="sm" @click="openEditModal">Edit</BaseButton>
                        <BaseButton variant="ghost" size="sm" @click="showDeleteModal = true">
                            <span class="text-danger-fg">Remove</span>
                        </BaseButton>
                    </div>
                </div>

                <div class="grid gap-6 sm:grid-cols-2">
                    <BaseCard padding="none" class="p-5">
                        <h4 class="text-base font-semibold text-text">Details</h4>
                        <dl class="mt-4 space-y-3 text-sm">
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-text-muted">Personnel Type</dt>
                                <dd class="mt-0.5 text-text">{{ oep().personnel_type_label }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-text-muted">Testing Center</dt>
                                <dd class="mt-0.5 text-text">
                                    {{ oep().testing_center?.name ?? (oep().is_region_wide ? 'Region-wide' : 'Not placed') }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-text-muted">Field Office</dt>
                                <dd class="mt-0.5 text-text">{{ oep().field_office?.name ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-text-muted">Sex</dt>
                                <dd class="mt-0.5 text-text">{{ oep().sex === 'male' ? 'Male' : oep().sex === 'female' ? 'Female' : '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-text-muted">Contact Number</dt>
                                <dd class="mt-0.5 text-text">{{ oep().contact_number ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-text-muted">Email</dt>
                                <dd class="mt-0.5 text-text">{{ oep().email ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-text-muted">Agency</dt>
                                <dd class="mt-0.5 text-text">{{ oep().agency ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-text-muted">Position</dt>
                                <dd class="mt-0.5 text-text">{{ oep().position ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-text-muted">Registered</dt>
                                <dd class="mt-0.5 text-text">{{ oep().created_at }}</dd>
                            </div>
                        </dl>
                    </BaseCard>

                    <div class="flex flex-col items-center gap-4 print:block">
                        <OepIdCard v-if="idCard()" :card="idCard()" />
                        <BaseButton variant="outline" size="sm" class="print:hidden" @click="printCard">
                            Print ID
                        </BaseButton>
                    </div>
                </div>
            </div>
        </template>

        <div v-else class="py-16 text-center text-sm text-text-muted">
            {{ error ?? 'Could not load personnel details.' }}
        </div>
    </BaseModal>

    <EditOepModal
        :show="showEditModal"
        :oep-id="oepId"
        @close="showEditModal = false"
        @saved="onEditSaved"
    />

    <!-- Delete confirmation -->
    <BaseModal :show="showDeleteModal" title="Remove personnel" @close="showDeleteModal = false">
        <p class="text-sm leading-relaxed text-text-muted">
            Remove <strong>{{ oep()?.name }}</strong> ({{ oep()?.oep_id }})? This cannot be undone.
        </p>
        <template #footer>
            <BaseButton variant="outline" size="sm" @click="showDeleteModal = false">Cancel</BaseButton>
            <BaseButton variant="accent" size="sm" :loading="deleting" :disabled="deleting" @click="deleteOep">
                Remove
            </BaseButton>
        </template>
    </BaseModal>
</template>
