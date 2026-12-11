<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'

import AppLayout from '@/Layouts/AppLayout.vue'
import PageHeader from '@/Components/UI/PageHeader.vue'
import Drawer from '@/Components/Domain/Drawer.vue'
import ConfirmDialog from '@/Components/Domain/ConfirmDialog.vue'
import UnsavedChangesDialog from '@/Components/Domain/UnsavedChangesDialog.vue'
import IconButton from '@/Components/UI/IconButton.vue'
import FormSection from '@/Components/UI/FormSection.vue'
import SearchableSelect, { type Option } from '@/Components/UI/SearchableSelect.vue'
import ClientTable, { type Column } from '@/Components/Domain/ClientTable.vue'
import { useLocale } from '@/Composables/useLocale'
import { seedForm, useUnsavedGuard } from '@/Composables/useUnsavedGuard'
import { useDeleteConfirm } from '@/Composables/useDeleteConfirm'
import { useMasterLabels } from '@/Composables/useMasterLabels'
import { formatDateTime } from '@/Composables/useDate'
import { route } from '@/Config/route'
import {
    bands,
    bandText,
    rangeProblems,
    suggestRanges,
    VERDICT_BAR,
    VERDICT_TONE,
    verdictFor,
    type RangeProblem,
    type Ranges,
} from '@/Components/Domain/verdictRange'

/**
 * Facecard Settings -> Matrix Grade.
 *
 * For one period (year) and one corporate grade — optionally narrowed to one
 * business unit and/or one position (blank = all) — the competencies expected at
 * that grade and the target rung of each competency's own proficiency ladder.
 * One drawer edits a whole grade at once; the list shows one row per target,
 * with the period and grade cells merged down the rows of the same grade.
 *
 * The competency type is not stored — it is read off the competency. In the
 * form it is a per-row filter that narrows the competency picker.
 */

const { t } = useLocale()
const { masterName } = useMasterLabels()

interface Master {
    id: number
    value: string
    value_en: string | null
    value_id: string | null
    is_active?: boolean
    code?: string | null
}

interface CompetencyOption extends Master {
    competency_type_id: number | null
}

interface LevelOption extends Master {
    competency_id: number
    sequence: number
    /** A target rung must have key behaviors (MatrixGradeRules::targetErrors). */
    has_key_behaviors: boolean
    description_en: string | null
    description_id: string | null
}

interface Target {
    id: number
    competency_id: number
    // 0 = level 0: the competency is listed but no rung is expected yet.
    target_proficiency_level_id: number
}

const LEVEL_ZERO = '0'

interface MatrixGradeRow {
    id: number
    period: number
    grade: string
    // null = every business unit / every position.
    business_unit: string | null
    position: string | null
    // Verdict cut-offs, as counts of competencies met.
    recommended_min: number
    need_development_min: number
    competencies: Target[]
    created_at: string | null
    updated_at: string | null
}

const props = defineProps<{
    matrixGrades: MatrixGradeRow[]
    competencyTypes: Master[]
    competencies: CompetencyOption[]
    proficiencyLevels: LevelOption[]
    // Corporate grades (distinct employees.job_level).
    grades: string[]
    // The corporate business-unit master, and the positions
    // (employees.designation_name) held in each unit.
    businessUnits: string[]
    positionsByBusinessUnit: Record<string, string[]>
}>()

const reloadOnly = ['matrixGrades', 'flash']

const typeById = computed(() => new Map(props.competencyTypes.map((x) => [x.id, x])))
const competencyById = computed(() => new Map(props.competencies.map((x) => [x.id, x])))

function competencyLabel(c: Master): string {
    return c.code ? `${c.code} - ${masterName(c)}` : masterName(c)
}

/**
 * --------------------------------------------------------------------------
 * Table — one row per grade; the competencies are read in the edit drawer
 * --------------------------------------------------------------------------
 */

const search = ref('')
const periodFilter = ref('')

const periodOptions = computed<Option[]>(() => [
    { value: '', label: t.value.facecardSetting.allPeriods },
    ...[...new Set(props.matrixGrades.map((m) => m.period))]
        .sort((a, b) => b - a)
        .map((p) => ({ value: String(p), label: String(p) })),
])

interface TableRow extends MatrixGradeRow {
    _count: number
}

const tableRows = computed<TableRow[]>(() => {
    const q = search.value.trim().toLowerCase()

    return props.matrixGrades
        .filter((m) => !periodFilter.value || String(m.period) === periodFilter.value)
        .filter((m) => !q || [String(m.period), m.grade, m.business_unit ?? '', m.position ?? '']
            .some((v) => v.toLowerCase().includes(q)))
        .map((m) => ({ ...m, _count: m.competencies.length }))
})


const columns = computed<Column[]>(() => [
    { key: 'period', label: t.value.facecardSetting.period, sortable: true, thClass: 'w-28' },
    { key: 'grade', label: t.value.facecardSetting.grade, sortable: true, thClass: 'w-36' },
    { key: 'scope', label: t.value.facecardSetting.appliesTo },
    { key: 'competencies', label: t.value.facecardSetting.competencies, sortable: true, sortKey: '_count', align: 'center' },
    { key: 'ranges', label: t.value.facecardSetting.rangesColumn, thClass: 'w-48' },
    { key: 'created_at', label: t.value.idp.settings.createdAt, sortable: true, thClass: 'w-40' },
    { key: 'updated_at', label: t.value.idp.settings.updatedAt, sortable: true, thClass: 'w-40' },
    { key: 'actions', label: t.value.facecardSetting.action, align: 'right', thClass: 'w-24' },
])

