<script setup>
import { useId } from 'vue';
import InputError from '@cscro8/ui/Components/Forms/InputError.vue';

const model = defineModel({ type: Boolean, default: false });

defineProps({
    /** The form field key — see the note on TextInput's `name`. */
    name: { type: String, default: null },
    error: { type: String, default: null },
    disabled: { type: Boolean, default: false },
});

const id = useId();
</script>

<template>
    <div>
        <label :for="id" class="flex items-start gap-3" :class="disabled ? 'cursor-not-allowed opacity-60' : 'cursor-pointer'">
            <input
                :id="id"
                v-model="model"
                :name="name ?? undefined"
                type="checkbox"
                :disabled="disabled"
                :aria-invalid="!!error || undefined"
                :aria-describedby="error ? `${id}-error` : undefined"
                class="mt-0.5 h-4 w-4 shrink-0 rounded-sm border-border-strong text-link accent-primary focus:ring-2 focus:ring-focus-ring"
            >
            <span class="text-sm leading-relaxed text-text">
                <slot />
            </span>
        </label>
        <InputError v-if="error" :id="`${id}-error`" :message="error" />
    </div>
</template>
