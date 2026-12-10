<script setup lang="ts">
/**
 * Competency assessment on the profile, scored against the Matrix Grade of the
 * employee's proposed grade (Facecard Settings).
 *
 * The proposed grade + the assessment's year pick one matrix; each competency
 * in it is scored with the level reached on its own ladder, and is met when
 * that reaches the target. The verdict comes from the grade's own cut-offs,
 * snapshotted with the assessment (CompetencyAssessmentService).
 *
 * This component is the read-out — one year at a time, optionally compared
 * against another grade's matrix. Input lives in CompetencyAssessmentDrawer,
 * which also turns Areas of Development into IDP plans.
 *
 * Assessments made before the matrix existed carry no breakdown (`legacy`) and
 * read as a summary only.
 */
import { computed, ref, watch } from 'vue'
import SearchableSelect from '@/Components/UI/SearchableSelect.vue'
import CompetencyRadar from '@/Components/Domain/Competency/CompetencyRadar.vue'
import CompetencyAssessmentDrawer from '@/Components/Domain/Competency/CompetencyAssessmentDrawer.vue'
import { useCompetencyLabels } from '@/Components/Domain/Competency/useCompetencyLabels'
import { bands, bandText, VERDICT_TONE, verdictFor } from '@/Components/Domain/verdictRange'
import { useLocale } from '@/Composables/useLocale'
import { formatDate } from '@/Composables/useDate'
import type { AssessmentPlanOptions } from '@/types/idp'
import { SCORE_STATUS_STYLE, scoreStatus, type ScoreStatus } from '@/Components/Domain/Competency/scoreStatus'
import type { Assessment, AssessmentMatrix, ScoreView } from '@/Components/Domain/Competency/types'

export type { Assessment, AssessmentMatrix } from '@/Components/Domain/Competency/types'

const props = defineProps<{
    employeeId: string
    assessments: Assessment[]
    matrix: AssessmentMatrix
    canInput: boolean
    /** May change / remove the plans an assessment created (edit_assessment_idp). */
    canEditPlans?: boolean
    /** Null when the viewer may not input an assessment. */
    planOptions?: AssessmentPlanOptions | null
    /** Whether the viewer may see these two results (FacecardVisibility); the server blanks them otherwise. */
    showProposedGrade?: boolean
    showPriority?: boolean
}>()

const { t, locale } = useLocale()
const { localName, levelLabel, fitText } = useCompetencyLabels()

const drawer = ref<InstanceType<typeof CompetencyAssessmentDrawer> | null>(null)

function priorityLabel(value: string | null | undefined): string {
    if (!value) return t.value.facecard.profile.na
    return (t.value.competency.priorityLabels as Record<string, string>)[value] ?? value
}

const competencyById = computed(() => new Map(props.matrix.competencies.map((c) => [c.id, c])))

/**
 * --------------------------------------------------------------------------
 * Read-out — one assessment per year
 * --------------------------------------------------------------------------
 */

const periodOptions = computed(() =>
    props.assessments.map((a) => ({ value: String(a.period), label: String(a.period) })),
)

const selectedPeriod = ref<string>(props.assessments[0] ? String(props.assessments[0].period) : '')

// A save may add a year; keep the selection on something that exists.
watch(
    () => props.assessments.map((a) => a.period).join(','),
    () => {
        if (!props.assessments.some((a) => String(a.period) === selectedPeriod.value)) {
            selectedPeriod.value = props.assessments[0] ? String(props.assessments[0].period) : ''
        }
    },
)

const current = computed<Assessment | null>(
    () => props.assessments.find((a) => String(a.period) === selectedPeriod.value) ?? null,
)

const dateBadge = computed(() => {
    const a = current.value
    if (!a?.assessment_date) return null
    const d = new Date(a.assessment_date)
    const label = `${d.toLocaleString(locale.value === 'id' ? 'id-ID' : 'en-US', { month: 'long' })} ${d.getFullYear()}`
    const expired = new Date().getFullYear() - d.getFullYear() >= 2
    return expired
        ? { text: `${t.value.competency.expiredFrom} ${label}`, tone: 'bg-red-100 text-red-700' }
        : { text: `${t.value.competency.upToDateFrom} ${label}`, tone: 'bg-emerald-100 text-emerald-700' }
})

