<script setup>
import { computed, useId } from 'vue';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';
import HelperText from '@cscro8/ui/Components/Forms/HelperText.vue';
import InputError from '@cscro8/ui/Components/Forms/InputError.vue';

const model = defineModel({ type: [String, Number], default: '' });

const props = defineProps({
    label: { type: String, required: true },
    /** The form field key — see the note on TextInput's `name`. */
    name: { type: String, default: null },
    /** Array of strings or { value, label } objects */
    options: { type: Array, default: () => [] },
    error: { type: String, default: null },
    hint: { type: String, default: null },
    required: { type: Boolean, default: false },
    optional: { type: Boolean, default: false },
    placeholder: { type: String, default: 'Select an option' },
    disabled: { type: Boolean, default: false },
});

const id = useId();
const normalized = computed(() =>
    props.options.map((o) => (typeof o === 'object' ? o : { value: o, label: o })),
);

/** When every option carries a `group`, render <optgroup>s in first-seen order; otherwise a flat list. */
const grouped = computed(() => {
    if (!normalized.value.length || !normalized.value.every((o) => o.group)) return null;

    const byGroup = new Map();
    for (const opt of normalized.value) {
        if (!byGroup.has(opt.group)) byGroup.set(opt.group, { label: opt.group_label ?? opt.group, options: [] });
        byGroup.get(opt.group).options.push(opt);
    }

    return [...byGroup.values()];
});
</script>

<template>
    <div>
        <label :for="id" class="mb-1 block text-sm font-medium text-text">
            <slot name="label">
                {{ label }}
                <span v-if="required" class="text-danger-fg" aria-hidden="true">*</span>
                <span v-if="optional" class="font-normal text-text-muted">(optional)</span>
            </slot>
        </label>

        <div class="relative">
            <select
                :id="id"
                v-model="model"
                :name="name ?? undefined"
                :required="required"
                :disabled="disabled"
                :aria-invalid="!!error || undefined"
                :aria-describedby="error ? `${id}-error` : undefined"
                class="form-control block w-full appearance-none px-3 py-2 pr-9 max-sm:min-h-11"
            >
                <!-- Selectable on an optional field, so a value can be taken
                     back out again. Disabled elsewhere, where the placeholder is
                     a prompt rather than a choice: on a required field picking
                     it would only produce a validation error. -->
                <option value="" :disabled="!optional">{{ placeholder }}</option>
                <template v-if="grouped">
                    <optgroup v-for="group in grouped" :key="group.label" :label="group.label">
                        <option v-for="opt in group.options" :key="opt.value" :value="opt.value">
                            {{ opt.label }}
                        </option>
                    </optgroup>
                </template>
                <template v-else>
                    <option v-for="opt in normalized" :key="opt.value" :value="opt.value">
                        {{ opt.label }}
                    </option>
                </template>
            </select>
            <Icon name="chevron-down" size="sm" class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-text-muted" />
        </div>

        <InputError v-if="error" :id="`${id}-error`" :message="error" />
        <HelperText v-else-if="hint">{{ hint }}</HelperText>
    </div>
</template>
