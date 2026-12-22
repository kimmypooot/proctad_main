<script setup>
import { computed, watch } from 'vue';
import FileInput from '@/Components/FileInput.vue';
import TextInput from '@/Components/TextInput.vue';
import SelectInput from '@/Components/SelectInput.vue';

const props = defineProps({
    /** Inertia useForm object owned by the parent page */
    form: { type: Object, required: true },
    fieldOffices: { type: Array, required: true },
    /** [{ id, name, field_office_ids }] — the offices are used to narrow the
     *  list to centers the chosen field office actually handles. */
    testingCenters: { type: Array, default: () => [] },
    /** Pass member statuses to show the status controls (edit mode) */
    statuses: { type: Array, default: null },
    /** True when prefilled from an existing unlinked account (Users worklist) — the
     * email must stay exactly what that account uses so submitting links it, not
     * creates a duplicate (see MemberController::resolveAccount()). */
    emailLocked: { type: Boolean, default: false },
    /** True when the record belongs to a Commission employee, whose reach comes
     * from their employment record rather than a testing center. */
    isEmployee: { type: Boolean, default: false },
    /** Fields filled from IMIS (a Commission employee's record). Locked: IMIS is
     * the authority on them, and every IMIS sign-in rewrites them anyway. */
    imisFields: { type: Array, default: () => [] },
});

const fromImis = (field) => props.imisFields.includes(field);
const IMIS_HINT = 'From IMIS — kept in sync at each IMIS sign-in.';

const sexOptions = [
    { value: 'male', label: 'Male' },
    { value: 'female', label: 'Female' },
];

/*
 * Field office is only for members who are also CSC staff, and it has to be an
 * office that handles their center — the same rule StoreMemberRequest enforces,
 * surfaced as a shorter list rather than a rejection after submitting.
 */
const officesForSelectedCenter = computed(() => {
    const centerId = Number(props.form.testing_center_id);

    if (!centerId) return props.fieldOffices;

    const handling = props.testingCenters
        .find((tc) => tc.id === centerId)?.field_office_ids ?? [];

    return props.fieldOffices.filter((fo) => handling.map(Number).includes(fo.id));
});

// Changing the center can strip the chosen office out of the list; clear it
// rather than submitting a value the server will reject.
watch(officesForSelectedCenter, (offices) => {
    if (props.form.field_office_id
        && !offices.some((fo) => fo.id === Number(props.form.field_office_id))) {
        props.form.field_office_id = '';
    }
});

/** Members must be at least 18 — matches StoreMemberRequest's `before:-18 years` rule. */
const maxDateOfBirth = (() => {
    const eighteenYearsAgo = new Date();
    eighteenYearsAgo.setFullYear(eighteenYearsAgo.getFullYear() - 18);

    return eighteenYearsAgo.toISOString().slice(0, 10);
})();
</script>

