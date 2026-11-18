<script setup>
import { ref, useId } from 'vue';
import { compressImage } from '@/Utils/compressImage';
import Spinner from '@cscro8/ui/Components/UI/Spinner.vue';
import HelperText from '@cscro8/ui/Components/Forms/HelperText.vue';
import InputError from '@cscro8/ui/Components/Forms/InputError.vue';

const model = defineModel({ type: File, default: null });

const props = defineProps({
    label: { type: String, required: true },
    /** The form field key — see the note on TextInput's `name`. */
    name: { type: String, default: null },
    accept: { type: String, default: null },
    error: { type: String, default: null },
    hint: { type: String, default: null },
    required: { type: Boolean, default: false },
    optional: { type: Boolean, default: false },
    // Opt-in: downscale + re-encode image selections before upload. Used for
    // ID-photo fields where a raw phone photo is far larger than needed.
    compress: { type: Boolean, default: false },
});

const id = useId();
const optimizing = ref(false);

const onChange = async (event) => {
    const file = event.target.files[0] ?? null;

    if (file && props.compress) {
        optimizing.value = true;
        try {
            model.value = await compressImage(file);
        } finally {
            optimizing.value = false;
        }
        return;
    }

    model.value = file;
};
</script>

<!-- The kit's field look (form-control edge, the file button as a quiet
     secondary button), label, helper and error lines. PROCTAD's photo
     compression is unchanged. -->
<template>
    <div>
        <label :for="id" class="mb-1 block text-sm font-medium text-text">
            {{ label }}
            <span v-if="required" class="text-danger-fg" aria-hidden="true">*</span>
            <span v-if="optional" class="font-normal text-text-muted">(optional)</span>
        </label>
        <input
            :id="id"
            :name="name ?? undefined"
            type="file"
            :accept="accept"
            class="form-control block w-full cursor-pointer text-text-muted file:mr-3 file:cursor-pointer file:rounded-l-md file:border-0 file:border-r file:border-border file:bg-surface-muted file:px-3 file:py-2 file:text-sm file:font-medium file:text-text hover:file:bg-info-bg"
            :aria-invalid="!!error || undefined"
            :aria-describedby="error ? `${id}-error` : (hint ? `${id}-hint` : undefined)"
            @change="onChange"
        >
        <p v-if="optimizing" class="mt-1 flex items-center gap-1.5 text-sm text-link" role="status" aria-live="polite">
            <Spinner size="sm" label="" />
            Optimizing photo…
        </p>
        <InputError v-else-if="error" :id="`${id}-error`" :message="error" />
        <HelperText v-else-if="hint" :id="`${id}-hint`">{{ hint }}</HelperText>
    </div>
</template>
