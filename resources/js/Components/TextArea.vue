<script setup>
import { computed, useId } from 'vue';
import HelperText from '@cscro8/ui/Components/Forms/HelperText.vue';
import InputError from '@cscro8/ui/Components/Forms/InputError.vue';

const model = defineModel({ type: String, default: '' });

const props = defineProps({
    label: { type: String, required: true },
    /** The form field key — see the note on TextInput's `name`. */
    name: { type: String, default: null },
    error: { type: String, default: null },
    hint: { type: String, default: null },
    required: { type: Boolean, default: false },
    optional: { type: Boolean, default: false },
    rows: { type: Number, default: 4 },
    placeholder: { type: String, default: null },
    /** Caps input in the browser — set it to match the server's max: rule so the limit is hit before submit, not after. */
    maxlength: { type: Number, default: null },
});

const id = useId();
const describedBy = computed(() => {
    if (props.error) return `${id}-error`;
    if (props.hint) return `${id}-hint`;
    return undefined;
});
</script>

<template>
    <div>
        <label :for="id" class="mb-1 block text-sm font-medium text-text">
            {{ label }}
            <span v-if="required" class="text-danger-fg" aria-hidden="true">*</span>
            <span v-if="optional" class="font-normal text-text-muted">(optional)</span>
        </label>

        <textarea
            :id="id"
            v-model="model"
            :name="name ?? undefined"
            :rows="rows"
            :required="required"
            :maxlength="maxlength ?? undefined"
            :placeholder="placeholder ?? undefined"
            :aria-invalid="!!error || undefined"
            :aria-describedby="describedBy"
            class="form-control block w-full px-3 py-2 placeholder:text-text-muted/70"
        />

        <!-- The kit's error and helper lines, with the character count beside them. -->
        <div class="flex items-start justify-between gap-3">
            <InputError v-if="error" :id="`${id}-error`" :message="error" />
            <HelperText v-else-if="hint" :id="`${id}-hint`">{{ hint }}</HelperText>
            <span v-else />

            <span v-if="maxlength" class="mt-1 shrink-0 text-xs tabular-nums text-text-muted">
                {{ model.length }} / {{ maxlength }}
            </span>
        </div>
    </div>
</template>
