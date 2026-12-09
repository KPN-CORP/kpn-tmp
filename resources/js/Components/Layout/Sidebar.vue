<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3'
import { computed, reactive } from 'vue'
import { useNavigation, type ResolvedNavChild } from '@/Composables/useNavigation'
import { useLocale } from '@/Composables/useLocale'
import { route } from '@/Config/route'

const { t } = useLocale()
const page = usePage()

defineProps<{
    open?: boolean
}>()

defineEmits<{
    close: []
}>()

const menus = useNavigation()

// Group the flat list by section for the headed blocks in the menu.
const groupedMenus = computed(() =>
    menus.value.reduce(
        (groups, menu) => {
            ;(groups[menu.section] ??= []).push(menu)
            return groups
        },
        {} as Record<string, typeof menus.value>,
    ),
)

// The current path without its query string — a list's `?page=2` or a
// screen's `?package=3` is still the same page as far as the menu is concerned.
function currentPath() {
    return page.url.split('?')[0]
}

// Every path the menu itself owns, wherever it sits. A path that IS another
// menu item belongs to that item and to nothing else — which is what stops a
// prefix match claiming it. The set has to span the whole menu, not one
// parent's children: `/employee-data/idp` lives under Administration › Employee Data
// while `/idp` lives under My Account › Development Plan, so a siblings-only
// check left Team Development Plan highlighted on the Administration screen.
const menuPaths = computed(
    () =>
        new Set(
            menus.value.flatMap((menu) => [
                ...(menu.href ? [menu.href] : []),
                ...(menu.children?.map((child) => child.href) ?? []),
            ]),
        ),
)

// Which VISIBLE child owns each claimed prefix. Two items may claim the same
// one — a member's plan is reachable from My Account › Team and from
// Administration › Employee Data — and `ownsPriority` settles it, in the same
// direction the page's own Back button goes. Built from the resolved menu, so
// an item the user cannot see never wins a claim.
const owners = computed(() => {
    const out = new Map<string, { href: string; priority: number }>()

    for (const menu of menus.value) {
        for (const child of menu.children ?? []) {
            for (const prefix of child.owns ?? []) {
                const priority = child.ownsPriority ?? 0
                const held = out.get(prefix)
                if (!held || priority > held.priority) {
                    out.set(prefix, { href: child.href, priority })
                }
            }
        }
    }

    return out
})

// Active when the current path matches the item exactly, or when the item owns
// the path. Inertia's `page.url` is the current path, and nav hrefs come from
// `route()`, which is relative for this reason.
//
// Children match EXACTLY unless they declare `owns`: sibling paths can share a
// prefix (`/idp-setting` vs `/idp-setting/development-model`), so prefix
// matching by default would light up more than one. A claimed prefix never
// swallows a path that IS another menu destination — that is what keeps
// `/idp/my` with its own item rather than with Team.
function under(url: string, prefix: string) {
    return url === prefix || url.startsWith(prefix + '/')
}

function isActive(href: string) {
    const url = currentPath()

    return under(url, href) && (url === href || !menuPaths.value.has(url))
}

function isChildActive(child: ResolvedNavChild) {
    const url = currentPath()
    if (url === child.href) return true
    if (menuPaths.value.has(url)) return false

    return (child.owns ?? []).some(
        (prefix) => under(url, prefix) && owners.value.get(prefix)?.href === child.href,
    )
}

// A parent dropdown is "active" when one of its children is the current page —
// by the CHILD's own rule, so a parent never claims a page its children would
// not.
function isParentActive(children?: ResolvedNavChild[]) {
    return !!children?.some(isChildActive)
}

// Which dropdowns are expanded. Keyed by parent label; a parent holding the
// active page starts open.
const expanded = reactive<Record<string, boolean>>({})

function isExpanded(menu: (typeof menus.value)[number]) {
    return expanded[menu.label] ?? isParentActive(menu.children)
}

function toggle(menu: (typeof menus.value)[number]) {
    expanded[menu.label] = !isExpanded(menu)
}

// Badge counts are rendered as-is up to 99; beyond that the exact number stops
// mattering and would stretch the pill out of the row.
function badgeLabel(count: number) {
    return count > 99 ? '99+' : String(count)
}
</script>

