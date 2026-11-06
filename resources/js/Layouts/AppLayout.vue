<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import Sidebar from '@/Components/Layout/Sidebar.vue'
import Topbar from '@/Components/Layout/Topbar.vue'
import { useLocale } from '@/Composables/useLocale'

const { t } = useLocale()

const sidebarOpen = ref(false)

// Close the mobile drawer after navigating to a new page.
let stopNavListener: (() => void) | undefined

onMounted(() => {
    stopNavListener = router.on('navigate', () => {
        sidebarOpen.value = false
    })
})

onUnmounted(() => {
    stopNavListener?.()
})

// --- Global flash messages (success / error) ---
const page = usePage()
const flash = computed(() => (page.props.flash ?? {}) as { success?: string | null; error?: string | null })

const banner = ref<{ type: 'success' | 'error'; message: string } | null>(null)
let hideTimer: ReturnType<typeof setTimeout> | undefined

function show(type: 'success' | 'error', message: string) {
    banner.value = { type, message }
    clearTimeout(hideTimer)
    // Auto-dismiss success quickly; keep errors up longer so they can be read.
    hideTimer = setTimeout(() => (banner.value = null), type === 'error' ? 12000 : 5000)
}

/**
 * A rejected save has to announce itself.
 *
 * Forms gather their errors in a summary at the top of the drawer, which on a
 * long form is off-screen — testing reported saving and seeing nothing happen
 * unless you scrolled back up. Inertia puts validation errors on the page for
 * EVERY form, so watching them here covers the whole app rather than one
 * drawer at a time, and reuses the banner the server's flash already lights.
 */
const errorBag = computed(() => Object.keys((page.props.errors ?? {}) as Record<string, string>))

watch(errorBag, (keys) => {
    // Deliberately NOT skipped when the same fields fail twice: pressing Save
    // again without fixing anything is exactly when the banner is needed, and
    // comparing against the previous keys would swallow it.
    if (keys.length === 0) {
        return
    }

    show('error', keys.length === 1
        ? t.value.common.saveFailedOne
        : t.value.common.saveFailed.replace('{n}', String(keys.length)))

    // Bring the form's own summary into view as well, so the detail is where
    // the eye goes next. Best effort: a form that marks no summary just gets
    // the banner.
    nextTick(() => {
        document.querySelector('[data-error-summary]')
            ?.scrollIntoView({ behavior: 'smooth', block: 'center' })
    })
})

watch(
    flash,
    (value) => {
        if (value.error) {
            show('error', value.error)
        } else if (value.success) {
            show('success', value.success)
        } else {
            banner.value = null
            clearTimeout(hideTimer)
        }
    },
    { immediate: true, deep: true },
)

onUnmounted(() => clearTimeout(hideTimer))
</script>

<template>
    <div class="flex min-h-screen bg-page">
        <Sidebar
            :open="sidebarOpen"
            @close="sidebarOpen = false"
        />

        <!-- Mobile backdrop -->
        <div
            v-if="sidebarOpen"
            class="fixed inset-0 z-40 bg-black/50 lg:hidden"
            @click="sidebarOpen = false"
        />

        <div class="flex min-h-screen min-w-0 flex-1 flex-col lg:ml-[var(--sidebar-width)]">
            <Topbar @toggle-sidebar="sidebarOpen = !sidebarOpen" />

            <!-- Global flash banner -->
            <Transition
                enter-active-class="transition duration-200 ease-out"
                enter-from-class="-translate-y-2 opacity-0"
                leave-active-class="transition duration-150 ease-in"
                leave-to-class="-translate-y-2 opacity-0"
            >
                <div
                    v-if="banner"
                    class="fixed right-4 top-4 z-[70] max-w-md"
                >
                    <div
                        class="flex items-start gap-3 rounded-lg border px-4 py-3 shadow-lg"
                        :class="banner.type === 'error'
                            ? 'border-red-200 bg-red-50 text-red-800'
                            : 'border-emerald-200 bg-emerald-50 text-emerald-800'"
                    >
                        <i
                            class="mt-0.5 text-sm"
                            :class="banner.type === 'error' ? 'fa-solid fa-circle-exclamation' : 'fa-solid fa-circle-check'"
                        />
                        <p class="flex-1 text-sm leading-relaxed">{{ banner.message }}</p>
                        <button
                            type="button"
                            class="text-slate-400 transition hover:text-slate-600"
                            @click="banner = null"
                        >
                            <i class="fa-solid fa-xmark text-xs" />
                        </button>
                    </div>
                </div>
            </Transition>

            <main class="min-w-0 flex-1 p-4 sm:p-6 lg:p-8">
                <slot />
            </main>
        </div>
    </div>
</template>