/**
 * --------------------------------------------------------------------------
 * Form
 * --------------------------------------------------------------------------
 * One drawer edits a whole grade. A competency is ADDED — from the search box,
 * a whole type at once, or copied from another matrix grade — and then shows
 * as one line with its target buttons. Its type is read off the competency, so
 * the rows carry only what is saved.
 */

interface FormRow {
    uid: number
    competency_id: string
    // '' = not picked yet; '0' = level 0; otherwise a rung id.
    target_proficiency_level_id: string
}

let nextUid = 1
function makeRow(competencyId: number | string, levelId: number | string = ''): FormRow {
    return { uid: nextUid++, competency_id: String(competencyId), target_proficiency_level_id: String(levelId) }
}

function blankForm() {
    return {
        period: String(new Date().getFullYear()),
        grade: '',
        // '' = every business unit / every position.
        business_unit: '',
        position: '',
        // Counts of competencies met, as typed ('' while unset).
        recommended_min: '',
        need_development_min: '',
        competencies: [] as FormRow[],
    }
}

const form = useForm(blankForm())
const drawerOpen = ref(false)
const editing = ref<MatrixGradeRow | null>(null)

// True while a row is being loaded, so the unit -> position cascade doesn't
// clear the position the row stores.
const loadingForm = ref(false)

function open(matrix?: MatrixGradeRow) {
    loadingForm.value = true
    editing.value = matrix ?? null
    // A stored grade keeps its own ranges; a new one follows the suggestion.
    rangesTouched.value = !!matrix

    seedForm(form, matrix
        ? {
            period: String(matrix.period),
            grade: matrix.grade,
            business_unit: matrix.business_unit ?? '',
            position: matrix.position ?? '',
            recommended_min: String(matrix.recommended_min),
            need_development_min: String(matrix.need_development_min),
            competencies: matrix.competencies.map((target) =>
                makeRow(target.competency_id, target.target_proficiency_level_id),
            ),
        }
        : blankForm())

    drawerOpen.value = true
    nextTick(() => { loadingForm.value = false })
}

function close() {
    drawerOpen.value = false
    editing.value = null
    seedForm(form, blankForm())
}

const { confirming, requestClose, discard } = useUnsavedGuard(form, close)

// What this grade already stores — kept on offer even when it has since been
// switched off, matching the server's exemption.
const storedCompetencyIds = computed(() => new Set(editing.value?.competencies.map((c) => c.competency_id) ?? []))
const storedLevelIds = computed(() => new Set(editing.value?.competencies.map((c) => c.target_proficiency_level_id) ?? []))

function usableCompetency(c: CompetencyOption): boolean {
    return c.is_active !== false || storedCompetencyIds.value.has(c.id)
}

// --- Step 1: grade + period ---

const gradeOptions = computed<Option[]>(() => {
    const list = [...props.grades]
    if (form.grade && !list.includes(form.grade)) list.unshift(form.grade)
    return list.map((g) => ({ value: g, label: g }))
})

// --- Step 1: business unit + position (optional, blank = all) ---

const businessUnitOptions = computed<Option[]>(() => {
    const list = [...props.businessUnits]
    // A stored unit the master no longer lists stays selectable.
    if (form.business_unit && !list.includes(form.business_unit)) list.unshift(form.business_unit)
    return [
        { value: '', label: t.value.facecardSetting.allBusinessUnits },
        ...list.map((u) => ({ value: u, label: u })),
    ]
})

// Every position across the units — flattened and sorted once, not per keystroke.
const allPositions = computed(() =>
    [...new Set(Object.values(props.positionsByBusinessUnit).flat())].sort((a, b) => a.localeCompare(b)),
)

// The positions held in the chosen unit; every position when none is chosen.
const positionList = computed<string[]>(() => {
    const list = form.business_unit
        ? [...(props.positionsByBusinessUnit[form.business_unit] ?? [])]
        : [...allPositions.value]
    // What the row stores stays on offer, matching the server's exemption.
    if (form.position && !list.includes(form.position)) list.unshift(form.position)
    return list
})

const positionOptions = computed<Option[]>(() => [
    { value: '', label: t.value.facecardSetting.allPositions },
    ...positionList.value.map((p) => ({ value: p, label: p })),
])

// A position the newly chosen unit doesn't hold no longer fits.
watch(() => form.business_unit, (unit) => {
    if (loadingForm.value || !form.position || !unit) return
    if (!(props.positionsByBusinessUnit[unit] ?? []).includes(form.position)) form.position = ''
})

function scopeLabel(m: { business_unit: string | null; position: string | null }): string {
    return [m.business_unit, m.position].filter(Boolean).join(' · ')
}

// Another matrix grade already covers this period + grade + scope: saving would
// be refused, so say so before the rest is filled in, and offer to open that one.
const takenBy = computed<MatrixGradeRow | null>(() =>
    props.matrixGrades.find(
        (m) => m.id !== editing.value?.id
            && String(m.period) === String(form.period)
            && m.grade === form.grade
            && (m.business_unit ?? '') === form.business_unit
            && (m.position ?? '') === form.position,
    ) ?? null,
)

