<script setup>
// The overview's Displays card (design 01d): the first displays as on the Displays page, with the
// same inline actions. Details opens the same window as on the Displays page, here on the overview.
import { computed } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import DisplayGlyph from '../../../Components/DisplayGlyph.vue';
import StatusDot from '../../../DesignSystem/StatusDot.vue';
import DevicesCell from '../../Displays/Partials/DevicesCell.vue';
import { SORT_OPTIONS, SORT_VALUES, sortDisplays } from '../../Displays/Partials/displaySort';
import { displayState } from '../../Displays/Partials/displayState';
import { useRememberedRef } from '../../../Composables/useRememberedRef';
import DisplayActions from '../../Displays/Partials/DisplayActions.vue';
import RowMenu from '../../Displays/Partials/RowMenu.vue';
import Icon from '../../../Components/Icon.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import { openUpgrade } from '../../../Components/Upgrade/upgrade';

const props = defineProps({
    rooms: { type: Array, required: true }, // from useRoomDay, so each carries its state
    hasPro: Boolean,
    allUrl: { type: String, required: true },
    newUrl: { type: String, required: true },
    mustUpgrade: Boolean,
});
// Details open in a window on the overview itself; the page holds it.
const emit = defineEmits(['details', 'edit']);

const SHOWN = 5;
const about = 'Displays are the tablets at your room doors, each showing one room, which you can manage and customize here.';
// The order is remembered in this browser, apart from the Displays page's own choice.
const sort = useRememberedRef('overview.displays.sort', 'name', SORT_VALUES);
const rows = computed(() => sortDisplays(props.rooms, sort.value).slice(0, SHOWN).map((r) => {
    const view = displayState(r);
    return { ...r, view, tone: view.tone, text: view.text };
}));
const more = computed(() => props.rooms.length - SHOWN);

const visit = { preserveScroll: true };
const actions = {
    toggle: (d) => router.patch(d.urls.status, { status: d.status === 'active' ? 'deactivated' : 'active' }, visit),
    makeActive: (d) => router.post(d.urls.makeActive, {}, visit),
    remove: (d) => {
        if (!confirm(`Delete the display ${d.name}? The tablet stops showing this room.`)) return;
        router.delete(d.urls.delete, visit);
    },
};
// No calendar column here: the card sits beside the quick actions; Details and the Displays page show it.
const columns = 'grid-cols-[2fr_1.2fr_1.3fr_1fr_300px]';
</script>

<template>
    <section aria-label="Displays" class="sp-card gap-0 overflow-hidden">
        <div class="flex flex-wrap items-center gap-3 px-5 pt-4 pb-3">
            <h2 class="font-display text-lg font-bold tracking-tight text-navy">Displays</h2>
            <InfoTip :text="about" label="About displays" class="-ml-1.5" />
            <span class="flex-1"></span>
            <label v-if="rooms.length > 1" class="inline-flex items-center gap-1.5 text-xs font-medium text-ink-3">
                <span class="sr-only sm:not-sr-only">Sort</span>
                <select v-model="sort" aria-label="Sort displays" class="h-[30px] rounded-md border border-line bg-surface px-2 text-xs font-medium text-ink">
                    <option v-for="o in SORT_OPTIONS" :key="o.value" :value="o.value">{{ o.label }}</option>
                </select>
            </label>
            <Link :href="allUrl" class="sp-btn sp-btn-secondary sp-btn-sm">Show all<Icon name="arrowRight" :size="14" /></Link>
            <button v-if="mustUpgrade" type="button" class="sp-btn sp-btn-secondary sp-btn-sm" @click="openUpgrade('displays')"><Icon name="plus" :size="14" :stroke="2.5" />New display</button>
            <Link v-else :href="newUrl" class="sp-btn sp-btn-secondary sp-btn-sm"><Icon name="plus" :size="14" :stroke="2.5" />New display</Link>
        </div>
        <!-- No displays yet: the same centred line as an empty Boards or Profiles card. -->
        <div v-if="!rooms.length" class="border-t border-line-soft">
            <p class="mx-auto max-w-[360px] px-5 py-8 text-center text-[13px] text-muted">{{ about }}</p>
        </div>
        <div v-else class="overflow-x-auto">
            <div class="min-w-[820px]">
                <div class="grid items-center gap-3 border-y border-line-soft px-5 py-2.5 text-[11px] font-semibold tracking-[0.04em] text-muted uppercase" :class="columns">
                    <span>Display</span><span>Room</span><span>Devices</span><span>Profile</span><span><span class="sr-only">Actions</span></span>
                </div>
                <div v-for="d in rows" :key="d.id" class="grid items-center gap-3 border-b border-line-soft px-5 last:border-b-0 hover:bg-surface-raised" :class="columns">
                    <button type="button" class="flex h-14 min-w-0 items-center gap-3 text-left text-ink" @click="emit('details', d)">
                        <DisplayGlyph :tone="d.tone" />
                        <span class="flex min-w-0 flex-col">
                            <span class="truncate font-semibold">{{ d.edit.name || d.name }}</span>
                            <span v-if="d.edit.displayName || d.location" class="flex min-w-0 text-xs text-muted" title="Shown on the tablet">
                                <span class="truncate">{{ [d.edit.displayName, d.location].filter(Boolean).join(', ') }}</span>
                            </span>
                        </span>
                    </button>
                    <span class="flex min-w-0 flex-col">
                        <span class="inline-flex min-w-0 items-center gap-1.5 text-xs font-semibold" :class="d.text"><StatusDot :status="d.tone" /><span class="truncate">{{ d.view.label }}</span></span>
                        <span v-if="d.view.detail" class="truncate text-xs text-muted">{{ d.view.detail }}</span>
                    </span>
                    <DevicesCell :devices="d.devices" :last-sync="d.lastSync" />
                    <span class="min-w-0">
                        <span v-if="d.profile" class="sp-chip sp-chip-neutral max-w-full truncate">{{ d.profile }}</span>
                        <span v-else class="text-[13px] text-muted">-</span>
                    </span>
                    <DisplayActions :configure-url="d.urls.configure" :has-pro="hasPro" @details="emit('details', d)" @edit="emit('edit', d.edit)">
                        <RowMenu :display="d" :has-pro="hasPro" no-diagnose @toggle="actions.toggle(d)" @make-active="actions.makeActive(d)" @remove="actions.remove(d)" />
                    </DisplayActions>
                </div>
            </div>
        </div>
        <Link v-if="more > 0" :href="allUrl" class="border-t border-line-soft px-5 py-2.5 text-xs text-muted hover:text-navy">{{ more }} more {{ more === 1 ? 'display' : 'displays' }}</Link>
    </section>
</template>
