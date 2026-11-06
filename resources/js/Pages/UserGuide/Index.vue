<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AppLayout from '@/Layouts/AppLayout.vue'
import PageHeader from '@/Components/UI/PageHeader.vue'
import Drawer from '@/Components/Domain/Drawer.vue'
import UnsavedChangesDialog from '@/Components/Domain/UnsavedChangesDialog.vue'
import SearchableSelect from '@/Components/UI/SearchableSelect.vue'
import { useLocale } from '@/Composables/useLocale'
import { seedForm, useUnsavedGuard } from '@/Composables/useUnsavedGuard'
import { route } from '@/Config/route'

const { t } = useLocale()

interface Guide {
    id: number
    title: string
    description: string | null
    file_name: string
    file_size: string | null
    target_role: string
    uploader?: { name: string } | null
    created_at: string
    /** Server-decided: true only for a PDF, the one format a browser renders. */
    viewable: boolean
}

const props = defineProps<{
    guides: Guide[]
    canManage: boolean
}>()

/**
 * The guide being read in the page. A PDF is shown in an iframe over the
 * list — the file is served inline by `user_guide.view`, so the browser's own
 * PDF viewer does the rendering (paging, zoom, search and print come free).
 */
const reading = ref<Guide | null>(null)

const readingUrl = computed(() =>
    reading.value ? route('user_guide.view', reading.value.id) : '',
)

const drawerOpen = ref(false)
const dragOver = ref(false)
const fileInput = ref<HTMLInputElement | null>(null)

type GuideFormData = {
    title: string
    description: string
    target_role: string
    file: File | null
}

function blankGuide(): GuideFormData {
    return { title: '', description: '', target_role: 'all', file: null }
}

const form = useForm<GuideFormData>(blankGuide())

const fileSizeLabel = computed(() => {
    if (!form.file) return ''
    const kb = form.file.size / 1024
    return kb < 1024 ? `${kb.toFixed(0)} KB` : `${(kb / 1024).toFixed(1)} MB`
})

function open() {
    // Seeded as both data and defaults, so `isDirty` — which drives the
    // discard prompt — measures this sitting's edits (see `seedForm`).
    seedForm(form, blankGuide())
    if (fileInput.value) fileInput.value.value = ''
    drawerOpen.value = true
}

function close() {
    drawerOpen.value = false
    seedForm(form, blankGuide())
    if (fileInput.value) fileInput.value.value = ''
}

// The upload is thrown away when the drawer closes, so confirm first when there
// is something to lose. Backdrop click, Escape and Cancel all route here.
const { confirming, requestClose, discard } = useUnsavedGuard(form, close)

function onFile(e: Event) {
    form.file = (e.target as HTMLInputElement).files?.[0] ?? null
}

function onDrop(e: DragEvent) {
    dragOver.value = false
    const file = e.dataTransfer?.files?.[0]
    if (file) form.file = file
}

function clearFile() {
    form.file = null
    if (fileInput.value) fileInput.value.value = ''
}

function submit() {
    form.post(route('user_guide.store'), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => close(),
    })
}

function remove(guide: Guide) {
    if (confirm(t.value.guide.confirmDelete)) {
        router.delete(route('user_guide.destroy', guide.id), { preserveScroll: true })
    }
}
</script>