const stepOneComplete = computed(() => !!form.period && !!form.grade && !takenBy.value)

function gradeTakenText(m: MatrixGradeRow): string {
    return t.value.facecardSetting.gradeTaken.replace('{grade}', m.grade).replace('{period}', String(m.period))
}

// --- Step 2: adding competencies ---

const addedIds = computed(() => new Set(form.competencies.map((r) => r.competency_id)))

function typeName(typeId: number | null | undefined): string {
    const type = typeId ? typeById.value.get(typeId) : undefined
    return type ? masterName(type) : t.value.facecardSetting.untyped
}

const addOptions = computed<Option[]>(() =>
    props.competencies
        .filter((c) => usableCompetency(c) && !addedIds.value.has(String(c.id)))
        .sort((a, b) => typeName(a.competency_type_id).localeCompare(typeName(b.competency_type_id))
            || competencyLabel(a).localeCompare(competencyLabel(b)))
        .map((c) => ({ value: String(c.id), label: competencyLabel(c), description: typeName(c.competency_type_id) })),
)

function addCompetency(id: string) {
    if (!id || addedIds.value.has(id)) return
    form.competencies.push(makeRow(id))
}

// "+ Culture (3)": every competency of a type that isn't on the grade yet.
const quickAdds = computed(() =>
    props.competencyTypes
        .map((type) => ({
            id: type.id,
            label: masterName(type),
            ids: props.competencies
                .filter((c) => c.competency_type_id === type.id && usableCompetency(c) && !addedIds.value.has(String(c.id)))
                .map((c) => String(c.id)),
        }))
        .filter((group) => group.ids.length > 0),
)

function addAll(ids: string[]) {
    ids.forEach(addCompetency)
}

// Start from another grade's matrix (e.g. the same grade last year). Replaces
// the list; an inactive competency is left out and an inactive level is left
// unpicked, since neither could be newly saved.
const copySources = computed<Option[]>(() =>
    props.matrixGrades
        .filter((m) => m.id !== editing.value?.id)
        .map((m) => ({
            value: String(m.id),
            label: [m.period, m.grade, scopeLabel(m)].filter(Boolean).join(' · '),
            description: countText(m.competencies.length),
        })),
)

function copyFrom(id: string) {
    const source = props.matrixGrades.find((m) => String(m.id) === id)
    if (!source) return

    form.competencies = source.competencies
        .filter((target) => {
            const competency = competencyById.value.get(target.competency_id)
            return competency !== undefined && usableCompetency(competency)
        })
        .map((target) => {
            const level = levelById.value.get(target.target_proficiency_level_id)
            const usable = target.target_proficiency_level_id === 0 || (level?.is_active !== false && !!level?.has_key_behaviors)
            return makeRow(target.competency_id, usable ? target.target_proficiency_level_id : '')
        })

    // The source's ranges come along, unless a competency was left out —
    // then they may no longer fit, and the suggestion is the safer start.
    if (form.competencies.length === source.competencies.length) {
        form.recommended_min = String(source.recommended_min)
        form.need_development_min = String(source.need_development_min)
        rangesTouched.value = true
    } else {
        applySuggested()
    }
}

function removeRow(row: FormRow) {
    form.competencies = form.competencies.filter((r) => r.uid !== row.uid)
}

function countText(n: number): string {
    return t.value.facecardSetting.competencyCount.replace('{n}', String(n))
}

// --- Step 2: the rows, grouped by competency type ---

const levelById = computed(() => new Map(props.proficiencyLevels.map((l) => [l.id, l])))

interface RowView {
    row: FormRow
    // Position in form.competencies — what the server's `competencies.{i}` errors key on.
    index: number
    competency: CompetencyOption | undefined
}

const groups = computed(() => {
    const byType = new Map<string, { label: string; rows: RowView[] }>()

    form.competencies.forEach((row, index) => {
        const competency = competencyById.value.get(Number(row.competency_id))
        const label = typeName(competency?.competency_type_id)
        if (!byType.has(label)) byType.set(label, { label, rows: [] })
        byType.get(label)!.rows.push({ row, index, competency })
    })

    const name = (v: RowView) => (v.competency ? competencyLabel(v.competency) : '')

    return [...byType.values()]
        .sort((a, b) => a.label.localeCompare(b.label))
        .map((group) => ({ ...group, rows: [...group.rows].sort((a, b) => name(a).localeCompare(name(b))) }))
})

interface LevelButton {
    value: string
    // What the button says: the level's number on the ladder (0 for level 0).
    sequence: number
    // Shown on hover.
    title: string
    // A rung with no key behaviors can't be a target: an employee below it
    // could not be given a development plan.
    disabled: boolean
}

/**
 * The target buttons — the same 0 / 1 / 2 … row the competency assessment
 * scores with. Level 0 always leads: it needs no rung on the competency's
 * ladder. A rung switched off is offered only when this grade already stores
 * it (the server's exemption). A rung with no key behaviors stays visible but
 * can't be picked, with the reason on hover.
 */
