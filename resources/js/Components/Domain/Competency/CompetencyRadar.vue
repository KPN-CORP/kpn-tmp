<script setup lang="ts">
/**
 * The assessment radar: one axis per competency, the target and the level
 * reached as two polygons, scaled to the longest ladder. Fewer than three
 * axes is a line, not a shape, so nothing is drawn — the table says it better.
 */
import { computed } from 'vue'
import { useLocale } from '@/Composables/useLocale'
import { useCompetencyLabels } from '@/Components/Domain/Competency/useCompetencyLabels'
import type { ScoreView } from '@/Components/Domain/Competency/types'

const props = defineProps<{
    scores: ScoreView[]
    /** The number of rungs the outer ring stands for. */
    max: number
}>()

const { t } = useLocale()
const { localName } = useCompetencyLabels()

const RADAR = { cx: 130, cy: 130, r: 95 }

const radarMax = computed(() => Math.max(1, props.max))

const hasRadar = computed(() => props.scores.length >= 3)

function radarPoint(index: number, value: number) {
    const angle = -Math.PI / 2 + (index * 2 * Math.PI) / props.scores.length
    const radius = (Math.min(value, radarMax.value) / radarMax.value) * RADAR.r
    return { x: RADAR.cx + radius * Math.cos(angle), y: RADAR.cy + radius * Math.sin(angle) }
}

function polygon(values: number[]): string {
    return values.map((v, i) => {
        const p = radarPoint(i, v)
        return `${p.x},${p.y}`
    }).join(' ')
}

const rings = computed(() => Array.from({ length: radarMax.value }, (_, i) => i + 1))
const axisEndpoints = computed(() => props.scores.map((_, i) => radarPoint(i, radarMax.value)))

// Labels are the competency's name, which runs longer than a code — so a long
// one wraps onto a second line, and anything past that is cut with an ellipsis
// (the full name is in the table beside the chart, and in the tooltip).
const LABEL_LINE = 16

function wrapLabel(text: string): string[] {
    const lines: string[] = []
    let line = ''

    for (const word of text.split(/\s+/).filter(Boolean)) {
        if (line && (line + ' ' + word).length > LABEL_LINE) {
            lines.push(line)
            line = word
        } else {
            line = line ? `${line} ${word}` : word
        }
    }
    if (line) lines.push(line)

    if (lines.length <= 2) return lines
    const second = lines.slice(1).join(' ')
    return [lines[0], second.length > LABEL_LINE ? `${second.slice(0, LABEL_LINE - 1)}…` : second]
}

const axisLabels = computed(() =>
    props.scores.map((s, i) => {
        const p = radarPoint(i, radarMax.value * 1.12)
        const anchor = p.x < RADAR.cx - 5 ? 'end' : p.x > RADAR.cx + 5 ? 'start' : 'middle'
        const name = localName(s)
        const lines = wrapLabel(name)
        // Centre a two-line label on its point; push top/bottom labels away
        // from the chart so they don't sit on the outer ring.
        const above = p.y < RADAR.cy - RADAR.r * 0.9
        const below = p.y > RADAR.cy + RADAR.r * 0.9
        const y = above ? p.y - (lines.length - 1) * 8 : below ? p.y : p.y - (lines.length - 1) * 4
        return { name, lines, x: p.x, y, anchor }
    }),
)
</script>

<template>
    <svg v-if="hasRadar" viewBox="-50 -5 360 270" class="w-full max-w-[380px]">
        <polygon
            v-for="ring in rings"
            :key="`ring-${ring}`"
            :points="polygon(scores.map(() => ring))"
            fill="none"
            stroke="#e2e8f0"
            stroke-width="1"
        />
        <line
            v-for="(p, i) in axisEndpoints"
            :key="`axis-${i}`"
            :x1="RADAR.cx" :y1="RADAR.cy" :x2="p.x" :y2="p.y"
            stroke="#e2e8f0" stroke-width="1"
        />
        <polygon
            :points="polygon(scores.map((s) => s.target.sequence))"
            fill="rgba(239,68,68,0.15)" stroke="rgb(239,68,68)" stroke-width="1.5"
        />
        <polygon
            :points="polygon(scores.map((s) => s.achieved.sequence))"
            fill="rgba(59,130,246,0.15)" stroke="rgb(59,130,246)" stroke-width="1.5"
        />
        <text
            v-for="(l, i) in axisLabels"
            :key="`lbl-${i}`"
            :x="l.x" :y="l.y" :text-anchor="l.anchor"
            class="fill-slate-500"
            style="font-size: 7.5px"
            dominant-baseline="middle"
        >
            <title>{{ l.name }}</title>
            <tspan
                v-for="(line, k) in l.lines"
                :key="k"
                :x="l.x"
                :dy="k === 0 ? 0 : 8"
            >{{ line }}</tspan>
        </text>
    </svg>
    <div v-if="hasRadar" class="mt-2 flex gap-4 text-xs">
        <span class="flex items-center gap-1"><span class="inline-block h-2.5 w-2.5 rounded-sm bg-red-500" /> {{ t.competency.target }}</span>
        <span class="flex items-center gap-1"><span class="inline-block h-2.5 w-2.5 rounded-sm bg-blue-500" /> {{ t.competency.actual }}</span>
    </div>
</template>
