<script setup>
import Icon from '@cscro8/ui/Components/UI/Icon.vue';

defineProps({
    icon: { type: String, required: true },
    label: { type: String, required: true },
});
</script>

<template>
    <!-- The kit Card's section heading: the icon in a brand-tinted chip. -->
    <div class="flex items-center gap-2.5">
        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-info-bg text-link ring-1 ring-inset ring-info-border" aria-hidden="true">
            <Icon :name="icon" size="sm" />
        </span>
        <h2 class="text-base font-semibold text-text">{{ label }}</h2>
    </div>
</template>