<template>
    <Head :title="t.guide.title" />

    <AppLayout>
        <PageHeader :title="t.guide.title" :subtitle="t.guide.subtitle">
            <template #actions>
                <button
                    v-if="canManage"
                    type="button"
                    class="inline-flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white transition hover:bg-primary-hover"
                    @click="open"
                >
                    <i class="fa-solid fa-plus text-xs" /> {{ t.guide.add }}
                </button>
            </template>
        </PageHeader>

        <div v-if="guides.length" class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <div v-for="guide in guides" :key="guide.id" class="flex flex-col rounded-xl border border-border bg-white p-5 shadow-sm">
                <div class="mb-3 flex h-11 w-11 items-center justify-center rounded-lg bg-red-50 text-primary">
                    <i class="fa-solid fa-file-lines" />
                </div>
                <h3 class="font-bold text-slate-800">{{ guide.title }}</h3>
                <p class="mt-1 flex-1 text-sm text-slate-500">{{ guide.description || '—' }}</p>
                <div class="mt-3 flex items-center justify-between text-xs text-slate-400">
                    <span>{{ guide.file_size }} · {{ guide.target_role }}</span>
                </div>
                <div class="mt-4 flex items-center gap-2 border-t border-border pt-3">
                    <button
                        v-if="guide.viewable"
                        type="button"
                        class="inline-flex flex-1 items-center justify-center gap-2 rounded-md bg-primary px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-primary-hover"
                        @click="reading = guide"
                    >
                        <i class="fa-solid fa-eye" /> {{ t.guide.view }}
                    </button>
                    <a
                        :href="route('user_guide.download', guide.id)"
                        class="inline-flex flex-1 items-center justify-center gap-2 rounded-md border border-primary/30 px-3 py-1.5 text-xs font-semibold text-primary transition hover:bg-primary hover:text-white"
                    >
                        <i class="fa-solid fa-download" /> {{ t.guide.download }}
                    </a>
                    <button v-if="canManage" class="h-8 w-8 rounded-md text-slate-400 hover:bg-red-50 hover:text-red-600" @click="remove(guide)">
                        <i class="fa-solid fa-trash text-xs" />
                    </button>
                </div>
            </div>
        </div>

        <div v-else class="rounded-xl border border-dashed border-border bg-white py-16 text-center text-sm text-slate-400">
            {{ t.guide.empty }}
        </div>

        <!-- Reader: the PDF itself, full height, over the list -->
        <Teleport to="body">
            <div
                v-if="reading"
                class="fixed inset-0 z-50 flex flex-col bg-black/60 p-4 sm:p-8"
                @click.self="reading = null"
            >
                <div class="flex min-h-0 w-full flex-1 flex-col overflow-hidden rounded-xl bg-white shadow-xl">
                    <header class="flex items-center gap-3 border-b border-border px-5 py-3">
                        <div class="min-w-0 flex-1">
                            <h3 class="truncate font-bold text-slate-800">{{ reading.title }}</h3>
                            <p class="truncate text-xs text-slate-400">{{ reading.file_name }}</p>
                        </div>
                        <a
                            :href="route('user_guide.download', reading.id)"
                            class="inline-flex items-center gap-2 rounded-md border border-primary/30 px-3 py-1.5 text-xs font-semibold text-primary transition hover:bg-primary hover:text-white"
                        >
                            <i class="fa-solid fa-download" /> {{ t.guide.download }}
                        </a>
                        <button
                            type="button"
                            class="flex h-8 w-8 items-center justify-center rounded-md text-slate-400 transition hover:bg-slate-100 hover:text-slate-600"
                            :aria-label="t.guide.close"
                            @click="reading = null"
                        >
                            <i class="fa-solid fa-xmark" />
                        </button>
                    </header>

                    <iframe :src="readingUrl" :title="reading.title" class="min-h-0 w-full flex-1 border-0" />
                </div>
            </div>
        </Teleport>

        <!-- Upload drawer (slides in from the right) -->
        <Drawer :show="drawerOpen" :title="t.guide.add" @close="requestClose">
            <form id="guide-form" class="space-y-6" @submit.prevent="submit">
                <!-- File dropzone -->
                <div>
                    <label class="mb-1.5 block text-sm font-medium text-slate-700">{{ t.guide.file }}</label>

                    <label
                        v-if="!form.file"
                        class="group relative flex cursor-pointer flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed px-6 py-10 text-center transition"
                        :class="[
                            dragOver ? 'border-primary bg-red-50/60' : 'border-border bg-slate-50/60 hover:border-primary/50 hover:bg-red-50/30',
                            form.errors.file ? 'border-red-400' : '',
                        ]"
                        @dragover.prevent="dragOver = true"
                        @dragleave.prevent="dragOver = false"
                        @drop.prevent="onDrop"
                    >
                        <span class="flex h-12 w-12 items-center justify-center rounded-full bg-white text-primary shadow-sm ring-1 ring-black/5 transition group-hover:scale-105">
                            <i class="fa-solid fa-cloud-arrow-up text-lg" />
                        </span>
                        <span class="text-sm font-semibold text-slate-700">
                            {{ t.guide.dropHint }}
                        </span>
                        <span class="text-xs text-slate-400">{{ t.guide.acceptedFormats }}</span>
                        <input ref="fileInput" type="file" accept=".pdf,.doc,.docx,.ppt,.pptx" class="absolute inset-0 cursor-pointer opacity-0" @change="onFile">
                    </label>

                    <!-- Selected file preview -->
                    <div v-else class="flex items-center gap-3 rounded-xl border border-border bg-white p-3 shadow-sm">
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-red-50 text-primary">
                            <i class="fa-solid fa-file-lines" />
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-800">{{ form.file.name }}</p>
                            <p class="text-xs text-slate-400">{{ fileSizeLabel }}</p>
                        </div>
                        <button type="button" class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-slate-400 transition hover:bg-red-50 hover:text-red-600" @click="clearFile">
                            <i class="fa-solid fa-xmark" />
                        </button>
                    </div>

                    <p v-if="form.errors.file" class="mt-1.5 text-xs text-red-600">{{ form.errors.file }}</p>
                </div>

                <div>
                    <label class="mb-1.5 block text-sm font-medium text-slate-700">{{ t.guide.guideTitle }}</label>
                    <input v-model="form.title" class="w-full rounded-lg border bg-white px-3 py-2 text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary" :class="form.errors.title ? 'border-red-500' : 'border-border'">
                    <p v-if="form.errors.title" class="mt-1 text-xs text-red-600">{{ form.errors.title }}</p>
                </div>

                <div>
                    <label class="mb-1.5 block text-sm font-medium text-slate-700">{{ t.guide.description }}</label>
                    <textarea v-model="form.description" rows="3" class="w-full rounded-lg border border-border bg-white px-3 py-2 text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary" />
                </div>

                <div>
                    <label class="mb-1.5 block text-sm font-medium text-slate-700">{{ t.guide.targetRole }}</label>
                    <SearchableSelect
                        v-model="form.target_role"
                        :options="[{ value: 'all', label: 'all' }, { value: 'manager', label: 'manager' }, { value: 'admin', label: 'admin' }]"
                    />
                </div>
            </form>

            <template #footer>
                <button class="rounded-md border border-border px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50" @click="requestClose">
                    {{ t.guide.cancel }}
                </button>
                <button type="submit" form="guide-form" :disabled="form.processing || !form.file" class="inline-flex items-center gap-2 rounded-md bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-hover disabled:opacity-60">
                    <i v-if="form.processing" class="fa-solid fa-spinner fa-spin text-xs" />
                    {{ t.guide.save }}
                </button>
            </template>
        </Drawer>

        <!-- Unsaved-changes prompt, raised when the drawer is closed dirty. -->
        <UnsavedChangesDialog
            :show="confirming"
            @confirm="discard"
            @close="confirming = false"
        />
    </AppLayout>
</template>
