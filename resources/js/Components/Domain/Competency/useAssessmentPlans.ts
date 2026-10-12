/**
 * The development plans an assessment puts into the employee's IDP — one card
 * per Area of Development — and the re-planning of the ones it already made.
 *
 * The draft of every competency lives on the assessment form (`form.plans`, so
 * the unsaved-changes guard sees it); this composable is everything that reads
 * or changes those drafts. The server mirrors each rule
 * (AssessmentPlanService / StoreCompetencyAssessmentRequest).
 */
import { computed, ref, watch, type ComputedRef } from 'vue'
import type { InertiaForm } from '@inertiajs/vue3'
import { uomSelectOptions } from '@/Components/Domain/Idp/uom'
import {
    modelSelectOptions,
    planDetailsComplete,
    planDetailsPayload,
    programSelectOptions,
} from '@/Components/Domain/Idp/assessmentPlanOptions'
import { useLocale } from '@/Composables/useLocale'
import type { AssessmentPlanOptions } from '@/types/idp'
import type { FormRow, KeyBehavior, PlanDraft, PlanMode, StoredPlan } from '@/Components/Domain/Competency/types'

export function blankPlan(start: string): PlanDraft {
    return {
        mode: '',
        replan: false,
        key_behavior_ids: [],
        development_model_id: null,
        development_program: '',
        target: '',
        uom: '',
        time_frame_start: start,
        time_frame_end: '',
    }
}

interface Context {
    form: InertiaForm<{ plans: Record<string, PlanDraft> }>
    rows: ComputedRef<FormRow[]>
    /** Whether the row's level reached meets its target (null = not scored yet). */
    rowMet: (row: FormRow) => boolean | null
    /** The plans this year's assessment already created for the competency. */
    existingPlans: (row: FormRow) => StoredPlan[]
    options: () => AssessmentPlanOptions | null | undefined
    /** May change / remove the plans an assessment created. */
    canEdit: () => boolean
    /** What a new plan starts on. */
    today: () => string
}

