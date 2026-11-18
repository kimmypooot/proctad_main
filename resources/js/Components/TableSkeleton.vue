<script setup>
defineProps({
    rows: { type: Number, default: 5 },
    columns: { type: Number, default: 5 },
});
</script>

<!-- The shared kit's skeleton (@cscro8/ui): a flat tinted block that fades in
     and out, holding still for people who ask for less motion. -->
<template>
    <tr v-for="r in rows" :key="r">
        <td v-for="c in columns" :key="c">
            <div class="skeleton h-4 motion-reduce:animate-none" :style="{ width: c === 1 ? '70%' : '45%' }" />
        </td>
    </tr>
</template>
