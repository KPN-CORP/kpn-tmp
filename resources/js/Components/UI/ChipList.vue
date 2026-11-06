<script setup lang="ts">
/**
 * A list of short values as chips, capped so one row cannot swallow the table.
 *
 * A master training may be offered at every site of a business unit — 146 of
 * them locally — and rendering them all made a single row taller than the
 * viewport. Only the first few show; the rest are one click away and collapse
 * again, so the cell stays a cell while the data stays reachable.
 */
import { computed, ref } from 'vue'
import { useLocale } from '@/Composables/useLocale'

const props = withDefaults(
    defineProps<{
        items: string[]
        /** How many to show before collapsing the rest. */
        limit?: number
        /** Font Awesome classes for a small leading icon on each chip. */
        icon?: string
        /** Tailwind classes for the chip itself. */
        chipClass?: string
    }>(),
    {
        limit: 5,
        icon: '',
        chipClass: 'bg-slate-100 text-slate-600',
    },
)

const { t } = useLocale()

const expanded = ref(false)

const hidden = computed(() => Math.max(0, props.items.length - props.limit))
const shown = computed(() => (expanded.value ? props.items : props.items.slice(0, props.limit)))
</script>

<template>
    <div v-if="items.length" class="flex flex-wrap items-center gap-1">
        <span
            v-for="(item, i) in shown"
            :key="i"
            class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium"
            :class="chipClass"
        >
            <i v-if="icon" :class="icon" class="text-[9px]" />
            {{ item }}
        </span>

        <button
            v-if="hidden > 0"
            type="button"
            class="inline-flex items-center gap-1 rounded-full border border-dashed border-slate-300 px-2 py-0.5 text-xs font-medium text-slate-500 transition hover:border-slate-400 hover:text-slate-700"
            @click.stop="expanded = !expanded"
        >
            {{ expanded ? t.common.showFewer : t.common.andMore.replace('{n}', String(hidden)) }}
        </button>
    </div>
    <span v-else class="text-xs italic text-slate-300">&#8212;</span>
</template>
