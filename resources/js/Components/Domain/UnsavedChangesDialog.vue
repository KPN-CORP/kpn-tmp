<script setup lang="ts">
import { computed } from 'vue'
import ConfirmDialog from '@/Components/Domain/ConfirmDialog.vue'
import { useLocale } from '@/Composables/useLocale'

/**
 * The "keep editing / discard" prompt raised when a drawer form is closed with
 * unsaved edits. Pairs with `useUnsavedGuard`:
 *
 *   <UnsavedChangesDialog
 *       :show="confirming"
 *       @confirm="discard"
 *       @close="confirming = false"
 *   />
 *
 * `message` overrides the generic wording where a screen can name what is
 * about to be lost.
 *
 * `canSave` adds a third way out — "Save as draft" — for a form whose partial
 * state is worth keeping. Without it the only two outcomes both lose the work:
 * carry on typing, or throw it away. The caller decides when a draft is
 * saveable (the result drawer wants at least one field filled and a usable
 * evidence link) and owns what saving does.
 */
const props = defineProps<{ show: boolean; message?: string; canSave?: boolean }>()

defineEmits<{ (e: 'confirm'): void; (e: 'save'): void; (e: 'close'): void }>()

const { t } = useLocale()

const message = computed(() => props.message ?? t.value.common.discardMessage)
</script>

<template>
    <ConfirmDialog
        :show="show"
        :title="t.common.discardTitle"
        :message="message"
        :confirm-label="t.common.discardConfirm"
        :cancel-label="t.common.keepEditing"
        :alt-label="canSave ? t.common.saveAsDraft : undefined"
        variant="danger"
        icon="fa-solid fa-triangle-exclamation"
        @confirm="$emit('confirm')"
        @alt="$emit('save')"
        @close="$emit('close')"
    />
</template>
