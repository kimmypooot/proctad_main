<script setup>
import { computed } from 'vue';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';

const model = defineModel({ type: String, required: true });

const props = defineProps({
    /** [{ key, label, description?, hint?, complete?: boolean }] */
    steps: { type: Array, required: true },
    ariaLabel: { type: String, default: 'Steps' },
});

const activeStep = computed(() => props.steps.find((step) => step.key === model.value));
</script>

<!-- The shared kit's tab look (@cscro8/ui Tabs): an underline that grows from the
     centre on hover and settles on the selected step. PROCTAD's StepTabs only
     switches the value; the page renders the step itself. -->
<template>
    <div>
        <!-- Step indicator -->
        <nav role="tablist" :aria-label="ariaLabel" class="flex gap-1 overflow-x-auto overflow-y-hidden border-b border-border">
            <button
                v-for="step in steps"
                :key="step.key"
                type="button"
                role="tab"
                :aria-selected="model === step.key"
                class="relative -mb-px flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-t-md px-3 py-2 text-sm font-medium transition-colors duration-150 after:absolute after:inset-x-0 after:bottom-0 after:h-0.5 after:origin-center after:rounded-full after:transition-transform after:duration-200 after:ease-standard hover:bg-surface-muted focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring motion-reduce:after:transition-none"
                :class="model === step.key
                    ? 'text-link after:scale-x-100 after:bg-primary'
                    : 'text-text-muted after:scale-x-0 after:bg-border-strong/50 hover:text-text hover:after:scale-x-100'"
                @click="model = step.key"
            >
                <Icon v-if="step.complete && model !== step.key" name="check" size="xs" class="text-success-fg" />
                {{ step.label }}
            </button>
        </nav>

        <p v-if="activeStep?.hint" class="mt-3 rounded-md border border-info-border bg-info-bg px-3 py-2 text-xs leading-relaxed text-info-fg">
            {{ activeStep.hint }}
        </p>
    </div>
</template>
