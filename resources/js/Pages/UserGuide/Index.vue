<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AppLayout from '@/Layouts/AppLayout.vue'
import PageHeader from '@/Components/UI/PageHeader.vue'
import Drawer from '@/Components/Domain/Drawer.vue'
import UnsavedChangesDialog from '@/Components/Domain/UnsavedChangesDialog.vue'
import SearchableSelect from '@/Components/UI/SearchableSelect.vue'
import ClientTable, { type Column } from '@/Components/Domain/ClientTable.vue'
import { formatDateTime } from '@/Composables/useDate'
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
    /** Server-decided: true for a PDF or a .txt, the formats a browser renders. */
    viewable: boolean
}

const props = defineProps<{
    guides: Guide[]
    canManage: boolean
}>()

/**
 * The guide being read in the page. A PDF or .txt is shown in an iframe over
 * the list — the file is served inline by `user_guide.view`, so the browser
 * renders it (for a PDF its own viewer: paging, zoom, search and print).
 */
const reading = ref<Guide | null>(null)

const readingUrl = computed(() =>
    reading.value ? route('user_guide.view', reading.value.id) : '',
)

/** One row per guide; the search matches title, description, file name and audience. */
const search = ref('')

const filteredGuides = computed(() => {
    const term = search.value.trim().toLowerCase()
    if (!term) return props.guides
    return props.guides.filter((guide) =>
        [guide.title, guide.description, guide.file_name, guide.target_role]
            .some((field) => (field ?? '').toLowerCase().includes(term)),
    )
})

const columns = computed<Column[]>(() => [
    { key: 'title', label: t.value.guide.guideTitle, sortable: true },
    { key: 'target_role', label: t.value.guide.targetRole, sortable: true, thClass: 'w-36' },
    { key: 'file_size', label: t.value.guide.size, thClass: 'w-24' },
    { key: 'created_at', label: t.value.guide.uploaded, sortable: true, thClass: 'w-44' },
    { key: 'actions', label: '', align: 'right', thClass: 'w-56' },
])

function fileIcon(guide: Guide): string {
    const ext = guide.file_name.split('.').pop()?.toLowerCase()
    if (ext === 'pdf') return 'fa-solid fa-file-pdf'
    if (ext === 'doc' || ext === 'docx') return 'fa-solid fa-file-word'
    if (ext === 'ppt' || ext === 'pptx') return 'fa-solid fa-file-powerpoint'
    return 'fa-solid fa-file-lines'
}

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

        <section class="overflow-hidden rounded-xl border border-border bg-white shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-border/60 p-5">
                <h3 class="flex items-center gap-2 text-base font-semibold text-slate-800">
                    {{ t.guide.guides }}
                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-500">
                        {{ filteredGuides.length }}
                    </span>
                </h3>

                <div class="relative">
                    <i class="fa-solid fa-magnifying-glass pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-xs text-slate-400" />
                    <input
                        v-model="search"
                        type="search"
                        :placeholder="t.guide.searchPlaceholder"
                        class="w-64 rounded-md border border-border bg-white py-2 pl-9 pr-3 text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary"
                    >
                </div>
            </div>

            <ClientTable
                :columns="columns"
                :rows="filteredGuides"
                row-key="id"
                :per-page="10"
                :initial-sort="{ key: 'created_at', dir: 'desc' }"
                :empty-text="guides.length ? t.guide.noMatch : t.guide.empty"
                numbered
            >
                <template #cell-title="{ row }">
                    <div class="flex items-start gap-3">
                        <span class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-red-50 text-primary">
                            <i :class="fileIcon(row)" class="text-sm" />
                        </span>
                        <div class="min-w-0">
                            <p class="font-semibold text-slate-800">{{ row.title }}</p>
                            <p v-if="row.description" class="mt-0.5 line-clamp-2 text-xs text-slate-500">{{ row.description }}</p>
                            <p class="mt-0.5 truncate text-xs text-slate-400">{{ row.file_name }}</p>
                        </div>
                    </div>
                </template>

                <template #cell-target_role="{ value }">
                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium capitalize text-slate-600">{{ value }}</span>
                </template>

                <template #cell-file_size="{ value }">
                    <span class="whitespace-nowrap text-sm text-slate-600">{{ value || '—' }}</span>
                </template>

                <template #cell-created_at="{ row }">
                    <div class="whitespace-nowrap text-sm text-slate-600">{{ formatDateTime(row.created_at) }}</div>
                    <div v-if="row.uploader?.name" class="text-xs text-slate-400">{{ row.uploader.name }}</div>
                </template>

                <template #cell-actions="{ row }">
                    <div class="flex items-center justify-end gap-1.5">
                        <button
                            v-if="row.viewable"
                            type="button"
                            class="inline-flex items-center gap-1.5 rounded-md bg-primary px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-primary-hover"
                            @click="reading = row"
                        >
                            <i class="fa-solid fa-eye" /> {{ t.guide.view }}
                        </button>
                        <a
                            :href="route('user_guide.download', row.id)"
                            class="inline-flex items-center gap-1.5 rounded-md border border-primary/30 px-3 py-1.5 text-xs font-semibold text-primary transition hover:bg-primary hover:text-white"
                        >
                            <i class="fa-solid fa-download" /> {{ t.guide.download }}
                        </a>
                        <button
                            v-if="canManage"
                            type="button"
                            class="flex h-8 w-8 items-center justify-center rounded-md text-slate-400 transition hover:bg-red-50 hover:text-red-600"
                            :title="t.guide.delete"
                            @click="remove(row)"
                        >
                            <i class="fa-solid fa-trash text-xs" />
                        </button>
                    </div>
                </template>
            </ClientTable>
        </section>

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
                        <input ref="fileInput" type="file" accept=".pdf,.txt,.doc,.docx,.ppt,.pptx" class="absolute inset-0 cursor-pointer opacity-0" @change="onFile">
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