// --- Matrix Grade filter (as in the legacy facecard) ----------------------
//
// The read-out defaults to the assessment as it was made: the proposed grade's
// matrix, snapshotted on save. Picking another grade of the same year compares
// the levels the employee reached against THAT grade's targets and verdict
// ranges instead — "how would they fare at 4A?". A competency that grade
// expects but the assessment never scored counts as not met.

// '' = as assessed (the snapshot). Reset whenever the year changes.
const compareGrade = ref('')
watch(selectedPeriod, () => (compareGrade.value = ''))

const compareOptions = computed(() => {
    const a = current.value
    if (!a || a.legacy) return []
    const own = a.proposed_grade
    return [
        {
            value: '',
            // The proposed grade may be hidden from this viewer (FacecardVisibility);
            // then the default is named for what it is, not for the grade.
            label: own ? `${own} · ${t.value.competency.proposedTag}` : t.value.competency.asAssessed,
        },
        ...props.matrix.grades
            .filter((g) => g.period === a.period && g.grade !== own)
            .map((g) => ({ value: g.grade, label: g.grade })),
    ]
})

const comparedMatrix = computed(() =>
    compareGrade.value && current.value
        ? props.matrix.grades.find((g) => g.period === current.value!.period && g.grade === compareGrade.value) ?? null
        : null,
)

/** The assessor's descriptions, by competency — read whichever matrix the table compares against. */
const descriptionById = computed(
    () => new Map((current.value?.scores ?? []).map((s) => [s.competency_id, s.description ?? ''])),
)

/** "+1" / "−1" / "0": levels above or below the target. */
function gapText(s: ScoreView): string {
    const gap = (s.achieved.sequence ?? 0) - (s.target.sequence ?? 0)
    return gap > 0 ? `+${gap}` : gap < 0 ? `−${-gap}` : '0'
}

function gapTone(s: ScoreView): string {
    const gap = (s.achieved.sequence ?? 0) - (s.target.sequence ?? 0)
    return gap > 0 ? 'text-emerald-700' : gap < 0 ? 'text-amber-700' : 'text-slate-500'
}

/** Strength (above target), Meet (on it) or Area of Development (below). */
function statusOf(s: ScoreView): ScoreStatus {
    return scoreStatus(s.achieved.sequence ?? 0, s.target.sequence ?? 0)
}

function statusLabel(status: ScoreStatus): string {
    return status === 'strength' ? t.value.competency.strength
        : status === 'meet' ? t.value.competency.meet
        : t.value.competency.areaOfDevelopment
}

const scores = computed<ScoreView[]>(() => {
    const a = current.value
    if (!a) return []
    const matrix = comparedMatrix.value
    if (!matrix) return a.scores

    const reached = new Map(a.scores.map((s) => [s.competency_id, s.achieved]))

    return matrix.targets.map((target) => {
        const competency = competencyById.value.get(target.competency_id)
        const level = competency?.levels.find((l) => l.sequence === target.target_sequence) ?? null
        const achieved = reached.get(target.competency_id) ?? null
        return {
            competency_id: target.competency_id,
            code: competency?.code ?? null,
            name_en: competency?.name_en ?? null,
            name_id: competency?.name_id ?? null,
            competency_type: competency?.competency_type ?? null,
            target: {
                id: level?.id ?? null,
                sequence: target.target_sequence,
                code: level?.code ?? null,
                name_en: level?.name_en ?? null,
                name_id: level?.name_id ?? null,
            },
            achieved: achieved ?? { id: null, sequence: 0, code: null, name_en: null, name_id: null },
            assessed: achieved !== null,
            met: achieved !== null && achieved.sequence >= target.target_sequence,
        }
    })
})

const notAssessedCount = computed(() => scores.value.filter((s) => s.assessed === false).length)

// The fit the read-out shows: the assessment's own, or — when comparing — the
// one this grade's targets and verdict ranges give.
const fit = computed<Assessment['fit']>(() => {
    const a = current.value
    if (!a) return null
    const matrix = comparedMatrix.value
    if (!matrix) return a.fit
    const total = scores.value.length
    const met = scores.value.filter((s) => s.met).length
    const ranges = { recommended_min: matrix.recommended_min, need_development_min: matrix.need_development_min }
    return { met, total, status: verdictFor(met, total, ranges)!, ...ranges }
})

// The grade's three bands, as counts of competencies met ("5–6 met").
const fitRows = computed(() => {
    const f = fit.value
    if (!f) return []
    return bands(f, f.total).map((band) => ({
        key: band.key,
        label: t.value.competency[band.key],
        rule: bandText(band, t.value.competency),
    }))
})