<template>
    <div class="space-y-5">
        <div class="grid gap-5 sm:grid-cols-2">
            <!--
                Uppercased as typed, matching how the record is stored (see
                Member's mutators) — otherwise the form shows "Juan" right up
                until it saves as "JUAN", and the ID card, certificates and
                this page disagree about what was entered.
            -->
            <TextInput
                v-model="form.first_name"
                name="first_name"
                label="First Name"
                required
                uppercase
                :disabled="fromImis('first_name')"
                :hint="fromImis('first_name') ? IMIS_HINT : null"
                :error="form.errors.first_name"
            />
            <TextInput
                v-model="form.middle_name"
                name="middle_name"
                label="Middle Name"
                optional
                uppercase
                :disabled="fromImis('middle_name')"
                :error="form.errors.middle_name"
            />
            <TextInput
                v-model="form.last_name"
                name="last_name"
                label="Last Name"
                required
                uppercase
                :disabled="fromImis('last_name')"
                :error="form.errors.last_name"
            />
            <div class="grid grid-cols-2 gap-5">
                <TextInput
                    v-model="form.suffix"
                    name="suffix"
                    label="Suffix"
                    optional
                    uppercase
                    placeholder="JR., III"
                    :disabled="fromImis('suffix')"
                    :error="form.errors.suffix"
                />
                <SelectInput
                    v-model="form.sex"
                    name="sex"
                    label="Sex"
                    required
                    :options="sexOptions"
                    :disabled="fromImis('sex')"
                    :error="form.errors.sex"
                />
            </div>
        </div>

        <div class="grid gap-5 sm:grid-cols-2">
            <TextInput
                v-model="form.date_of_birth"
                name="date_of_birth"
                label="Date of Birth"
                type="date"
                optional
                :max="maxDateOfBirth"
                :disabled="fromImis('date_of_birth')"
                :error="form.errors.date_of_birth"
                :hint="fromImis('date_of_birth') ? IMIS_HINT : 'Used to tell apart members who share a name — add it when you have it.'"
            />
        </div>

        <div class="grid gap-5 sm:grid-cols-2">
            <TextInput
                v-model="form.email"
                name="email"
                label="Email Address"
                type="email"
                required
                :disabled="emailLocked"
                :error="form.errors.email"
                :hint="emailLocked
                    ? 'Locked to the existing account\'s email so this links it instead of creating a duplicate.'
                    : 'Also used for the member\'s login (Google sign-in supported).'"
            />
            <TextInput
                v-model="form.mobile_number"
                name="mobile_number"
                label="Mobile Number"
                required
                inputmode="tel"
                placeholder="09171234567"
                :disabled="fromImis('mobile_number')"
                :error="form.errors.mobile_number"
                :hint="fromImis('mobile_number') ? 'From IMIS (their PDS) — kept in sync at each IMIS sign-in.' : null"
            />
        </div>

        <div class="grid gap-5 sm:grid-cols-2">
            <TextInput
                v-model="form.affiliations"
                name="affiliations"
                label="Affiliations"
                optional
                placeholder="Organizations or associations"
                :error="form.errors.affiliations"
            />
            <TextInput
                v-model="form.agency"
                name="agency"
                label="Agency"
                required
                uppercase
                placeholder="e.g. DEPED DIVISION OFFICE"
                :disabled="fromImis('agency')"
                :error="form.errors.agency"
            />
            <TextInput
                v-model="form.position"
                name="position"
                label="Position"
                optional
                uppercase
                :disabled="fromImis('position')"
                :hint="fromImis('position') ? IMIS_HINT : null"
                :error="form.errors.position"
            />
        </div>

        <div class="grid gap-5 sm:grid-cols-2">
            <SelectInput
                v-model="form.testing_center_id"
                name="testing_center_id"
                label="Testing Center"
                :required="!isEmployee"
                :optional="isEmployee"
                :placeholder="isEmployee ? 'None — serves through their office' : 'Select a Testing Center'"
                :options="testingCenters.map((tc) => ({ value: tc.id, label: tc.name }))"
                :error="form.errors.testing_center_id"
                :hint="isEmployee
                    ? 'Commission employees serve through their office — regional office staff region-wide, field office staff across the centers their office covers. Leave blank unless this person serves one city only.'
                    : 'The city the member serves — this decides which staff can see and manage them.'"
            />

            <SelectInput
                v-model="form.field_office_id"
                name="field_office_id"
                label="Field Office"
                optional
                placeholder="Not a CSC employee"
                :options="officesForSelectedCenter.map((fo) => ({ value: fo.id, label: fo.name }))"
                :error="form.errors.field_office_id"
                hint="Only for members who are also CSC staff. Leave blank for external test administrators."
            />
        </div>

        <FileInput
            v-model="form.photo"
            name="photo"
            label="ID Photo"
            optional
            compress
            accept="image/*"
            :error="form.errors.photo"
            hint="JPG or PNG, max 2 MB. If the member signs in with Google, their Google photo is preferred on the ID."
        />

        <template v-if="statuses">
            <SelectInput
                v-model="form.status"
                name="status"
                label="Accreditation Status"
                required
                :options="statuses"
                :error="form.errors.status"
            />
            <TextInput
                v-if="form.status === 'disqualified'"
                v-model="form.disqualification_remarks"
                name="disqualification_remarks"
                label="Disqualification Remarks"
                required
                :error="form.errors.disqualification_remarks"
            />
        </template>
    </div>
</template>