function levelButtons(row: FormRow): LevelButton[] {
    return [
        { value: LEVEL_ZERO, sequence: 0, title: t.value.facecardSetting.levelZeroHint, disabled: false },
        ...props.proficiencyLevels
            .filter((l) => String(l.competency_id) === row.competency_id)
            .filter((l) => l.is_active !== false || storedLevelIds.value.has(l.id) || String(l.id) === row.target_proficiency_level_id)
            .map((l) => {
                const name = `${l.code ? `${l.code} · ` : ''}${masterName(l)}`
                return {
                    value: String(l.id),
                    sequence: l.sequence,
                    title: l.has_key_behaviors ? name : `${name} — ${t.value.facecardSetting.levelNoKeyBehaviors}`,
                    disabled: !l.has_key_behaviors,
                }
            }),
    ]
}

// The picked level, spelled out under the competency's name.
function pickedLevel(row: FormRow): string | null {
    if (row.target_proficiency_level_id === '') return null
    if (row.target_proficiency_level_id === LEVEL_ZERO) return t.value.facecardSetting.levelZeroHint
    const level = levelById.value.get(Number(row.target_proficiency_level_id))
    return level ? `${t.value.idp.settings.proficiencyLevel} - ${level.sequence} · ${masterName(level)}` : null
}

function rowError(i: number, field: 'competency_id' | 'target_proficiency_level_id'): string | undefined {
    return (form.errors as Record<string, string>)[`competencies.${i}.${field}`]
}

const missingTargets = computed(() => form.competencies.filter((r) => r.target_proficiency_level_id === '').length)

const stepTwoComplete = computed(() => form.competencies.length > 0 && missingTargets.value === 0)


// --- Step 3: the verdict ranges -------------------------------------------
//
// Two cut-offs, as counts of competencies met; the three bands follow from
// them, so they can never leave a gap or overlap. A new grade follows the
// suggestion (the old 7/9 · 5/9 rule) as competencies are added, until the
// ranges are typed into — then they are the user's and stay put.

const rangesTouched = ref(false)

const competencyTotal = computed(() => form.competencies.length)

const suggested = computed(() => suggestRanges(competencyTotal.value))

function toCount(value: string): number | null {
    return value === '' || Number.isNaN(Number(value)) ? null : Number(value)
}

const rangeValues = computed(() => ({
    recommended_min: toCount(form.recommended_min),
    need_development_min: toCount(form.need_development_min),
}))

const problems = computed(() =>
    rangeProblems(rangeValues.value.recommended_min, rangeValues.value.need_development_min, competencyTotal.value),
)

const rangesValid = computed(() => competencyTotal.value > 0 && Object.keys(problems.value).length === 0)

function problemText(problem: RangeProblem | undefined): string | undefined {
    if (!problem) return undefined
    return {
        atLeastOne: t.value.facecardSetting.rangeAtLeastOne,
        aboveTotal: t.value.facecardSetting.rangeAboveTotal.replace('{n}', String(competencyTotal.value)),
        aboveRecommended: t.value.facecardSetting.rangeAboveRecommended,
    }[problem]
}

function rangeError(field: 'recommended_min' | 'need_development_min'): string | undefined {
    return problemText(problems.value[field]) ?? form.errors[field]
}

function applySuggested() {
    form.recommended_min = String(suggested.value.recommended_min)
    form.need_development_min = String(suggested.value.need_development_min)
    rangesTouched.value = false
}

const isSuggested = computed(() =>
    rangeValues.value.recommended_min === suggested.value.recommended_min
    && rangeValues.value.need_development_min === suggested.value.need_development_min,
)

watch(competencyTotal, () => {
    if (!rangesTouched.value) applySuggested()
})

// 0 … N, each coloured by the band it falls in.
const rangeCells = computed(() => {
    if (!rangesValid.value) return []
    const r = rangeValues.value as Ranges
    return Array.from({ length: competencyTotal.value + 1 }, (_, met) => ({
        met,
        verdict: verdictFor(met, competencyTotal.value, r)!,
    }))
})

const rangeLegend = computed(() =>
    rangesValid.value
        ? bands(rangeValues.value as Ranges, competencyTotal.value).map((band) => ({
            key: band.key,
            label: t.value.competency[band.key],
            text: bandText(band, t.value.competency),
        }))
        : [],
)

const canSave = computed(() => stepOneComplete.value && stepTwoComplete.value && rangesValid.value && !form.processing)

function submit() {
    form.transform((data) => ({
        period: Number(data.period),
        grade: data.grade,
        business_unit: data.business_unit || null,
        position: data.position || null,
        recommended_min: toCount(data.recommended_min),
        need_development_min: toCount(data.need_development_min),
        competencies: data.competencies.map((r) => ({
            competency_id: Number(r.competency_id),
            // '' = not picked yet (the server reports it); '0' = level 0.
            target_proficiency_level_id: r.target_proficiency_level_id !== '' ? Number(r.target_proficiency_level_id) : null,
        })),
    }))

    const opts = { preserveScroll: true, preserveState: true, only: reloadOnly, onSuccess: () => close() }

    if (editing.value) {
        form.put(route('facecard_setting.matrix_grade.update', editing.value.id), opts)
    } else {
        form.post(route('facecard_setting.matrix_grade.store'), opts)
    }
}

/**
 * --------------------------------------------------------------------------
 * Delete
 * --------------------------------------------------------------------------
 */