<template>
    <aside
        class="fixed left-0 top-0 z-50 flex h-screen w-[var(--sidebar-width)] transform flex-col border-r border-border bg-white transition-transform duration-200 ease-in-out lg:translate-x-0"
        :class="open ? 'translate-x-0' : '-translate-x-full'"
    >
        <!-- Brand -->
        <div
            class="flex h-[var(--topbar-height)] shrink-0 items-center gap-3 border-b border-border px-6"
        >
            <div
                class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-primary text-lg font-bold text-white"
            >
                K
            </div>

            <span class="truncate font-bold text-primary">
                {{ t.app.name }}
            </span>

            <!-- Mobile close button -->
            <button
                class="ml-auto text-slate-400 transition-colors hover:text-primary lg:hidden"
                :aria-label="t.topbar.closeMenu"
                @click="$emit('close')"
            >
                <i class="fa-solid fa-xmark text-lg" />
            </button>
        </div>

        <!-- Menu -->
        <nav class="flex-1 overflow-y-auto py-4">
            <div
                v-for="(items, section) in groupedMenus"
                :key="section"
                class="mb-6"
            >
                <div
                    class="px-6 pb-2 text-xs font-semibold uppercase tracking-wider text-slate-300"
                >
                    {{ section }}
                </div>

                <template v-for="menu in items" :key="menu.label">
                    <!-- Collapsible parent (has children) -->
                    <template v-if="menu.children">
                        <button
                            type="button"
                            class="flex w-full items-center gap-3 border-l-4 border-transparent px-6 py-3 text-left text-sm transition-all"
                            :class="
                                isParentActive(menu.children)
                                    ? 'border-primary bg-red-50 font-bold text-primary'
                                    : 'text-text hover:bg-red-50 hover:text-primary'
                            "
                            @click="toggle(menu)"
                        >
                            <i :class="menu.icon" class="w-5 text-center" />
                            <span class="min-w-0 flex-1 text-left">{{ menu.label }}</span>
                            <i
                                class="fa-solid fa-chevron-down ml-auto text-xs transition-transform"
                                :class="isExpanded(menu) ? 'rotate-180' : ''"
                            />
                        </button>

                        <div v-show="isExpanded(menu)" class="bg-slate-50/40">
                            <Link
                                v-for="child in menu.children"
                                :key="child.href"
                                :href="child.href"
                                class="flex items-center gap-3 border-l-4 border-transparent py-2.5 pl-14 pr-6 text-sm transition-all"
                                :class="
                                    isChildActive(child)
                                        ? 'border-primary bg-red-50 font-bold text-primary'
                                        : 'text-text hover:bg-red-50 hover:text-primary'
                                "
                            >
                                <span class="min-w-0 flex-1 text-left">{{ child.label }}</span>
                            </Link>
                        </div>
                    </template>

                    <!-- Plain link -->
                    <Link
                        v-else-if="menu.href"
                        :href="menu.href"
                        class="flex items-center gap-3 border-l-4 border-transparent px-6 py-3 text-sm transition-all"
                        :class="
                            isActive(menu.href)
                                ? 'border-primary bg-red-50 font-bold text-primary'
                                : 'text-text hover:bg-red-50 hover:text-primary'
                        "
                    >
                        <i :class="menu.icon" class="w-5 text-center" />
                        <span class="min-w-0 flex-1 text-left">{{ menu.label }}</span>
                        <span
                            v-if="menu.badge"
                            class="ml-auto inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-primary px-1.5 py-0.5 text-[0.6875rem] font-bold leading-none text-white"
                            :aria-label="`${menu.badge} ${menu.label}`"
                        >
                            {{ badgeLabel(menu.badge) }}
                        </span>
                    </Link>
                </template>
            </div>
        </nav>

        <!-- Footer -->
        <div class="mt-auto">
            <button
                type="button"
                class="flex w-full items-center gap-3 border-t border-l-4 border-transparent px-6 py-3 text-sm text-text transition-all hover:bg-red-50 hover:font-bold hover:text-primary"
                @click="router.post(route('logout'))"
            >
                <i class="fa-solid fa-arrow-right-from-bracket w-5 text-center" />
                <span>{{ t.nav.logout }}</span>
            </button>

            <div class="border-t border-border px-6 py-4">
                <div class="text-xs text-slate-400">
                    {{ t.app.name }}
                </div>
                <div class="mt-1 text-xs text-slate-400">
                    {{ t.app.version }}
                </div>
            </div>
        </div>
    </aside>
</template>
