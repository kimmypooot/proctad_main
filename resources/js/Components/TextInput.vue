<script setup>
import { computed, ref, useId } from 'vue';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';
import Tooltip from '@cscro8/ui/Components/UI/Tooltip.vue';
import HelperText from '@cscro8/ui/Components/Forms/HelperText.vue';
import InputError from '@cscro8/ui/Components/Forms/InputError.vue';
import DatePicker from '@cscro8/ui/Components/Forms/DatePicker.vue';

const model = defineModel({ type: [String, Number], default: '' });

const props = defineProps({
    label: { type: String, required: true },
    /**
     * The form field key (e.g. `first_name`). The `id` is a generated `useId()`
     * and so can't be targeted from outside, which is what FormErrorSummary and
     * `focusFirstError()` need to move focus to a field the server rejected.
     * Also lets the browser's autofill recognise the field.
     */
    name: { type: String, default: null },
    type: { type: String, default: 'text' },
    error: { type: String, default: null },
    hint: { type: String, default: null },
    required: { type: Boolean, default: false },
    optional: { type: Boolean, default: false },
    autocomplete: { type: String, default: null },
    placeholder: { type: String, default: null },
    inputmode: { type: String, default: null },
    min: { type: String, default: null },
    max: { type: String, default: null },
    /** Character limit. Declared as a prop because fallthrough attributes land
     *  on the outer wrapper, not the `<input>` — see `inputClass` below. */
    maxlength: { type: [String, Number], default: null },
    /** AppIcon name shown inside the field, on the left. Added because search
     *  boxes wanting one were hand-rolled instead — three copies of raw markup
     *  that each lost the label/input association this component provides. */
    icon: { type: String, default: null },
    /** Extra classes for the `<input>` itself — plain `class` on this component lands on the outer wrapper instead. */
    inputClass: { type: String, default: '' },
    disabled: { type: Boolean, default: false },
    /** Tooltip text shown beside the label via an info icon. */
    tooltip: { type: String, default: null },
    /**
     * Uppercase what is typed, for fields the server stores uppercase anyway
     * (see Member/OtherExaminationPersonnel's mutators). It transforms the
     * bound value rather than applying `text-transform`, so what the field
     * shows is what will be saved — a CSS-only version leaves the form
     * disagreeing with the record the moment it is submitted.
     */
    uppercase: { type: Boolean, default: false },
});

const id = useId();
const showPassword = ref(false);

// A computed proxy rather than an @input handler, so v-model keeps its own
// IME/composition handling instead of us fighting it with a second listener.
//
// The getter transforms too, not just the setter: a prefilled value (a staff
// account's name and agency, say) arrives in whatever case it is stored in, and
// the server will uppercase it on write regardless — so showing it as typed
// would reintroduce exactly the mismatch this prop exists to remove.
const cased = (input) => (props.uppercase && typeof input === 'string' ? input.toUpperCase() : input);
const value = computed({
    get: () => cased(model.value),
    set: (next) => {
        model.value = cased(next);
    },
});

const usesPicker = computed(() => ['date', 'month', 'time', 'datetime-local'].includes(props.type));
const isPassword = computed(() => props.type === 'password');
const inputType = computed(() => (isPassword.value && showPassword.value ? 'text' : props.type));
const describedBy = computed(() => {
    if (props.error) return `${id}-error`;
    if (props.hint) return `${id}-hint`;
    return undefined;
});
</script>

<!--
    The field in the shared kit's look (@cscro8/ui): `form-control` (edge,
    surface, hover and focus, the red edge on aria-invalid), the kit's label,
    helper text and error line. PROCTAD's behaviour is kept — uppercase as
    typed, the password eye, the tooltip, `name` for the error summary.
-->
<template>
    <div>
        <label :for="id" class="mb-1 inline-flex items-center gap-1 text-sm font-medium text-text">
            {{ label }}
            <span v-if="required" class="text-danger-fg" aria-hidden="true">*</span>
            <span v-if="optional" class="font-normal text-text-muted">(optional)</span>
            <Tooltip v-if="tooltip" :label="tooltip" class="-ml-0.5">
                <Icon name="information-circle" size="sm" class="text-text-muted" />
            </Tooltip>
        </label>

        <div class="relative">
            <Icon
                v-if="icon"
                :name="icon"
                size="sm"
                class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-text-muted"
            />

            <DatePicker
                v-if="usesPicker"
                :id="id"
                :name="name ?? undefined"
                :model-value="String(model ?? '')"
                :type="type"
                :min="min"
                :max="max"
                :required="required"
                :disabled="disabled"
                :invalid="!!error"
                :placeholder="placeholder"
                :aria-label="label"
                :aria-describedby="describedBy"
                @update:model-value="model = $event"
            />
            <input
                v-else
                :id="id"
                v-model="value"
                :name="name ?? undefined"
                :type="inputType"
                :required="required"
                :disabled="disabled"
                :autocomplete="autocomplete ?? undefined"
                :placeholder="placeholder ?? undefined"
                :inputmode="inputmode ?? undefined"
                :min="min ?? undefined"
                :max="max ?? undefined"
                :maxlength="maxlength ?? undefined"
                :aria-invalid="!!error || undefined"
                :aria-describedby="describedBy"
                class="form-control block w-full px-3 py-2 placeholder:text-text-muted/70 max-sm:min-h-11"
                :class="[isPassword ? 'pr-11' : '', icon ? 'pl-9' : '', inputClass]"
            >

            <button
                v-if="isPassword"
                type="button"
                class="absolute inset-y-0 right-0 flex w-10 items-center justify-center rounded-r-md text-text-muted transition-colors hover:text-text focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring"
                :aria-label="showPassword ? 'Hide password' : 'Show password'"
                :aria-pressed="showPassword"
                @click="showPassword = !showPassword"
            >
                <Icon :name="showPassword ? 'eyeSlash' : 'eye'" size="md" />
            </button>
        </div>

        <InputError v-if="error" :id="`${id}-error`" :message="error" />
        <HelperText v-else-if="hint" :id="`${id}-hint`">{{ hint }}</HelperText>
    </div>
</template>
