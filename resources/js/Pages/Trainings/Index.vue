<script setup>
import { ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseCard from '@/Components/BaseCard.vue';
import BaseModal from '@/Components/BaseModal.vue';
import BaseTable from '@/Components/BaseTable.vue';
import DashboardPageHeader from '@/Components/DashboardPageHeader.vue';
import EmptyState from '@/Components/EmptyState.vue';
import FormErrorSummary from '@/Components/FormErrorSummary.vue';
import { useFormErrors } from '@/Composables/useFormErrors';
import IconButton from '@/Components/IconButton.vue';
import SelectInput from '@/Components/SelectInput.vue';
import TextInput from '@/Components/TextInput.vue';
import ViewTrainingModal from './Partials/ViewTrainingModal.vue';

const props = defineProps({
    trainings: { type: Array, required: true },
    types: { type: Array, required: true },
    signatories: { type: Array, required: true },
    sessions: { type: Array, required: true },
    exams: { type: Array, required: true },
    can: { type: Object, required: true },
});

const showForm = ref(false);
const editing = ref(null);
const viewing = ref(null);

const form = useForm({
    title: '',
    type: '',
    training_date: '',
    session: 'whole_day',
    venue: '',
    exam_id: '',
    signatory_id: '',
});

useFormErrors(form);

const openCreate = () => {
    editing.value = null;
    form.reset();
    form.clearErrors();
    showForm.value = true;
};

const openEdit = (training) => {
    editing.value = training;
    form.clearErrors();
    form.title = training.title;
    form.type = training.type;
    form.training_date = training.training_date;
    form.session = training.session;
    form.venue = training.venue ?? '';
    form.exam_id = training.exam?.id ?? '';
    form.signatory_id = training.signatory_id ?? '';
    showForm.value = true;
};

const submit = () => {
    const options = { preserveScroll: true, onSuccess: () => (showForm.value = false) };
    if (editing.value) {
        form.put(`/trainings/${editing.value.id}`, options);
    } else {
        form.post('/trainings', options);
    }
};
</script>

<template>
    <Head title="Trainings" />

    <DashboardLayout>
        <DashboardPageHeader
            title="Training Sessions"
            subtitle="Orientation, briefing, and examination-administration training for PROCTAD members."
        >
            <template v-if="can.manage" #actions>
                <BaseButton variant="primary" size="sm" icon="plus" @click="openCreate">
                    Add Training
                </BaseButton>
            </template>
        </DashboardPageHeader>

        <!-- Mobile (below md): a card per training. Tap to view; edit stays a button. -->
        <div v-if="trainings.length" class="mt-6 space-y-3 md:hidden">
            <BaseCard
                v-for="training in trainings"
                :key="`m-${training.id}`"
                padding="sm"
                @click="viewing = training"
            >
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-medium text-text">{{ training.title }}</p>
                        <p class="text-xs text-text-muted">{{ training.type_label }}</p>
                    </div>
                    <BaseBadge :variant="training.completed ? 'success' : 'warning'" class="shrink-0">
                        {{ training.completed ? 'Completed' : 'Scheduled' }}
                    </BaseBadge>
                </div>
                <dl class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-xs text-text-muted">
                    <div><dt class="font-medium text-text-muted">Date</dt><dd class="text-text-muted">{{ training.training_date }} · {{ training.session_label }}</dd></div>
                    <div><dt class="font-medium text-text-muted">Participants</dt><dd class="text-text-muted">{{ training.assignments_count }}</dd></div>
                    <div class="col-span-2"><dt class="font-medium text-text-muted">Field Office</dt><dd class="text-text-muted">{{ training.field_office?.name ?? 'Regional' }}</dd></div>
                    <div v-if="training.exam?.title" class="col-span-2"><dt class="font-medium text-text-muted">Connected Exam</dt><dd class="text-text-muted">{{ training.exam.title }}</dd></div>
                    <div v-if="training.venue" class="col-span-2"><dt class="font-medium text-text-muted">Venue</dt><dd class="text-text-muted">{{ training.venue }}</dd></div>
                </dl>
                <div v-if="can.manage && !training.completed" class="mt-3 flex flex-wrap gap-1 border-t border-border pt-3">
                    <IconButton icon="pencil" label="Edit" @click.stop="openEdit(training)" />
                </div>
            </BaseCard>
        </div>

        <BaseTable
            v-if="trainings.length"
            class="mt-6 hidden md:block"
            :columns="[
                { label: 'Training' },
                { label: 'Type', class: 'hidden sm:table-cell' },
                { label: 'Field Office', class: 'hidden lg:table-cell' },
                { label: 'Connected Exam', class: 'hidden xl:table-cell' },
                { label: 'Date' },
                { label: 'Venue', class: 'hidden xl:table-cell' },
                { label: 'Participants', class: 'hidden md:table-cell' },
                { label: 'Status' },
                { label: 'Actions', class: 'w-10', align: 'center' },
            ]"
        >
                    <tr v-for="training in trainings" :key="training.id" class="cursor-pointer transition-colors hover:bg-info-bg/40" @click="viewing = training">
                        <td class="px-3 py-2">
                            <span class="font-medium text-text hover:underline">{{ training.title }}</span>
                            <p class="text-xs text-text-muted sm:hidden">{{ training.type_label }}</p>
                        </td>
                        <td class="hidden whitespace-nowrap px-3 py-2 text-text-muted sm:table-cell">{{ training.type_label }}</td>
                        <!-- No field office means regional: organised by the
                             region, visible to every office. -->
                        <td class="hidden whitespace-nowrap px-3 py-2 text-text-muted lg:table-cell">{{ training.field_office?.name ?? 'Regional' }}</td>
                        <td class="hidden whitespace-nowrap px-3 py-2 text-text-muted xl:table-cell">{{ training.exam?.title ?? '—' }}</td>
                        <!-- An AM and a PM batch of the same course share a
                             title and a date — the session is what tells the
                             two rows apart. -->
                        <td class="whitespace-nowrap px-3 py-2 text-text-muted">
                            {{ training.training_date }}
                            <span class="text-xs text-text-muted">· {{ training.session_label }}</span>
                        </td>
                        <td class="hidden px-3 py-2 text-text-muted xl:table-cell">{{ training.venue ?? '—' }}</td>
                        <td class="hidden px-3 py-2 text-text-muted md:table-cell">{{ training.assignments_count }}</td>
                        <td class="px-3 py-2">
                            <BaseBadge :variant="training.completed ? 'success' : 'warning'">
                                {{ training.completed ? 'Completed' : 'Scheduled' }}
                            </BaseBadge>
                        </td>
                        <td class="px-3 py-2 text-center">
                            <IconButton v-if="can.manage && !training.completed" icon="pencil" label="Edit" @click.stop="openEdit(training)" />
                        </td>
                    </tr>
        </BaseTable>

        <div v-else class="mt-6">
            <EmptyState
                icon="academic-cap"
                title="No training sessions yet"
                description="Scheduled trainings and briefings appear here."
            />
        </div>

        <ViewTrainingModal :show="!!viewing" :training-id="viewing?.id" @close="viewing = null" @saved="viewing = null" />

        <BaseModal :show="showForm" :title="editing ? 'Edit Training' : 'Add Training'" @close="showForm = false">
            <form id="training-form" class="space-y-4" novalidate @submit.prevent="submit">
                <FormErrorSummary :errors="form.errors" :labels="{ exam_id: 'Connected Exam' }" />
                <TextInput v-model="form.title" name="title" label="Title" required placeholder="e.g. PROCTAD Orientation" :error="form.errors.title" />
                <SelectInput v-model="form.type" name="type" label="Type" required :options="types" :error="form.errors.type" />
                <TextInput v-model="form.training_date" name="training_date" label="Training Date" type="date" required :error="form.errors.training_date" />
                <!-- A batch too large for one sitting runs as separate AM and
                     PM trainings, each with its own roster and scanner link. -->
                <SelectInput v-model="form.session" name="session" label="Session" required :options="sessions" :error="form.errors.session" />
                <TextInput v-model="form.venue" name="venue" label="Venue" optional :error="form.errors.venue" />
                <SelectInput v-model="form.signatory_id" name="signatory_id" label="Certificate Signatory" optional placeholder="Field Office's current signatory" :options="signatories" :error="form.errors.signatory_id" />
                <SelectInput v-model="form.exam_id" name="exam_id" label="Connected Exam" required placeholder="Select an exam" :options="exams" :error="form.errors.exam_id" />
            </form>
            <template #footer>
                <BaseButton variant="outline" size="sm" @click="showForm = false">Cancel</BaseButton>
                <BaseButton
                    type="submit"
                    form="training-form"
                    variant="primary"
                    size="sm"
                    :loading="form.processing"
                    :disabled="form.processing"
                >
                    {{ editing ? 'Save Changes' : 'Add Training' }}
                </BaseButton>
            </template>
        </BaseModal>
    </DashboardLayout>
</template>
