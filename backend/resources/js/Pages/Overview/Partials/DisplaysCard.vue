<script setup>
// The overview's Displays card (design 01d): the displays that need a look first, kept quiet. A
// click on a row opens the same details window as on the Displays page, here on the overview; Edit,
// Customize and the rest sit in the row's menu. Sorting, filters and the inline buttons are on the
// Displays page.
import { computed } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import DisplayGlyph from '../../../Components/DisplayGlyph.vue';
import StatusDot from '../../../DesignSystem/StatusDot.vue';
import DevicesCell from '../../Displays/Partials/DevicesCell.vue';
import { sortDisplays } from '../../Displays/Partials/displaySort';
import { displayState } from '../../Displays/Partials/displayState';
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
// The empty card is the first thing a new workspace sees, so it shows what a display is and the way there.
const steps = ['Connect your calendar', 'Pick the room', 'Pair a tablet'];
// What needs a look comes first; the rest by name.
const rows = computed(() => sortDisplays(props.rooms, 'attention').slice(0, SHOWN).map((r) => {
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
// The Profile column only when a display uses a profile; otherwise it would be dashes all the way.
const withProfile = computed(() => props.rooms.some((r) => r.profile));
const columns = computed(() => (withProfile.value ? 'grid-cols-[2fr_1.3fr_1.4fr_1fr_40px]' : 'grid-cols-[2fr_1.4fr_1.5fr_40px]'));
</script>

<template>
    <section aria-label="Displays" class="sp-card gap-0 overflow-hidden">
        <div class="flex flex-wrap items-center gap-3 px-5 pt-4 pb-3">
            <h2 class="font-display text-lg font-bold tracking-tight text-navy">Displays</h2>
            <InfoTip :text="about" label="About displays" class="-ml-1.5" />
            <span class="flex-1"></span>
            <template v-if="rooms.length">
                <button v-if="mustUpgrade" type="button" class="sp-btn sp-btn-secondary sp-btn-sm" @click="openUpgrade('displays')"><Icon name="plus" :size="14" :stroke="2.5" />New display</button>
                <Link v-else :href="newUrl" class="sp-btn sp-btn-secondary sp-btn-sm"><Icon name="plus" :size="14" :stroke="2.5" />New display</Link>
            </template>
        </div>
        <!-- No displays yet: a new workspace lands here first, so say what a display is and the three steps to one. -->
        <div v-if="!rooms.length" class="flex flex-col items-center gap-4 border-t border-line-soft px-5 py-8 text-center">
            <span class="flex h-12 w-12 items-center justify-center rounded-[10px] bg-navy-50 text-navy" aria-hidden="true"><Icon name="displays" :size="24" /></span>
            <div class="flex flex-col items-center gap-1.5">
                <h3 class="font-display text-xl font-bold tracking-tight text-navy">Put your first room on a tablet</h3>
                <p class="max-w-[460px] text-[13px] text-muted">{{ about }} Any tablet you already own will do.</p>
            </div>
            <ol class="flex flex-wrap justify-center gap-2">
                <li v-for="(step, i) in steps" :key="step" class="inline-flex items-center gap-2 rounded-lg border border-line bg-surface px-2.5 py-1.5 text-xs font-semibold text-ink-2">
                    <span class="flex h-5 w-5 items-center justify-center rounded-full bg-amber text-[11px] font-bold text-navy">{{ i + 1 }}</span>{{ step }}
                </li>
            </ol>
            <button v-if="mustUpgrade" type="button" class="sp-btn sp-btn-primary sp-btn-md whitespace-nowrap" @click="openUpgrade('displays')"><Icon name="plus" :size="16" :stroke="2.5" />Set up your first display</button>
            <Link v-else :href="newUrl" class="sp-btn sp-btn-primary sp-btn-md whitespace-nowrap"><Icon name="plus" :size="16" :stroke="2.5" />Set up your first display</Link>
        </div>
        <div v-else class="overflow-x-auto">
            <div class="min-w-[560px]">
                <div class="grid items-center gap-3 border-y border-line-soft px-5 py-2.5 text-[11px] font-semibold tracking-[0.04em] text-muted uppercase" :class="columns">
                    <span>Display</span><span>Room</span><span>Devices</span><span v-if="withProfile">Profile</span><span><span class="sr-only">Actions</span></span>
                </div>
                <div v-for="d in rows" :key="d.id" class="grid cursor-pointer items-center gap-3 border-b border-line-soft px-5 last:border-b-0 hover:bg-surface-raised" :class="columns"
                     @click="emit('details', d)">
                    <button type="button" class="flex h-14 min-w-0 cursor-pointer items-center gap-3 text-left text-ink" @click.stop="emit('details', d)">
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
                    <span v-if="withProfile" class="min-w-0">
                        <span v-if="d.profile" class="sp-chip sp-chip-neutral max-w-full truncate">{{ d.profile }}</span>
                        <span v-else class="text-[13px] text-muted">-</span>
                    </span>
                    <span class="cursor-default" @click.stop>
                        <RowMenu :display="d" :has-pro="hasPro" no-diagnose with-edit @edit="emit('edit', d.edit)"
                                 @toggle="actions.toggle(d)" @make-active="actions.makeActive(d)" @remove="actions.remove(d)" />
                    </span>
                </div>
            </div>
        </div>
        <Link v-if="more > 0" :href="allUrl" class="inline-flex items-center gap-1 border-t border-line-soft px-5 py-2.5 text-xs font-semibold text-navy hover:underline">Show all {{ rooms.length }} displays<Icon name="arrowRight" :size="12" /></Link>
    </section>
</template>