// The radar's outer ring: the longest ladder among the competencies shown.
const radarMax = computed(() =>
    Math.max(
        1,
        ...scores.value.map(
            (s) => competencyById.value.get(s.competency_id)?.levels.length
                ?? Math.max(s.target.sequence, s.achieved.sequence),
        ),
    ),
)
</script>

<template>
    <section class="rounded-xl border border-border bg-white shadow-sm">
        <div class="flex items-center justify-between gap-3 rounded-t-xl border-b border-border px-5 py-3.5">
            <div class="flex items-center gap-2.5">
                <span class="h-5 w-1.5 shrink-0 rounded-full bg-primary" />
                <h3 class="font-semibold text-slate-800">{{ t.competency.title }}</h3>
            </div>
            <button
                v-if="canInput"
                type="button"
                class="inline-flex shrink-0 items-center gap-1.5 rounded-md bg-primary px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-primary-hover"
                @click="drawer?.open(current)"
            >
                <i class="fa-solid fa-plus" />
                {{ t.competency.add }}
            </button>
        </div>

        <div class="px-5 py-4">
            <p v-if="!assessments.length" class="py-6 text-center text-sm text-slate-400">
                {{ t.competency.empty }}
            </p>

            <template v-else>
                <!-- Header: which year, and what it was assessed against -->
                <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5 lg:items-end">
                    <div>
                        <label class="mb-1 block text-xs text-slate-500">{{ t.competency.period }}</label>
                        <SearchableSelect v-model="selectedPeriod" :options="periodOptions" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs text-slate-500">{{ t.competency.assessmentDate }}</label>
                        <div class="flex flex-wrap items-center gap-2 rounded-md border border-border bg-slate-50 px-3 py-2 text-sm text-slate-600">
                            {{ formatDate(current?.assessment_date) || t.facecard.profile.na }}
                            <span v-if="dateBadge" class="rounded px-1.5 py-0.5 text-[10px] font-medium" :class="dateBadge.tone">
                                {{ dateBadge.text }}
                            </span>
                        </div>
                    </div>
                    <div v-if="showProposedGrade">
                        <label class="mb-1 block text-xs text-slate-500">{{ t.competency.proposedGrade }}</label>
                        <div class="rounded-md border border-border bg-slate-50 px-3 py-2 text-sm font-semibold text-slate-700">
                            {{ current?.proposed_grade || t.facecard.profile.na }}
                        </div>
                    </div>
                    <div v-if="showPriority">
                        <label class="mb-1 block text-xs text-slate-500">{{ t.competency.priority }}</label>
                        <div class="rounded-md border border-border bg-slate-50 px-3 py-2 text-sm text-slate-600">
                            {{ priorityLabel(current?.priority_for_development) }}
                        </div>
                    </div>
                    <div v-if="compareOptions.length">
                        <label class="mb-1 block text-xs text-slate-500">{{ t.competency.matrixGrade }}</label>
                        <SearchableSelect v-model="compareGrade" :options="compareOptions" />
                    </div>
                </div>
                <hr class="mb-4 border-border">

                <!-- Made before the matrix: nothing to break down -->
                <div
                    v-if="current?.legacy"
                    class="flex items-start gap-3 rounded-lg border border-dashed border-border bg-slate-50 px-4 py-3 text-sm text-slate-500"
                >
                    <i class="fa-solid fa-clock-rotate-left mt-0.5 text-slate-400" />
                    <div>
                        <p class="font-medium text-slate-600">{{ t.competency.legacyTitle }}</p>
                        <p class="mt-0.5">{{ t.competency.legacyBody }}</p>
                        <p v-if="current.matrix_grade" class="mt-1 text-xs">
                            {{ t.competency.legacyMatrixGrade }}: <span class="font-semibold">{{ current.matrix_grade }}</span>
                        </p>
                    </div>
                </div>

                <p
                    v-if="!current?.legacy && comparedMatrix"
                    class="mb-4 flex items-start gap-2 rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-800"
                >
                    <i class="fa-solid fa-code-compare mt-0.5" />
                    <span>
                        {{ t.competency.comparingHint.replace('{grade}', comparedMatrix.grade) }}
                        <template v-if="notAssessedCount">
                            {{ t.competency.notAssessedHint.replace('{n}', String(notAssessedCount)) }}
                        </template>
                    </span>
                </p>

                <div v-if="current && !current.legacy" class="grid grid-cols-1 gap-6 lg:grid-cols-5">
                    <!-- Radar + verdict -->
                    <div class="flex flex-col items-center lg:col-span-2">
                        <!-- Wider than tall: the side labels are names, not codes. -->
                        <CompetencyRadar :scores="scores" :max="radarMax" />

                        <!-- Verdict bands -->
                        <div v-if="fit" class="mt-4 w-full max-w-[320px] space-y-1.5">
                            <p class="text-center text-sm font-semibold text-slate-700">{{ fitText(fit) }}</p>
                            <div
                                v-for="row in fitRows"
                                :key="row.key"
                                class="flex items-center justify-between rounded-md border px-3 py-1.5 text-xs"
                                :class="fit.status === row.key ? `${VERDICT_TONE[row.key]} border-transparent font-semibold` : 'border-border text-slate-500'"
                            >
                                <span>{{ row.label }}</span>
                                <span>{{ row.rule }}</span>
                            </div>
                        </div>
                    </div>

                    <!-- Per-competency breakdown -->
                    <div class="overflow-x-auto lg:col-span-3">
                        <table class="w-full border-collapse text-xs">
                            <thead class="bg-slate-50 text-slate-500">
                                <tr>
                                    <th class="border border-border px-2 py-1.5 text-left">{{ t.competency.competency }}</th>
                                    <th class="border border-border px-2 py-1.5 text-center">{{ t.competency.target }}</th>
                                    <th class="border border-border px-2 py-1.5 text-center">{{ t.competency.actual }}</th>
                                    <th class="border border-border px-2 py-1.5 text-center">{{ t.competency.gap }}</th>
                                    <th class="border border-border px-2 py-1.5 text-center">{{ t.competency.status }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="s in scores" :key="s.competency_id">
                                    <td class="border border-border px-2 py-1.5">
                                        <div class="font-medium text-slate-700">{{ localName(s) }}</div>
                                        <div v-if="s.competency_type" class="text-[11px] text-slate-400">{{ s.competency_type }}</div>
                                        <p
                                            v-if="descriptionById.get(s.competency_id)"
                                            class="mt-1 whitespace-pre-line text-[11px] leading-relaxed text-slate-600"
                                        >
                                            <i class="fa-regular fa-comment-dots mr-1 text-slate-300" />{{ descriptionById.get(s.competency_id) }}
                                        </p>
                                    </td>
                                    <td class="border border-border px-2 py-1.5 text-center text-slate-600" :title="s.target.name_en ?? ''">
                                        {{ levelLabel(s.target) }}
                                    </td>
                                    <td class="border border-border px-2 py-1.5 text-center text-slate-600" :title="s.achieved.name_en ?? ''">
                                        {{ s.assessed === false ? '—' : levelLabel(s.achieved) }}
                                    </td>
                                    <td
                                        class="border border-border px-2 py-1.5 text-center font-mono font-semibold tabular-nums"
                                        :class="s.assessed === false ? 'text-slate-300' : gapTone(s)"
                                    >
                                        {{ s.assessed === false ? '—' : gapText(s) }}
                                    </td>
                                    <td class="border border-border px-2 py-1.5 text-center">
                                        <span
                                            v-if="s.assessed === false"
                                            class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-500"
                                        >
                                            <i class="fa-solid fa-minus" />
                                            {{ t.competency.notAssessed }}
                                        </span>
                                        <span
                                            v-else
                                            class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold"
                                            :class="SCORE_STATUS_STYLE[statusOf(s)].chip"
                                        >
                                            <i :class="SCORE_STATUS_STYLE[statusOf(s)].icon" />
                                            {{ statusLabel(statusOf(s)) }}
                                        </span>
                                        <span
                                            v-if="s.planned"
                                            class="ml-1 inline-flex items-center gap-1 rounded-full bg-violet-50 px-2 py-0.5 text-[11px] font-semibold text-violet-700"
                                            :title="t.competency.plan.inIdpHint"
                                        >
                                            <i class="fa-solid fa-clipboard-list" />
                                            {{ t.competency.plan.inIdp.replace('{n}', String(s.planned)) }}
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </template>
        </div>

        <CompetencyAssessmentDrawer
            v-if="canInput"
            ref="drawer"
            :employee-id="employeeId"
            :assessments="assessments"
            :matrix="matrix"
            :plan-options="planOptions"
            :can-edit-plans="canEditPlans"
        />
    </section>
</template>
