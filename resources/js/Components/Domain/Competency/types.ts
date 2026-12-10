/**
 * The competency-assessment wire contract (CompetencyAssessmentService::present
 * and MatrixGradeSettingService::forAssessment) plus the form's own shapes,
 * shared by the read-out, the input drawer and its plan cards.
 */
import type { Ranges, Verdict } from '@/Components/Domain/verdictRange'

export interface LevelRef {
    id: number | null
    sequence: number
    code: string | null
    name_en: string | null
    name_id: string | null
}

/** An IDP plan the assessment already created for a competency. */
export interface StoredPlan {
    id: number
    key_behavior_id: number | null
    key_behavior: string | null
    development_model_id: number
    development_program: string
    target: number | null
    uom: string | null
    time_frame_start: string | null
    time_frame_end: string | null
    /** Its result is pending or approved, so it can no longer change. */
    locked: boolean
}

export interface ScoreView {
    competency_id: number
    code: string | null
    name_en: string | null
    name_id: string | null
    competency_type: string | null
    target: LevelRef
    achieved: LevelRef
    met: boolean
    /** Levels above (+) or below (-) the target. Absent on a matrix comparison. */
    gap?: number
    /** The assessor's description — given when the score is off target. */
    description?: string | null
    /** False only when comparing against another grade's matrix and this competency was never scored. */
    assessed?: boolean
    /** IDP plans this assessment created for the competency. */
    planned?: number
    plans?: StoredPlan[]
}

export interface Assessment {
    id: number
    period: number
    assessment_date: string | null
    proposed_grade: string | null
    priority_for_development: string | null
    matrix_grade: string | null
    legacy: boolean
    scores: ScoreView[]
    /** The cut-offs the verdict was judged by — the grade's, as they stood when saved. */
    fit: ({ met: number; total: number; status: Verdict } & Ranges) | null
}

export interface KeyBehavior {
    id: number
    name_en: string
    name_id: string | null
}

export interface LadderLevel {
    id: number
    sequence: number
    code: string | null
    name_en: string
    name_id: string | null
    is_active: boolean
    key_behaviors: KeyBehavior[]
}

export interface MatrixCompetency {
    id: number
    code: string | null
    name_en: string
    name_id: string | null
    competency_type: string | null
    levels: LadderLevel[]
}

export interface MatrixGradeView extends Ranges {
    period: number
    grade: string
    /** Which matrix applied to this employee — null = every unit / every position. */
    business_unit: string | null
    position: string | null
    targets: { competency_id: number; target_sequence: number; target_level_id: number }[]
}

export interface AssessmentMatrix {
    grades: MatrixGradeView[]
    competencies: MatrixCompetency[]
}

/** One competency of the proposed grade's matrix, as the input form scores it. */
export interface FormRow {
    competency: MatrixCompetency | undefined
    competencyId: number
    targetSequence: number
    /** Active rungs, plus whichever one is picked (it may since have been switched off). */
    options: LadderLevel[]
}

export type PlanMode = 'with' | 'without' | 'remove'

/** The fields every assessment plan carries, whichever form edits it. */
export interface PlanDetails {
    development_model_id: number | null
    development_program: string
    target: string | number | null
    uom: string
    time_frame_start: string
    time_frame_end: string
}

/** The plan the input form sets for one competency. */
export interface PlanDraft extends PlanDetails {
    mode: '' | PlanMode
    /** Editing the plans this assessment already created, not making new ones. */
    replan: boolean
    key_behavior_ids: number[]
}