const { pendingDelete, deleting, confirmDelete, cancelDelete } = useDeleteConfirm(reloadOnly)

function askDelete(m: MatrixGradeRow) {
    pendingDelete.value = {
        url: route('facecard_setting.matrix_grade.destroy', m.id),
        name: `${[m.period, m.grade, scopeLabel(m)].filter(Boolean).join(' · ')} (${m.competencies.length})`,
    }
}
</script>

<template>
    <Head :title="t.facecardSetting.matrixGradeTitle" />

    <AppLayout>
        <PageHeader
            :title="t.facecardSetting.matrixGradeTitle"
            :subtitle="t.facecardSetting.matrixGradeSubtitle"
        />

        <section class="overflow-hidden rounded-xl border border-border bg-white shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-border/60 p-5">
                <h3 class="flex items-center gap-2 text-base font-semibold text-slate-800">
                    {{ t.facecardSetting.matrixGrades }}
                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-500">
                        {{ tableRows.length }}
                    </span>
                </h3>

                <div class="flex flex-wrap items-center gap-2">
                    <div class="w-36">
                        <SearchableSelect v-model="periodFilter" :options="periodOptions" />
                    </div>
                    <div class="relative">
                        <i class="fa-solid fa-magnifying-glass pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-xs text-slate-400" />
                        <input
                            v-model="search"
                            type="search"
                            :placeholder="t.facecardSetting.searchGrade"
                            class="w-52 rounded-md border border-border bg-white py-2 pl-9 pr-3 text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary"
                        >
                    </div>

                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-primary px-3 py-2 text-sm font-semibold text-white transition hover:bg-primary-hover"
                        @click="open()"
                    >
                        <i class="fa-solid fa-plus text-xs" />
                        {{ t.facecardSetting.matrixGrade }}
                    </button>
                </div>
            </div>

            <ClientTable
                :columns="columns"
                :rows="tableRows"
                row-key="id"
                :per-page="25"
                :initial-sort="{ key: 'period', dir: 'desc' }"
                numbered
            >
                <template #cell-period="{ row }">
                    <span class="font-semibold text-slate-800">{{ row.period }}</span>
                </template>

                <template #cell-grade="{ row }">
                    <span class="inline-flex items-center rounded bg-indigo-50 px-2 py-0.5 font-mono text-xs font-semibold text-indigo-700">
                        {{ row.grade }}
                    </span>
                </template>

                <template #cell-scope="{ row }">
                    <div v-if="row.business_unit || row.position" class="flex flex-wrap items-center gap-1">
                        <span
                            v-if="row.business_unit"
                            class="inline-flex items-center gap-1 rounded-full bg-sky-50 px-2 py-0.5 text-xs font-medium text-sky-700"
                            :title="t.facecardSetting.businessUnit"
                        >
                            <i class="fa-solid fa-building text-[9px]" />
                            {{ row.business_unit }}
                        </span>
                        <span
                            v-if="row.position"
                            class="inline-flex items-center gap-1 rounded-full bg-violet-50 px-2 py-0.5 text-xs font-medium text-violet-700"
                            :title="t.facecardSetting.position"
                        >
                            <i class="fa-solid fa-user-tie text-[9px]" />
                            {{ row.position }}
                        </span>
                    </div>
                    <span v-else class="text-xs text-slate-400">{{ t.facecardSetting.appliesToAll }}</span>
                </template>

                <template #cell-competencies="{ row }">
                    <span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-600">
                        {{ row._count }}
                    </span>
                </template>

                <template #cell-ranges="{ row }">
                    <div class="flex flex-wrap items-center gap-1">
                        <span
                            class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold"
                            :class="VERDICT_TONE.recommended"
                            :title="t.competency.recommended"
                        >
                            ≥ {{ row.recommended_min }}
                        </span>
                        <span
                            class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold"
                            :class="VERDICT_TONE.needDevelopment"
                            :title="t.competency.needDevelopment"
                        >
                            ≥ {{ row.need_development_min }}
                        </span>
                        <span class="text-[11px] text-slate-400">/ {{ row._count }}</span>
                    </div>
                </template>

                <template #cell-created_at="{ row }">
                    <span class="whitespace-nowrap text-slate-500">{{ formatDateTime(row.created_at) }}</span>
                </template>

                <template #cell-updated_at="{ row }">
                    <span class="whitespace-nowrap text-slate-500">{{ formatDateTime(row.updated_at) }}</span>
                </template>

                <template #cell-actions="{ row }">
                    <div class="flex items-center justify-end gap-1">
                        <IconButton
                            icon="fa-solid fa-pen"
                            variant="edit"
                            :title="t.facecardSetting.edit"
                            @click="open(row)"
                        />
                        <IconButton
                            icon="fa-solid fa-trash"
                            variant="delete"
                            :title="t.facecardSetting.delete"
                            @click="askDelete(row)"
                        />
                    </div>
                </template>

                <template #empty>
                    {{ matrixGrades.length ? t.facecardSetting.noMatch : t.facecardSetting.empty }}
                </template>
            </ClientTable>
        </section>

        <!-- ================================================================
             FORM
        ================================================================= -->

        <Drawer
            :show="drawerOpen"
            :title="editing ? t.facecardSetting.editTitle : t.facecardSetting.addTitle"
            max-width="max-w-3xl"
            @close="requestClose"
        >
            <form id="matrix-grade-form" class="space-y-5" @submit.prevent="submit">
                <!-- Step 1 — which grade, in which year -->
                <FormSection
                    :step="1"
                    :title="t.facecardSetting.sectionGrade"
                    :hint="t.facecardSetting.sectionGradeHint"
                    icon="fa-solid fa-layer-group"
                    :complete="stepOneComplete"
                >
                    <div class="grid gap-4 sm:grid-cols-[10rem_1fr]">
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-slate-700">
                                {{ t.facecardSetting.period }} <span class="text-red-500">*</span>
                            </label>
                            <input
                                v-model="form.period"
                                type="number"
                                min="2000"
                                max="2100"
                                class="w-full rounded-md border bg-white px-3 py-2 text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary"
                                :class="form.errors.period ? 'border-red-500' : 'border-border'"
                            >
                            <p v-if="form.errors.period" class="mt-1 text-xs text-red-600">{{ form.errors.period }}</p>
                        </div>

                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-slate-700">
                                {{ t.facecardSetting.grade }} <span class="text-red-500">*</span>
                            </label>
                            <SearchableSelect
                                v-if="gradeOptions.length"
                                v-model="form.grade"
                                :options="gradeOptions"
                                :placeholder="t.facecardSetting.pickGrade"
                                :invalid="!!form.errors.grade || !!takenBy"
                            />
                            <p v-else class="rounded-md border border-dashed border-border px-3 py-2 text-xs text-slate-400">
                                {{ t.facecardSetting.noGrades }}
                            </p>
                            <p v-if="form.errors.grade" class="mt-1 text-xs text-red-600">{{ form.errors.grade }}</p>
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-slate-700">
                                {{ t.facecardSetting.businessUnit }}
                                <span class="font-normal text-slate-400">({{ t.idp.settings.optional }})</span>
                            </label>
                            <SearchableSelect
                                v-model="form.business_unit"
                                :options="businessUnitOptions"
                                :invalid="!!form.errors.business_unit"
                            />
                            <p v-if="form.errors.business_unit" class="mt-1 text-xs text-red-600">{{ form.errors.business_unit }}</p>
                        </div>

                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-slate-700">
                                {{ t.facecardSetting.position }}
                                <span class="font-normal text-slate-400">({{ t.idp.settings.optional }})</span>
                            </label>
                            <SearchableSelect
                                v-model="form.position"
                                :options="positionOptions"
                                :invalid="!!form.errors.position"
                            />
                            <p
                                v-if="form.business_unit && positionList.length === 0"
                                class="mt-1 text-xs text-slate-400"
                            >
                                {{ t.facecardSetting.noPositionsForUnit }}
                            </p>
                            <p v-if="form.errors.position" class="mt-1 text-xs text-red-600">{{ form.errors.position }}</p>
                        </div>
                    </div>

                    <p class="text-xs text-slate-500">
                        <i class="fa-solid fa-circle-info mr-1 text-slate-400" />
                        {{ t.facecardSetting.scopeHint }}
                    </p>

                    <div
                        v-if="takenBy"
                        class="flex items-center gap-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-800"
                    >
                        <i class="fa-solid fa-triangle-exclamation" />
                        <span class="flex-1">{{ gradeTakenText(takenBy) }}</span>
                        <button
                            type="button"
                            class="shrink-0 rounded-md border border-amber-300 bg-white px-2.5 py-1 font-semibold text-amber-800 hover:bg-amber-100"
                            @click="open(takenBy)"
                        >
                            {{ t.facecardSetting.editThatOne }}
                        </button>
                    </div>
                </FormSection>

                <!-- Step 2 — the competencies and their targets -->
                <FormSection
                    :step="2"
                    :title="t.facecardSetting.sectionTargets"
                    :hint="t.facecardSetting.sectionTargetsHint"
                    icon="fa-solid fa-bullseye"
                    :complete="stepTwoComplete"
                >
                    <template #aside>
                        <span
                            v-if="form.competencies.length"
                            class="shrink-0 rounded-full bg-white px-2.5 py-0.5 text-xs font-semibold text-slate-500 ring-1 ring-border"
                        >
                            {{ countText(form.competencies.length) }}
                        </span>
                    </template>

                    <!-- Add one at a time, or start from another grade -->
                    <div class="flex flex-col gap-2 sm:flex-row">
                        <div class="min-w-0 flex-1">
                            <SearchableSelect
                                model-value=""
                                :options="addOptions"
                                :placeholder="addOptions.length ? t.facecardSetting.addCompetencyPlaceholder : t.facecardSetting.allAdded"
                                :disabled="!addOptions.length"
                                @update:model-value="addCompetency"
                            />
                        </div>
                        <div v-if="copySources.length" class="sm:w-52">
                            <SearchableSelect
                                model-value=""
                                :options="copySources"
                                :placeholder="t.facecardSetting.copyFrom"
                                @update:model-value="copyFrom"
                            />
                        </div>
                    </div>

                    <!-- …or a whole type at once -->
                    <div v-if="quickAdds.length" class="flex flex-wrap items-center gap-1.5">
                        <span class="text-xs text-slate-400">{{ t.facecardSetting.addAllOfType }}</span>
                        <button
                            v-for="group in quickAdds"
                            :key="group.id"
                            type="button"
                            class="inline-flex items-center gap-1 rounded-full border border-dashed border-primary/40 px-2.5 py-1 text-xs font-medium text-primary transition hover:border-primary hover:bg-primary/5"
                            @click="addAll(group.ids)"
                        >
                            <i class="fa-solid fa-plus text-[9px]" />
                            {{ group.label }}
                            <span class="text-primary/60">({{ group.ids.length }})</span>
                        </button>
                    </div>

                    <p v-if="form.errors.competencies" class="text-xs text-red-600">{{ form.errors.competencies }}</p>

                    <!-- Empty -->
                    <div
                        v-if="!form.competencies.length"
                        class="flex flex-col items-center gap-2 rounded-lg border border-dashed border-border px-4 py-8 text-center"
                    >
                        <span class="flex h-10 w-10 items-center justify-center rounded-full bg-slate-100 text-slate-400">
                            <i class="fa-solid fa-list-check" />
                        </span>
                        <p class="text-sm font-medium text-slate-600">{{ t.facecardSetting.noCompetenciesYet }}</p>
                        <p class="max-w-sm text-xs text-slate-400">{{ t.facecardSetting.noCompetenciesHint }}</p>
                    </div>

                    <!-- The targets, grouped by competency type -->
                    <div v-for="group in groups" :key="group.label" class="space-y-1.5">
                        <div class="flex items-center gap-2 px-1">
                            <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">{{ group.label }}</span>
                            <span class="text-[11px] text-slate-300">{{ group.rows.length }}</span>
                            <span class="h-px flex-1 bg-border/70" />
                        </div>

                        <div class="divide-y divide-border/60 overflow-hidden rounded-lg border border-border">
                            <div
                                v-for="view in group.rows"
                                :key="view.row.uid"
                                class="flex flex-wrap items-center gap-x-4 gap-y-2 px-3.5 py-3 transition"
                                :class="view.row.target_proficiency_level_id === '' ? 'bg-amber-50/40' : 'bg-white hover:bg-slate-50/60'"
                            >
                                <!-- Competency, and the level picked spelled out -->
                                <div class="min-w-0 flex-1 basis-56">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span
                                            v-if="view.competency?.code"
                                            class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-indigo-700"
                                        >
                                            {{ view.competency.code }}
                                        </span>
                                        <span class="text-sm font-medium text-slate-800">
                                            {{ view.competency ? masterName(view.competency) : `#${view.row.competency_id}` }}
                                        </span>
                                        <span
                                            v-if="view.competency?.is_active === false"
                                            class="rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] font-medium text-slate-500"
                                        >
                                            {{ t.facecardSetting.inactive }}
                                        </span>
                                    </div>
                                    <p
                                        class="mt-0.5 truncate text-xs"
                                        :class="pickedLevel(view.row) ? 'text-slate-500' : 'font-medium text-amber-600'"
                                    >
                                        {{ pickedLevel(view.row) ?? t.facecardSetting.pickTargetLevel }}
                                    </p>
                                    <p v-if="rowError(view.index, 'competency_id')" class="mt-0.5 text-xs text-red-600">
                                        {{ rowError(view.index, 'competency_id') }}
                                    </p>
                                    <p v-if="rowError(view.index, 'target_proficiency_level_id')" class="mt-0.5 text-xs text-red-600">
                                        {{ rowError(view.index, 'target_proficiency_level_id') }}
                                    </p>
                                </div>

                                <!-- Target: 0, then the competency's own levels -->
                                <div class="flex items-center gap-2">
                                    <div
                                        class="inline-flex overflow-hidden rounded-lg border bg-white"
                                        :class="rowError(view.index, 'target_proficiency_level_id') ? 'border-red-300' : 'border-border'"
                                        role="radiogroup"
                                        :aria-label="t.facecardSetting.targetLevel"
                                    >
                                        <button
                                            v-for="level in levelButtons(view.row)"
                                            :key="level.value"
                                            type="button"
                                            role="radio"
                                            :aria-checked="view.row.target_proficiency_level_id === level.value"
                                            class="h-8 min-w-9 border-l border-border px-2 text-sm font-semibold transition first:border-l-0 disabled:cursor-not-allowed"
                                            :class="view.row.target_proficiency_level_id === level.value
                                                ? (level.disabled ? 'bg-red-100 text-red-700' : 'bg-primary text-white')
                                                : level.disabled ? 'text-slate-300 line-through' : 'text-slate-500 hover:bg-slate-100'"
                                            :title="level.title"
                                            :disabled="level.disabled"
                                            @click="view.row.target_proficiency_level_id = level.value"
                                        >
                                            {{ level.sequence }}
                                        </button>
                                    </div>

                                    <IconButton
                                        icon="fa-solid fa-xmark"
                                        variant="delete"
                                        :title="t.facecardSetting.removeCompetency"
                                        @click="removeRow(view.row)"
                                    />
                                </div>
                            </div>
                        </div>
                    </div>
                </FormSection>

                <!-- Step 3 — how many competencies met earns each verdict -->
                <FormSection
                    :step="3"
                    :title="t.facecardSetting.sectionRanges"
                    :hint="t.facecardSetting.sectionRangesHint"
                    icon="fa-solid fa-scale-balanced"
                    :complete="rangesValid"
                >
                    <template #aside>
                        <button
                            v-if="competencyTotal && !isSuggested"
                            type="button"
                            class="shrink-0 rounded-md border border-border bg-white px-2.5 py-1 text-xs font-medium text-slate-600 hover:bg-slate-50"
                            @click="applySuggested"
                        >
                            <i class="fa-solid fa-wand-magic-sparkles mr-1 text-[10px] text-slate-400" />
                            {{ t.facecardSetting.useSuggested }}
                        </button>
                    </template>

                    <p
                        v-if="!competencyTotal"
                        class="rounded-md border border-dashed border-border px-3 py-3 text-center text-xs text-slate-400"
                    >
                        {{ t.facecardSetting.addCompetenciesFirst }}
                    </p>

                    <template v-else>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div
                                v-for="field in (['recommended_min', 'need_development_min'] as const)"
                                :key="field"
                                class="rounded-lg border px-3.5 py-3"
                                :class="rangeError(field) ? 'border-red-300 bg-red-50/40' : 'border-border bg-slate-50/50'"
                            >
                                <div class="mb-2 flex items-center gap-1.5">
                                    <span
                                        class="h-2.5 w-2.5 rounded-full"
                                        :class="VERDICT_BAR[field === 'recommended_min' ? 'recommended' : 'needDevelopment']"
                                    />
                                    <span class="text-sm font-medium text-slate-700">
                                        {{ field === 'recommended_min' ? t.facecardSetting.recommendedFrom : t.facecardSetting.needDevelopmentFrom }}
                                    </span>
                                </div>
                                <div class="flex items-center gap-2 text-sm text-slate-500">
                                    <input
                                        v-model="form[field]"
                                        type="number"
                                        min="1"
                                        :max="competencyTotal"
                                        class="w-20 rounded-md border bg-white px-3 py-1.5 text-center text-sm font-semibold text-slate-800 focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary"
                                        :class="rangeError(field) ? 'border-red-400' : 'border-border'"
                                        @input="rangesTouched = true"
                                    >
                                    <span>{{ t.facecardSetting.ofCompetenciesMet.replace('{n}', String(competencyTotal)) }}</span>
                                </div>
                                <p v-if="rangeError(field)" class="mt-1.5 text-xs text-red-600">{{ rangeError(field) }}</p>
                            </div>
                        </div>

                        <!-- What the two numbers mean, met count by met count -->
                        <div v-if="rangeCells.length" class="space-y-2">
                            <div class="flex gap-0.5">
                                <div v-for="cell in rangeCells" :key="cell.met" class="min-w-0 flex-1 text-center">
                                    <div class="h-2.5 rounded-sm" :class="VERDICT_BAR[cell.verdict]" />
                                    <span class="text-[10px] text-slate-400">{{ cell.met }}</span>
                                </div>
                            </div>
                            <div class="flex flex-wrap gap-1.5">
                                <span
                                    v-for="band in rangeLegend"
                                    :key="band.key"
                                    class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium"
                                    :class="VERDICT_TONE[band.key]"
                                >
                                    {{ band.label }}
                                    <span class="font-normal opacity-80">{{ band.text }}</span>
                                </span>
                            </div>
                        </div>
                    </template>
                </FormSection>
            </form>

            <template #footer>
                <span class="mr-auto flex items-center gap-1.5 text-xs">
                    <template v-if="missingTargets">
                        <i class="fa-solid fa-circle-exclamation text-amber-500" />
                        <span class="text-amber-700">{{ t.facecardSetting.targetsMissing.replace('{n}', String(missingTargets)) }}</span>
                    </template>
                    <template v-else-if="competencyTotal && !rangesValid">
                        <i class="fa-solid fa-circle-exclamation text-amber-500" />
                        <span class="text-amber-700">{{ t.facecardSetting.rangesInvalid }}</span>
                    </template>
                    <template v-else-if="canSave">
                        <i class="fa-solid fa-circle-check text-emerald-500" />
                        <span class="text-emerald-700">{{ t.facecardSetting.readyToSave }}</span>
                    </template>
                </span>
                <button
                    type="button"
                    class="rounded-md border border-border px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50"
                    @click="requestClose"
                >
                    {{ t.idp.form.cancel }}
                </button>
                <button
                    type="submit"
                    form="matrix-grade-form"
                    :disabled="!canSave"
                    class="rounded-md bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-hover disabled:opacity-60"
                >
                    {{ t.idp.form.save }}
                </button>
            </template>
        </Drawer>

        <UnsavedChangesDialog :show="confirming" @confirm="discard" @close="confirming = false" />

        <ConfirmDialog
            :show="pendingDelete !== null"
            :title="t.facecardSetting.deleteTitle"
            :message="t.facecardSetting.confirmDelete"
            :confirm-label="t.facecardSetting.delete"
            :cancel-label="t.idp.form.cancel"
            variant="danger"
            :processing="deleting"
            @confirm="confirmDelete"
            @close="cancelDelete"
        >
            <p
                v-if="pendingDelete?.name"
                class="mt-3 truncate rounded-md bg-slate-50 px-3 py-2 text-sm font-medium text-slate-700"
            >
                {{ pendingDelete.name }}
            </p>
        </ConfirmDialog>
    </AppLayout>
</template>
