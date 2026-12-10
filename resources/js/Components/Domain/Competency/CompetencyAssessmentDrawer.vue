<script setup lang="ts">
/**
 * The competency-assessment input drawer: the assessment (date, proposed
 * grade, priority) and a score per competency of the proposed grade's Matrix
 * Grade. A score off its target (Strength / Area of Development) carries a
 * required description and shows its gap; an Area of Development also carries,
 * right under it, the development plan that goes into the employee's IDP on
 * save. The verdict is mirrored live from the grade's own
 * cut-offs; the server computes the stored one (CompetencyAssessmentService).
 *
 * The page opens it through `open()` with the assessment being viewed.
 */
import { computed, nextTick, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import Drawer from '@/Components/Domain/Drawer.vue'
import UnsavedChangesDialog from '@/Components/Domain/UnsavedChangesDialog.vue'
import DateInput from '@/Components/UI/DateInput.vue'
import SearchableSelect from '@/Components/UI/SearchableSelect.vue'
import FormSection from '@/Components/UI/FormSection.vue'
import AssessmentPlanCard from '@/Components/Domain/Competency/AssessmentPlanCard.vue'
import { blankPlan, useAssessmentPlans } from '@/Components/Domain/Competency/useAssessmentPlans'
import { useCompetencyLabels } from '@/Components/Domain/Competency/useCompetencyLabels'
import { VERDICT_TONE, verdictFor } from '@/Components/Domain/verdictRange'
import { useLocale } from '@/Composables/useLocale'
import { seedForm, useUnsavedGuard } from '@/Composables/useUnsavedGuard'
import { route } from '@/Config/route'
import type { AssessmentPlanOptions } from '@/types/idp'
import { SCORE_STATUS_STYLE, scoreStatus, type ScoreStatus } from '@/Components/Domain/Competency/scoreStatus'
import type {
    Assessment,
    AssessmentMatrix,
    FormRow,
    MatrixCompetency,
    PlanDraft,
    StoredPlan,
} from '@/Components/Domain/Competency/types'

const props = defineProps<{
    employeeId: string
    assessments: Assessment[]
    matrix: AssessmentMatrix
    /** Null when the viewer may not plan (no active cycle data shipped). */
    planOptions?: AssessmentPlanOptions | null
    /** May change / remove the plans an assessment created (edit_assessment_idp). */
    canEditPlans?: boolean
}>()

const { t } = useLocale()
const { localName, levelLabel, fitText } = useCompetencyLabels()

function today(): string {
    return new Date().toISOString().slice(0, 10)
}

function blankAssessment() {
    return {
        employee_id: props.employeeId,
        assessment_date: today(),
        proposed_grade: '',
        priority_for_development: 'No',
        // competency id => level id reached (0 = level 0); missing = not scored yet.
        achieved: {} as Record<string, number>,
        // competency id => the assessor's description; required off target.
        descriptions: {} as Record<string, string>,
        // competency id => the IDP plan for it. Seeded for every competency so
        // the fields exist before they are needed; only cards are posted.
        plans: Object.fromEntries(
            props.matrix.competencies.map((c) => [String(c.id), blankPlan(today())]),
        ) as Record<string, PlanDraft>,
    }
}

const form = useForm(blankAssessment())

const show = ref(false)
// Suppresses the year watcher while a stored assessment is being loaded.
const loading = ref(false)

// --- The proposed grade's matrix ---------------------------------------------

const competencyById = computed(() => new Map<number, MatrixCompetency>(props.matrix.competencies.map((c) => [c.id, c])))

const formYear = computed(() => (form.assessment_date ? new Date(form.assessment_date).getFullYear() : null))

const gradesForYear = computed(() => props.matrix.grades.filter((g) => g.period === formYear.value))

const gradeOptions = computed(() =>
    gradesForYear.value.map((g) => ({
        value: g.grade,
        label: g.grade,
        // The unit / position, when the matrix that applies is narrowed to them.
        description: [
            t.value.competency.competencyCount.replace('{n}', String(g.targets.length)),
            g.business_unit,
            g.position,
        ].filter(Boolean).join(' · '),
    })),
)

const formMatrix = computed(() => gradesForYear.value.find((g) => g.grade === form.proposed_grade) ?? null)

// A grade with no matrix in the newly chosen year is dropped. Picks are keyed
// by competency, so the ones the new grade shares carry over.
watch(formYear, () => {
    if (loading.value) return
    if (form.proposed_grade && !gradesForYear.value.some((g) => g.grade === form.proposed_grade)) {
        form.proposed_grade = ''
    }
})

// --- Scoring ---------------------------------------------------------------------

const formRows = computed<FormRow[]>(() =>
    (formMatrix.value?.targets ?? []).map((target) => {
        const competency = competencyById.value.get(target.competency_id)
        const stored = form.achieved[String(target.competency_id)]
        return {
            competency,
            competencyId: target.competency_id,
            targetSequence: target.target_sequence,
            options: (competency?.levels ?? []).filter((l) => l.is_active || l.id === stored),
        }
    }),
)

function achievedSequence(row: FormRow): number | null {
    const id = form.achieved[String(row.competencyId)]
    if (id === undefined) return null
    if (id === 0) return 0
    return row.competency?.levels.find((l) => l.id === id)?.sequence ?? 0
}

function rowMet(row: FormRow): boolean | null {
    const seq = achievedSequence(row)
    return seq === null ? null : seq >= row.targetSequence
}

/** Strength / Meet / Area of Development, or null while not scored. */
function rowStatus(row: FormRow): ScoreStatus | null {
    const seq = achievedSequence(row)
    return seq === null ? null : scoreStatus(seq, row.targetSequence)
}

function rowStatusLabel(row: FormRow): string {
    const status = rowStatus(row)
    if (status === null) return t.value.competency.plan.notScored
    return status === 'strength' ? t.value.competency.strength
        : status === 'meet' ? t.value.competency.meet
        : t.value.competency.areaOfDevelopment
}

/** Levels above (+) or below (-) the target, or null while not scored. */
function rowGap(row: FormRow): number | null {
    const seq = achievedSequence(row)
    return seq === null ? null : seq - row.targetSequence
}

function gapText(gap: number): string {
    return gap > 0 ? `+${gap}` : gap < 0 ? `−${-gap}` : '0'
}

/** Strength and Area of Development need a description; a Meet does not. */
function needsDescription(row: FormRow): boolean {
    const status = rowStatus(row)
    return status === 'strength' || status === 'development'
}

const missingDescriptions = computed(
    () => formRows.value.filter((r) => needsDescription(r) && !(form.descriptions[String(r.competencyId)] ?? '').trim()).length,
)

function pick(row: FormRow, levelId: number) {
    form.achieved = { ...form.achieved, [String(row.competencyId)]: levelId }
}

const unscored = computed(() => formRows.value.filter((r) => achievedSequence(r) === null).length)

const liveFit = computed(() => {
    const total = formRows.value.length
    const met = formRows.value.filter((r) => rowMet(r) === true).length
    // Judged by the proposed grade's own cut-offs, as the server will.
    return { met, total, status: unscored.value ? null : verdictFor(met, total, formMatrix.value) }
})

// The scoring rows grouped by competency type, keeping each row's index in
// formRows (the server reports errors as `scores.{index}`).
const scoreGroups = computed(() => {
    const groups = new Map<string, { row: FormRow; index: number }[]>()
    formRows.value.forEach((row, index) => {
        const type = row.competency?.competency_type || t.value.competency.plan.untyped
        if (!groups.has(type)) groups.set(type, [])
        groups.get(type)!.push({ row, index })
    })
    return [...groups].map(([type, rows]) => ({ type, rows }))
})

function targetLabel(row: FormRow): string {
    return levelLabel(row.competency?.levels.find((l) => l.sequence === row.targetSequence))
}

// --- Development plans -----------------------------------------------------------

// Plans this year's assessment already created for the competency.
function existingPlans(row: FormRow): StoredPlan[] {
    const existing = props.assessments.find((a) => a.period === formYear.value && !a.legacy)
    return existing?.scores.find((s) => s.competency_id === row.competencyId)?.plans ?? []
}

// Plans follow the matrix: saving against a grade that no longer lists a
// competency removes the plans this assessment made for it (the server refuses
// when one of them has its result submitted).
const droppedByGrade = computed(() => {
    if (!formMatrix.value) return null
    const existing = props.assessments.find((a) => a.period === formYear.value && !a.legacy)
    const inMatrix = new Set(formMatrix.value.targets.map((t) => t.competency_id))
    const dropped = (existing?.scores ?? []).filter((s) => !inMatrix.has(s.competency_id) && (s.planned ?? 0) > 0)
    if (!dropped.length) return null
    return {
        count: dropped.reduce((n, s) => n + (s.planned ?? 0), 0),
        names: dropped.map((s) => localName(s)).join(', '),
    }
})

const plans = useAssessmentPlans({
    form,
    rows: formRows,
    rowMet,
    existingPlans,
    options: () => props.planOptions,
    canEdit: () => !!props.canEditPlans,
    today,
})

const { cards, canReplan, startReplan, plannedCount, incomplete, newPlanTotal, replanTotal } = plans

/** The row has a plan block under it: a new plan, or plans being re-planned. */
function isCard(row: FormRow): boolean {
    return cards.value.some((c) => c.competencyId === row.competencyId)
}

// --- Errors, open / close, submit ------------------------------------------------

// The server reports on `scores.*`, which the form posts via transform() and
// so does not declare.
const serverErrors = computed(() => form.errors as Record<string, string>)

function rowError(index: number): string | undefined {
    return serverErrors.value[`scores.${index}.achieved_level_id`]
}

function descriptionError(index: number): string | undefined {
    return serverErrors.value[`scores.${index}.description`]
}

/** Open on the year being viewed when it has a scored assessment, else a new one. */
function open(current: Assessment | null) {
    const existing = current && !current.legacy ? current : null

    loading.value = true
    seedForm(form, {
        ...blankAssessment(),
        assessment_date: existing?.assessment_date ?? today(),
        proposed_grade: existing?.proposed_grade ?? current?.proposed_grade ?? '',
        priority_for_development: existing?.priority_for_development ?? current?.priority_for_development ?? 'No',
        achieved: Object.fromEntries((existing?.scores ?? []).map((s) => [String(s.competency_id), s.achieved.id ?? 0])),
        descriptions: Object.fromEntries((existing?.scores ?? []).map((s) => [String(s.competency_id), s.description ?? ''])),
    })
    nextTick(() => (loading.value = false))

    show.value = true
}

function close() {
    show.value = false
    seedForm(form, blankAssessment())
}

// Closing throws the scoring away, so confirm first when there is something to
// lose. Backdrop click, Escape and Cancel all route through here.
const { confirming, requestClose, discard } = useUnsavedGuard(form, close)

function submit() {
    form.transform((data) => ({
        employee_id: data.employee_id,
        assessment_date: data.assessment_date,
        proposed_grade: data.proposed_grade,
        priority_for_development: data.priority_for_development,
        // In the matrix's order, so `scores.{i}` errors land on the right row.
        scores: formRows.value.map((row) => ({
            competency_id: row.competencyId,
            achieved_level_id: data.achieved[String(row.competencyId)] ?? null,
            // Only off target; a Meet clears it.
            description: needsDescription(row) ? (data.descriptions[String(row.competencyId)] ?? '').trim() || null : null,
            ...plans.payloadFor(row, data.plans),
        })),
    }))

    form.post(route('competency.store'), {
        preserveScroll: true,
        onSuccess: () => close(),
    })
}

defineExpose({ open })
</script>

<template>
    <!-- Input drawer -->
    <Drawer :show="show" :title="t.competency.formTitle" max-width="max-w-3xl" @close="requestClose">
        <form id="competency-form" class="space-y-5" @submit.prevent="submit">
            <!-- 1. The assessment -->
            <FormSection
                :step="1"
                :title="t.competency.sectionAssessment"
                icon="fa-regular fa-calendar-check"
                :complete="!!form.assessment_date && !!formMatrix"
            >
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-slate-700">
                            {{ t.competency.assessmentDate }} <span class="text-red-500">*</span>
                        </label>
                        <DateInput v-model="form.assessment_date" :invalid="!!form.errors.assessment_date" />
                        <p v-if="form.errors.assessment_date" class="mt-1 text-xs text-red-600">{{ form.errors.assessment_date }}</p>
                    </div>
                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-slate-700">
                            {{ t.competency.proposedGrade }} <span class="text-red-500">*</span>
                        </label>
                        <SearchableSelect
                            v-if="gradeOptions.length"
                            v-model="form.proposed_grade"
                            :options="gradeOptions"
                            :placeholder="t.competency.pickProposedGrade"
                            :invalid="!!form.errors.proposed_grade"
                        />
                        <p v-else class="rounded-md border border-dashed border-border px-3 py-2 text-xs text-slate-400">
                            {{ t.competency.noMatrixForYear.replace('{year}', String(formYear ?? '')) }}
                        </p>
                        <p v-if="form.errors.proposed_grade" class="mt-1 text-xs text-red-600">{{ form.errors.proposed_grade }}</p>
                        <p v-else-if="droppedByGrade" class="mt-1 flex items-start gap-1.5 text-xs text-amber-700">
                            <i class="fa-solid fa-triangle-exclamation mt-0.5" />
                            {{ t.competency.plan.gradeDropsPlans
                                .replace('{n}', String(droppedByGrade.count))
                                .replace('{names}', droppedByGrade.names)
                                .replace('{grade}', form.proposed_grade) }}
                        </p>
                    </div>
                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-slate-700">{{ t.competency.priority }}</label>
                        <SearchableSelect
                            v-model="form.priority_for_development"
                            :options="[{ value: 'No', label: t.competency.priorityLabels.No }, { value: 'Yes', label: t.competency.priorityLabels.Yes }]"
                        />
                    </div>
                </div>
                <p v-if="gradeOptions.length && !form.errors.proposed_grade" class="-mt-2 text-xs text-slate-400">
                    {{ t.competency.proposedGradeHint }}
                </p>
            </FormSection>

            <!-- 2. Score each competency of the proposed grade's matrix -->
            <FormSection
                :step="2"
                :title="t.competency.sectionScores"
                icon="fa-solid fa-sliders"
                :complete="!!formMatrix && unscored === 0 && missingDescriptions === 0 && incomplete === 0"
            >
                <template #aside>
                    <span
                        v-if="liveFit.total"
                        class="shrink-0 rounded-full px-2.5 py-0.5 text-xs font-semibold"
                        :class="liveFit.status ? VERDICT_TONE[liveFit.status] : 'bg-slate-100 text-slate-500'"
                    >
                        {{ fitText(liveFit) }}<template v-if="liveFit.status"> · {{ t.competency[liveFit.status] }}</template>
                    </span>
                </template>

                <p v-if="serverErrors.scores" class="text-xs text-red-600">{{ serverErrors.scores }}</p>

                <p v-if="!formMatrix" class="rounded-md border border-dashed border-border px-3 py-6 text-center text-xs text-slate-400">
                    {{ t.competency.pickGradeFirst }}
                </p>

                <template v-else>
                    <p class="flex items-center gap-1.5 text-[11px] text-slate-500">
                        <span class="inline-block h-2.5 w-2.5 rounded-sm border-2 border-dashed border-amber-400" />
                        {{ t.competency.plan.targetMarker }}
                    </p>

                    <p v-if="planOptions?.package && cards.length" class="flex items-start gap-2 rounded-md bg-slate-50 px-3 py-2 text-xs text-slate-500">
                        <i class="fa-solid fa-lock mt-0.5 text-slate-400" />
                        {{ t.competency.plan.lockNote.replace('{cycle}', planOptions.package.name) }}
                    </p>

                    <div v-for="group in scoreGroups" :key="group.type" class="space-y-1.5">
                        <h5 class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">{{ group.type }}</h5>
                        <div class="divide-y divide-border/60 overflow-hidden rounded-lg border border-border">
                            <div
                                v-for="{ row, index } in group.rows"
                                :key="row.competencyId"
                                class="flex flex-wrap items-center gap-x-4 gap-y-2 px-3.5 py-2.5"
                                :class="rowMet(row) === false ? 'bg-amber-50/40' : rowStatus(row) === 'strength' ? 'bg-emerald-50/30' : ''"
                            >
                                <div class="min-w-0 flex-1">
                                    <div class="flex min-w-0 items-center gap-2 text-sm font-medium text-slate-700">
                                        <span v-if="row.competency?.code" class="shrink-0 rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-indigo-700">{{ row.competency.code }}</span>
                                        <span class="truncate">{{ row.competency ? localName(row.competency) : `#${row.competencyId}` }}</span>
                                    </div>
                                    <div class="text-[11px] text-slate-400">
                                        {{ t.competency.target }}: <span class="font-semibold text-slate-500">{{ targetLabel(row) }}</span>
                                    </div>
                                </div>

                                <!-- Level reached: 0, then the competency's own rungs -->
                                <div class="inline-flex overflow-hidden rounded-md border border-border bg-white">
                                    <button
                                        v-for="level in [{ id: 0, sequence: 0, code: null, name_en: t.competency.levelZero, name_id: null }, ...row.options]"
                                        :key="level.id"
                                        type="button"
                                        class="relative min-w-9 border-r border-border px-2.5 py-1 text-xs font-semibold transition last:border-r-0"
                                        :class="form.achieved[String(row.competencyId)] === level.id
                                            ? 'bg-primary text-white'
                                            : 'text-slate-500 hover:bg-slate-100'"
                                        :title="level.id ? localName(level) : t.competency.levelZero"
                                        @click="pick(row, level.id)"
                                    >
                                        <span
                                            v-if="level.sequence === row.targetSequence"
                                            class="pointer-events-none absolute inset-0.5 rounded border-2 border-dashed"
                                            :class="form.achieved[String(row.competencyId)] === level.id ? 'border-white/60' : 'border-amber-400'"
                                        />
                                        {{ level.sequence }}
                                    </button>
                                </div>

                                <span
                                    class="inline-flex w-36 shrink-0 items-center justify-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold"
                                    :class="rowStatus(row) === null ? 'bg-slate-100 text-slate-400' : SCORE_STATUS_STYLE[rowStatus(row)!].chip"
                                >
                                    <i :class="rowStatus(row) === null ? 'fa-regular fa-circle' : SCORE_STATUS_STYLE[rowStatus(row)!].icon" />
                                    {{ rowStatusLabel(row) }}
                                </span>

                                <!-- Gap: levels above (+) or below (-) the target -->
                                <span
                                    class="inline-flex w-12 shrink-0 justify-center rounded-md px-1.5 py-0.5 font-mono text-[11px] font-semibold tabular-nums"
                                    :class="rowGap(row) === null ? 'text-slate-300'
                                        : rowGap(row)! > 0 ? 'bg-emerald-50 text-emerald-700'
                                        : rowGap(row)! < 0 ? 'bg-amber-50 text-amber-700' : 'bg-slate-50 text-slate-500'"
                                    :title="t.competency.gap"
                                >
                                    {{ rowGap(row) === null ? '—' : gapText(rowGap(row)!) }}
                                </span>

                                <p v-if="rowError(index)" class="w-full text-xs text-red-600">{{ rowError(index) }}</p>

                                <!-- Off target: the assessor describes it -->
                                <div v-if="needsDescription(row)" class="w-full">
                                    <label class="mb-1 block text-xs font-medium text-slate-600">
                                        {{ t.competency.descriptionFor.replace('{name}', row.competency ? localName(row.competency) : `#${row.competencyId}`) }}
                                        <span class="text-red-500">*</span>
                                    </label>
                                    <textarea
                                        v-model="form.descriptions[String(row.competencyId)]"
                                        rows="2"
                                        maxlength="2000"
                                        class="w-full rounded-lg border bg-white px-3 py-2 text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary"
                                        :class="descriptionError(index) ? 'border-red-500' : 'border-border'"
                                        :placeholder="rowStatus(row) === 'strength' ? t.competency.descriptionStrength : t.competency.descriptionDevelopment"
                                    />
                                    <p v-if="descriptionError(index)" class="mt-1 text-xs text-red-600">{{ descriptionError(index) }}</p>
                                </div>

                                <!-- Area of Development: its plan, saved with the assessment -->
                                <div v-if="planOptions && isCard(row)" class="w-full">
                                    <p
                                        v-if="!planOptions.package"
                                        class="rounded-md border border-dashed border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-700"
                                    >
                                        {{ t.competency.plan.noCycle }}
                                    </p>
                                    <AssessmentPlanCard
                                        v-else
                                        :row="row"
                                        :plans="plans"
                                        :target-label="targetLabel(row)"
                                    />
                                </div>

                                <!-- Already planned by this year's assessment -->
                                <div
                                    v-else-if="plannedCount(row)"
                                    class="flex w-full items-center gap-2 rounded-md bg-violet-50 px-3 py-1.5 text-xs text-violet-700"
                                >
                                    <i class="fa-solid fa-clipboard-list" />
                                    <span>{{ t.competency.plan.inIdp.replace('{n}', String(plannedCount(row))) }}</span>
                                    <button
                                        v-if="canReplan"
                                        type="button"
                                        class="ml-auto inline-flex items-center gap-1 rounded-md border border-violet-200 bg-white px-2 py-0.5 font-semibold text-violet-700 hover:bg-violet-100"
                                        @click="startReplan(row)"
                                    >
                                        <i class="fa-solid fa-pen text-[10px]" />
                                        {{ t.competency.plan.editPlans }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </template>
            </FormSection>

        </form>
        <template #footer>
            <span v-if="formMatrix && unscored" class="mr-auto text-xs text-slate-400">
                {{ t.competency.stillToScore.replace('{n}', String(unscored)) }}
            </span>
            <span v-else-if="formMatrix && missingDescriptions" class="mr-auto text-xs text-amber-700">
                {{ t.competency.stillToDescribe.replace('{n}', String(missingDescriptions)) }}
            </span>
            <span v-else-if="formMatrix && incomplete" class="mr-auto text-xs text-amber-700">
                {{ t.competency.plan.stillToPlan.replace('{n}', String(incomplete)) }}
            </span>
            <span v-else-if="replanTotal && !newPlanTotal" class="mr-auto text-xs text-slate-500">
                <i class="fa-solid fa-pen text-sky-500" />
                {{ t.competency.plan.saveUpdates.replace('{n}', String(replanTotal)) }}
            </span>
            <span v-else-if="newPlanTotal" class="mr-auto text-xs text-slate-500">
                <i class="fa-solid fa-clipboard-list text-violet-500" />
                {{ t.competency.plan.saveAdds.replace('{n}', String(newPlanTotal)) }}
            </span>
            <button type="button" class="rounded-md border border-border px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50" @click="requestClose">
                {{ t.competency.cancel }}
            </button>
            <button
                type="submit"
                form="competency-form"
                :disabled="form.processing || !formMatrix || unscored > 0 || missingDescriptions > 0 || incomplete > 0"
                class="rounded-md bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-hover disabled:opacity-60"
            >
                {{ t.competency.save }}
            </button>
        </template>
    </Drawer>

    <!-- Unsaved-changes prompt, raised when the drawer is closed dirty. -->
    <UnsavedChangesDialog
        :show="confirming"
        @confirm="discard"
        @close="confirming = false"
    />
</template>
