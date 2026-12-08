<script setup lang="ts">
import { onMounted, onUnmounted, watch } from 'vue'
import { useLocale } from '@/Composables/useLocale'

/**
 * Pop-up listing every field a rejected save failed on.
 *
 * A form's fields run down a scrolling drawer, so a summary printed at the top
 * of the form is off-screen exactly when it is needed. This opens over
 * whatever the user is looking at; closing it returns them to the form, where
 * each field still carries its own message.
 *
 *   <ErrorSummaryDialog :show="showErrors" :items="errorList" @close="showErrors = false" />
 */
const props = defineProps<{
    show: boolean
    title?: string
    items: Array<{ key: string; label: string; message: string }>
}>()

const emit = defineEmits<{ (e: 'close'): void }>()

const { t } = useLocale()

function onKeydown(e: KeyboardEvent) {
    if (props.show && (e.key === 'Escape' || e.key === 'Enter')) emit('close')
}

watch(
    () => props.show,
    (open) => {
        document.body.style.overflow = open ? 'hidden' : ''
    },
)

onMounted(() => document.addEventListener('keydown', onKeydown))
onUnmounted(() => {
    document.removeEventListener('keydown', onKeydown)
    document.body.style.overflow = ''
})
</script>

<template>
    <Teleport to="body">
        <Transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="opacity-0"
            leave-active-class="transition duration-150 ease-in"
            leave-to-class="opacity-0"
        >
            <div
                v-if="show"
                class="fixed inset-0 z-[60] flex items-center justify-center overflow-y-auto bg-slate-900/50 p-4 backdrop-blur-[2px]"
                @click.self="emit('close')"
            >
                <div
                    class="flex max-h-[85vh] w-full max-w-lg flex-col overflow-hidden rounded-2xl bg-white shadow-2xl ring-1 ring-black/5"
                    role="alertdialog"
                    aria-modal="true"
                    aria-labelledby="error-summary-title"
                >
                    <!-- Header -->
                    <div class="relative flex shrink-0 items-start gap-4 border-b border-red-100 bg-gradient-to-b from-red-50 to-white px-6 pb-5 pt-6">
                        <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-red-100 text-red-600 ring-4 ring-red-50">
                            <i class="fa-solid fa-triangle-exclamation text-lg" />
                        </div>
                        <div class="min-w-0 flex-1 pr-6">
                            <h3 id="error-summary-title" class="text-base font-bold text-slate-800">
                                {{ title ?? t.common.errorSummaryTitle }}
                            </h3>
                            <p class="mt-0.5 text-sm text-slate-500">
                                {{
                                    items.length === 1
                                        ? t.common.errorSummaryHintOne
                                        : t.common.errorSummaryHint.replace('{n}', String(items.length))
                                }}
                            </p>
                        </div>
                        <button
                            type="button"
                            class="absolute right-4 top-4 flex h-8 w-8 items-center justify-center rounded-full text-slate-400 transition hover:bg-slate-100 hover:text-slate-600"
                            :aria-label="t.common.errorSummaryClose"
                            @click="emit('close')"
                        >
                            <i class="fa-solid fa-xmark" />
                        </button>
                    </div>

                    <!-- One row per field -->
                    <ul class="min-h-0 flex-1 space-y-2 overflow-y-auto overscroll-contain px-6 py-4">
                        <li
                            v-for="(item, i) in items"
                            :key="item.key"
                            class="flex items-start gap-3 rounded-lg border border-slate-200 bg-white px-3.5 py-2.5"
                        >
                            <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-red-50 text-[11px] font-semibold text-red-600">
                                {{ i + 1 }}
                            </span>
                            <div class="min-w-0 break-words">
                                <p class="text-sm font-semibold text-slate-800">{{ item.label }}</p>
                                <p class="text-xs leading-relaxed text-slate-500">{{ item.message }}</p>
                            </div>
                        </li>
                    </ul>

                    <!-- Footer -->
                    <div class="flex shrink-0 justify-end border-t border-slate-100 bg-slate-50 px-6 py-3.5">
                        <button
                            type="button"
                            class="inline-flex min-w-28 items-center justify-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-hover focus:outline-none focus:ring-2 focus:ring-primary/40 focus:ring-offset-2"
                            @click="emit('close')"
                        >
                            <i class="fa-solid fa-pen-to-square text-xs" />
                            {{ t.common.errorSummaryClose }}
                        </button>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
