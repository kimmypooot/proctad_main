<script setup>
import { computed } from 'vue';
import TableSkeleton from './TableSkeleton.vue';

/**
 * The data table in the shared kit's look (@cscro8/ui): `table-card` (the
 * bordered, scrolling surface) and `data-table` (muted uppercase header,
 * hairline rows, the soft hover, the brand tint on a row marked
 * `data-selected`) — the same table IMIS shows. Row cells stay in the caller
 * (columns differ too much to abstract); BaseTable owns the wrapper and header.
 *
 * Two ways to declare the header:
 *   - pass `columns` (array of { label, class?, align?, srLabel? }) for the common case, or
 *   - use the `#head` slot to hand-build a <tr> of <th> (e.g. when a header cell holds a
 *     select-all checkbox). When `#head` is present, `columns` is ignored for rendering
 *     but still drives the loading skeleton's column count unless `skeletonColumns` is set.
 *
 * `loading` swaps the row slot for a TableSkeleton; the caller keeps its own empty state.
 */
const props = defineProps({
    columns: { type: Array, default: () => [] },
    loading: { type: Boolean, default: false },
    /**
     * Drop the bordered surface and let a caller-supplied wrapper own it. For a
     * table that sits inside a BaseCard under a caption row (the duplicate-member
     * groups) — the default chrome would draw a second border inside the card.
     */
    bare: { type: Boolean, default: false },
    skeletonRows: { type: Number, default: 5 },
    /** Override the skeleton's column count (defaults to the number of `columns`). */
    skeletonColumns: { type: Number, default: null },
});

const alignClass = {
    left: 'text-left',
    center: 'text-center',
    right: 'text-right',
};

const skeletonCols = computed(() => props.skeletonColumns ?? props.columns.length ?? 5);
</script>

<template>
    <div :class="bare ? 'overflow-x-auto' : 'table-card'">
        <table class="data-table min-w-full">
            <thead>
                <slot name="head">
                    <tr>
                        <th
                            v-for="(col, i) in columns"
                            :key="i"
                            :class="[col.class, col.align ? alignClass[col.align] : '']"
                        >
                            <span v-if="col.srLabel" class="sr-only">{{ col.label }}</span>
                            <template v-else>{{ col.label }}</template>
                        </th>
                    </tr>
                </slot>
            </thead>
            <tbody>
                <TableSkeleton v-if="loading" :rows="skeletonRows" :columns="skeletonCols" />
                <slot v-else />
            </tbody>
        </table>
    </div>
</template>
