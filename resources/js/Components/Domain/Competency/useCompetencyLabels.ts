import { useLocale } from '@/Composables/useLocale'
import type { LadderLevel, LevelRef } from '@/Components/Domain/Competency/types'

/** How the competency screens name things, in the viewer's language. */
export function useCompetencyLabels() {
    const { t, locale } = useLocale()

    /** The preferred-language name, falling back to the other. */
    function localName(x: { name_en: string | null; name_id: string | null }): string {
        const preferred = locale.value === 'id' ? x.name_id : x.name_en
        return (preferred ?? '').trim() || x.name_en || x.name_id || ''
    }

    /** "Proficiency Level - 3", or "Level 0" for no rung. */
    function levelLabel(level: LevelRef | LadderLevel | null | undefined): string {
        if (!level || !level.sequence) return t.value.competency.levelZero
        return `${t.value.idp.settings.proficiencyLevel} - ${level.sequence}`
    }

    /** "5 of 7 competencies met". */
    function fitText(fit: { met: number; total: number }): string {
        return t.value.competency.fitOf.replace('{met}', String(fit.met)).replace('{total}', String(fit.total))
    }

    return { localName, levelLabel, fitText }
}