export function useAssessmentPlans(ctx: Context) {
    const { locale } = useLocale()
    const { form, rows, rowMet, existingPlans } = ctx

    function draft(row: FormRow): PlanDraft {
        const key = String(row.competencyId)
        if (!form.plans[key]) form.plans[key] = blankPlan(ctx.today())
        return form.plans[key]
    }

    // --- Which competencies get a card ---------------------------------------

    function plannedCount(row: FormRow): number {
        return existingPlans(row).length
    }

    /** An Area of Development this year's assessment has not planned yet. */
    function needsPlan(row: FormRow): boolean {
        return !!ctx.options() && rowMet(row) === false && plannedCount(row) === 0
    }

    /** A card in the plans step: a new plan, or plans being re-planned. */
    function isCard(row: FormRow): boolean {
        return needsPlan(row) || draft(row).replan
    }

    const cards = computed(() => rows.value.filter(isCard))

    /** Competencies already planned and not being edited. */
    const alreadyPlanned = computed(() => rows.value.filter((r) => plannedCount(r) > 0 && !draft(r).replan))

    const canReplan = computed(() => ctx.canEdit() && !!ctx.options()?.package)

    // --- Re-planning ----------------------------------------------------------

    /** Open the plans this assessment already created, seeded from what they store. */
    function startReplan(row: FormRow) {
        const plans = existingPlans(row)
        const first = plans.find((p) => !p.locked) ?? plans[0]
        const kbIds = plans.map((p) => p.key_behavior_id).filter((id): id is number => id !== null)
        form.plans[String(row.competencyId)] = {
            mode: kbIds.length ? 'with' : 'without',
            replan: true,
            key_behavior_ids: kbIds,
            development_model_id: first?.development_model_id ?? null,
            development_program: first?.development_program ?? '',
            target: first?.target ?? '',
            uom: first?.uom ?? '',
            time_frame_start: first?.time_frame_start ?? ctx.today(),
            time_frame_end: first?.time_frame_end ?? '',
        }
        openCard.value = row.competencyId
    }

    function cancelReplan(row: FormRow) {
        form.plans[String(row.competencyId)] = blankPlan(ctx.today())
        if (openCard.value === row.competencyId) openCard.value = firstIncomplete()
    }

    /** Key behaviors whose plan has its result submitted: they stay. */
    function lockedBehaviorIds(row: FormRow): number[] {
        return existingPlans(row)
            .filter((p) => p.locked && p.key_behavior_id !== null)
            .map((p) => p.key_behavior_id as number)
    }

    function lockedCount(row: FormRow): number {
        return draft(row).replan ? existingPlans(row).filter((p) => p.locked).length : 0
    }

    // --- How it is planned ----------------------------------------------------

    /** The target level: what the employee has to reach, so what is planned. */
    function targetBehaviors(row: FormRow): KeyBehavior[] {
        return row.competency?.levels.find((l) => l.sequence === row.targetSequence)?.key_behaviors ?? []
    }

    /** The target level's key behaviors, plus any an existing plan develops that it no longer lists. */
    function behaviorOptions(row: FormRow): KeyBehavior[] {
        const offered = targetBehaviors(row)
        if (!draft(row).replan) return offered
        const extra = existingPlans(row)
            .filter((p) => p.key_behavior_id !== null && !offered.some((b) => b.id === p.key_behavior_id))
            .map((p) => ({ id: p.key_behavior_id as number, name_en: p.key_behavior ?? '', name_id: null }))
        return [...offered, ...extra]
    }

    /** Re-planned plans can also be removed, once the competency is met. */
    function modeOptions(row: FormRow): PlanMode[] {
        return draft(row).replan && rowMet(row) !== false ? ['without', 'with', 'remove'] : ['without', 'with']
    }

    function modeDisabled(row: FormRow, mode: PlanMode): boolean {
        if (mode === 'with' && !behaviorOptions(row).length) return true
        // A plan with its result submitted cannot be dropped by switching modes.
        return lockedCount(row) > 0 && draft(row).mode !== mode
    }

    function setMode(row: FormRow, mode: PlanMode) {
        const plan = draft(row)
        plan.mode = mode
        if (mode === 'without') plan.key_behavior_ids = []
    }

    function toggleBehavior(row: FormRow, id: number) {
        const plan = draft(row)
        const picked = plan.key_behavior_ids.includes(id)
        if (picked && lockedBehaviorIds(row).includes(id)) return
        plan.key_behavior_ids = picked ? plan.key_behavior_ids.filter((x) => x !== id) : [...plan.key_behavior_ids, id]
    }

    function toggleAllBehaviors(row: FormRow) {
        const plan = draft(row)
        const all = behaviorOptions(row).map((b) => b.id)
        plan.key_behavior_ids = plan.key_behavior_ids.length === all.length ? lockedBehaviorIds(row) : all
    }

    // --- The details ----------------------------------------------------------

    const modelOptions = computed(() => modelSelectOptions(ctx.options(), locale.value))

    function programOptions(row: FormRow) {
        return programSelectOptions(ctx.options(), row.competencyId, draft(row).development_model_id, locale.value)
    }

    function unitOptions(row: FormRow) {
        return uomSelectOptions(ctx.options()?.unitsOfMeasurement ?? [], locale.value, draft(row).uom)
    }

    function setModel(row: FormRow, value: unknown) {
        const plan = draft(row)
        plan.development_model_id = value === null || value === '' ? null : Number(value)
        const offered = programOptions(row)
        // A program filed under another model no longer fits…
        if (plan.development_program && !offered.some((p) => p.value === plan.development_program)) {
            plan.development_program = ''
        }
        // …and with nothing to choose between, take the only one on offer.
        if (!plan.development_program && offered.length === 1) plan.development_program = offered[0].value
    }

    /**
     * Copy the shared details (model, target, unit, dates) onto every other
     * card; each keeps its own program when it still fits, since programs
     * belong to a competency.
     */
    function applyToOthers(row: FormRow) {
        const source = draft(row)
        for (const other of cards.value) {
            if (other.competencyId === row.competencyId) continue
            const plan = draft(other)
            if (plan.mode === 'remove') continue
            setModel(other, source.development_model_id)
            plan.target = source.target
            plan.uom = source.uom
            plan.time_frame_start = source.time_frame_start
            plan.time_frame_end = source.time_frame_end
            if (!plan.mode) plan.mode = 'without'
        }
        appliedFrom.value = row.competencyId
    }

    const appliedFrom = ref<number | null>(null)

    // --- Completeness ---------------------------------------------------------

    function planComplete(row: FormRow): boolean {
        const plan = draft(row)
        if (plan.mode === 'remove') return true
        if (!plan.mode || (plan.mode === 'with' && !plan.key_behavior_ids.length)) return false
        return planDetailsComplete(plan)
    }

    /** How many plans the card stands for. */
    function planCount(row: FormRow): number {
        const plan = draft(row)
        if (plan.mode === 'remove') return 0
        return plan.mode === 'with' ? plan.key_behavior_ids.length : 1
    }

    const incomplete = computed(() => cards.value.filter((r) => !planComplete(r)).length)
    /** Plans the save adds (re-planned cards replace plans rather than add them). */
    const newPlanTotal = computed(() =>
        cards.value.filter((r) => !draft(r).replan && planComplete(r)).reduce((n, r) => n + planCount(r), 0),
    )
    const replanTotal = computed(() => cards.value.filter((r) => draft(r).replan).length)

    // --- One card open at a time ----------------------------------------------

    const openCard = ref<number | null>(null)

    /** The next card still missing something, starting after `after` and wrapping round. */
    function firstIncomplete(after?: number): number | null {
        const list = cards.value
        const start = after === undefined ? 0 : list.findIndex((r) => r.competencyId === after) + 1
        return [...list.slice(start), ...list.slice(0, start)].find((r) => !planComplete(r))?.competencyId ?? null
    }

    // A card appearing (a row turned into an Area of Development) opens the
    // first incomplete one when nothing valid is open.
    watch(
        () => cards.value.map((r) => r.competencyId).join(','),
        () => {
            if (!cards.value.some((r) => r.competencyId === openCard.value)) openCard.value = firstIncomplete()
        },
    )
    watch(openCard, () => (appliedFrom.value = null))

    function toggleCard(row: FormRow) {
        openCard.value = openCard.value === row.competencyId ? null : row.competencyId
    }

    /** Close this card and move on to the next one still missing something. */
    function finishCard(row: FormRow) {
        openCard.value = firstIncomplete(row.competencyId)
    }

    // --- Errors + payload -----------------------------------------------------

    function rowIndex(row: FormRow): number {
        return rows.value.findIndex((r) => r.competencyId === row.competencyId)
    }

    /** The server reports on `scores.{index}.plan.{field}`, posted via transform(). */
    function planError(row: FormRow, field: string): string | undefined {
        return (form.errors as Record<string, string>)[`scores.${rowIndex(row)}.plan.${field}`]
    }

    // A refused save opens the first card the server complained about, since a
    // collapsed card would hide its errors.
    watch(
        () => form.errors,
        (errors) => {
            const keys = Object.keys(errors)
            const failed = cards.value.find((r) => keys.some((k) => k.startsWith(`scores.${rowIndex(r)}.plan.`)))
            if (failed) openCard.value = failed.competencyId
        },
    )

    /** The `plan` a row posts, or nothing when it has no card. */
    function payloadFor(row: FormRow, drafts: Record<string, PlanDraft>): { plan?: PlanDraft } {
        const plan = drafts[String(row.competencyId)]
        return isCard(row) && plan ? { plan: planDetailsPayload(plan) } : {}
    }

    return {
        draft,
        plannedCount,
        cards,
        alreadyPlanned,
        canReplan,
        startReplan,
        cancelReplan,
        lockedBehaviorIds,
        lockedCount,
        behaviorOptions,
        modeOptions,
        modeDisabled,
        setMode,
        toggleBehavior,
        toggleAllBehaviors,
        modelOptions,
        programOptions,
        unitOptions,
        setModel,
        applyToOthers,
        appliedFrom,
        planComplete,
        planCount,
        incomplete,
        newPlanTotal,
        replanTotal,
        openCard,
        firstIncomplete,
        toggleCard,
        finishCard,
        planError,
        payloadFor,
    }
}

export type AssessmentPlans = ReturnType<typeof useAssessmentPlans>
