/**
 * The development plans an assessment puts into the employee's IDP — one card
 * per Area of Development — and the re-planning of the ones it already made.
 *
 * The draft of every competency lives on the assessment form (`form.plans`, so
 * the unsaved-changes guard sees it); this composable is everything that reads
 * or changes those drafts. The server mirrors each rule
 * (AssessmentPlanService / StoreCompetencyAssessmentRequest).
 */
import { computed, ref, type ComputedRef } from 'vue'
import type { InertiaForm } from '@inertiajs/vue3'
import {
    modelSelectOptions,
    planDetailsComplete,
    programSelectOptions,
} from '@/Components/Domain/Idp/assessmentPlanOptions'
import { useLocale } from '@/Composables/useLocale'
import type { AssessmentPlanOptions } from '@/types/idp'
import type { FormRow, KeyBehavior, PlanDraft, PlanMode, StoredPlan } from '@/Components/Domain/Competency/types'

export function blankPlan(start: string): PlanDraft {
    return {
        // A new plan always names the key behaviors it develops.
        mode: 'with',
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

    /**
     * The row's draft, for handlers and v-model: created on first use. The
     * drawer seeds one per matrix competency, so this only writes for a
     * competency that arrived after the seed.
     */
    function draft(row: FormRow): PlanDraft {
        const key = String(row.competencyId)
        if (!form.plans[key]) form.plans[key] = blankPlan(ctx.today())
        return form.plans[key]
    }

    /** The row's draft for reading — never writes, so it is safe inside computeds. */
    const EMPTY = Object.freeze(blankPlan(''))
    function peek(row: FormRow): Readonly<PlanDraft> {
        return form.plans[String(row.competencyId)] ?? EMPTY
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
        return needsPlan(row) || peek(row).replan
    }

    const cards = computed(() => rows.value.filter(isCard))
    const cardIds = computed(() => new Set(cards.value.map((r) => r.competencyId)))

    /** Whether the row shows a plan block — a Set lookup, for the template. */
    function hasCard(row: FormRow): boolean {
        return cardIds.value.has(row.competencyId)
    }

    /** Competencies already planned and not being edited. */
    const alreadyPlanned = computed(() => rows.value.filter((r) => plannedCount(r) > 0 && !peek(r).replan))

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
    }

    function cancelReplan(row: FormRow) {
        form.plans[String(row.competencyId)] = blankPlan(ctx.today())
    }

    /** Key behaviors whose plan has its result submitted: they stay. */
    function lockedBehaviorIds(row: FormRow): number[] {
        return existingPlans(row)
            .filter((p) => p.locked && p.key_behavior_id !== null)
            .map((p) => p.key_behavior_id as number)
    }

    function lockedCount(row: FormRow): number {
        return peek(row).replan ? existingPlans(row).filter((p) => p.locked).length : 0
    }

    // --- How it is planned ----------------------------------------------------

    /** The target level: what the employee has to reach, so what is planned. */
    function targetBehaviors(row: FormRow): KeyBehavior[] {
        return row.competency?.levels.find((l) => l.sequence === row.targetSequence)?.key_behaviors ?? []
    }

    /** The target level's key behaviors, plus any an existing plan develops that it no longer lists. */
    function behaviorOptions(row: FormRow): KeyBehavior[] {
        const offered = targetBehaviors(row)
        if (!peek(row).replan) return offered
        const extra = existingPlans(row)
            .filter((p) => p.key_behavior_id !== null && !offered.some((b) => b.id === p.key_behavior_id))
            .map((p) => ({ id: p.key_behavior_id as number, name_en: p.key_behavior ?? '', name_id: null }))
        return [...offered, ...extra]
    }

    /**
     * A new plan is always with key behavior. Re-planning also offers keeping a
     * plan made without one (made before that option was dropped) and, once the
     * competency is met, removing the plans.
     */
    function modeOptions(row: FormRow): PlanMode[] {
        if (!peek(row).replan) return ['with']
        const modes: PlanMode[] = ['with']
        if (existingPlans(row).some((p) => p.key_behavior_id === null)) modes.unshift('without')
        if (rowMet(row) !== false) modes.push('remove')
        return modes
    }

    function modeDisabled(row: FormRow, mode: PlanMode): boolean {
        if (mode === 'with' && !behaviorOptions(row).length) return true
        // A plan with its result submitted cannot be dropped by switching modes.
        return lockedCount(row) > 0 && peek(row).mode !== mode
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

    /**
     * The competency's programs under the chosen model. When re-planning, the
     * program the plans store stays on offer (the server exempts it), so an
     * unrelated edit never blanks it.
     */
    function programOptions(row: FormRow) {
        const plan = peek(row)
        const stored = plan.replan ? (existingPlans(row).find((p) => !p.locked) ?? existingPlans(row)[0])?.development_program : ''
        return programSelectOptions(ctx.options(), row.competencyId, plan.development_model_id, locale.value, stored ?? '')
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
     * Copy the development model onto every other card; each keeps its own
     * program when it still fits, since programs belong to a competency.
     */
    function applyToOthers(row: FormRow) {
        const source = draft(row)
        for (const other of cards.value) {
            if (other.competencyId === row.competencyId) continue
            const plan = draft(other)
            if (plan.mode === 'remove') continue
            setModel(other, source.development_model_id)
        }
        appliedFrom.value = row.competencyId
    }

    /** The card whose model was last copied to the others, for its "done" tick. */
    const appliedFrom = ref<number | null>(null)

    // --- Completeness ---------------------------------------------------------

    function planComplete(row: FormRow): boolean {
        const plan = peek(row)
        if (plan.mode === 'remove') return true
        if (!plan.mode || (plan.mode === 'with' && !plan.key_behavior_ids.length)) return false
        // The employee sets the target and time frame on their IDP.
        return planDetailsComplete(plan, { targets: false })
    }

    /** How many plans the card stands for. */
    function planCount(row: FormRow): number {
        const plan = peek(row)
        if (plan.mode === 'remove') return 0
        return plan.mode === 'with' ? plan.key_behavior_ids.length : 1
    }

    const incomplete = computed(() => cards.value.filter((r) => !planComplete(r)).length)
    /** Plans the save adds (re-planned cards replace plans rather than add them). */
    const newPlanTotal = computed(() =>
        cards.value.filter((r) => !peek(r).replan && planComplete(r)).reduce((n, r) => n + planCount(r), 0),
    )
    const replanTotal = computed(() => cards.value.filter((r) => peek(r).replan).length)

    // --- Errors + payload -----------------------------------------------------

    function rowIndex(row: FormRow): number {
        return rows.value.findIndex((r) => r.competencyId === row.competencyId)
    }

    /** The server reports on `scores.{index}.plan.{field}`, posted via transform(). */
    function planError(row: FormRow, field: string): string | undefined {
        return (form.errors as Record<string, string>)[`scores.${rowIndex(row)}.plan.${field}`]
    }

    /** The `plan` a row posts, or nothing when it has no card. */
    function payloadFor(row: FormRow, drafts: Record<string, PlanDraft>): { plan?: PlanDraft } {
        const plan = drafts[String(row.competencyId)]
        if (!isCard(row) || !plan) return {}
        // The targets are the employee's: send none.
        return { plan: { ...plan, target: '', uom: '', time_frame_start: '', time_frame_end: '' } }
    }

    return {
        draft,
        plannedCount,
        cards,
        hasCard,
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
        setModel,
        applyToOthers,
        appliedFrom,
        planComplete,
        planCount,
        incomplete,
        newPlanTotal,
        replanTotal,
        planError,
        payloadFor,
    }
}

export type AssessmentPlans = ReturnType<typeof useAssessmentPlans>
