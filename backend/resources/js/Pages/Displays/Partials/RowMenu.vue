<script setup>
// The "more" menu at the end of a display row: the actions that are not inline (Details, Edit and
// Customize are on the Displays page, see DisplayActions). On the overview, which keeps its rows
// quiet, `withEdit` puts Edit and Customize in this menu too. The menu is
// placed on the page body, so the table's scroll container does not cut it off; it opens upward
// when there is no room below.
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { openUpgrade } from '../../../Components/Upgrade/upgrade';

// noDiagnose: on the overview, where the troubleshooter is not available.
const props = defineProps({ display: { type: Object, required: true }, hasPro: Boolean, noDiagnose: Boolean, withEdit: Boolean });
const emit = defineEmits(['toggle', 'makeActive', 'diagnose', 'remove', 'edit']);

// Customize is the Pro configure page; on a free workspace it explains Pro instead.
function customize() {
    close();
    if (props.hasPro) router.visit(`${props.display.urls.configure}#display`);
    else openUpgrade('configure');
}

const open = ref(false);
const button = ref(null);
const menu = ref(null);
const position = ref({});

async function toggle() {
    open.value = !open.value;
    if (!open.value) return;
    await nextTick();
    const r = button.value.getBoundingClientRect();
    const height = menu.value?.offsetHeight ?? 0;
    const below = window.innerHeight - r.bottom > height + 12;
    position.value = {
        right: `${window.innerWidth - r.right}px`,
        ...(below ? { top: `${r.bottom + 4}px` } : { bottom: `${window.innerHeight - r.top + 4}px` }),
    };
}

const close = () => { open.value = false; };
const pick = (event) => { close(); emit(event); };
const outside = (e) => {
    if (open.value && !button.value?.contains(e.target) && !menu.value?.contains(e.target)) close();
};
onMounted(() => {
    document.addEventListener('click', outside);
    window.addEventListener('scroll', close, true);
    window.addEventListener('resize', close);
});
onBeforeUnmount(() => {
    document.removeEventListener('click', outside);
    window.removeEventListener('scroll', close, true);
    window.removeEventListener('resize', close);
});

const item = 'flex w-full items-center gap-2 px-3 py-2 text-left text-[13px] hover:bg-surface-raised';
</script>

<template>
    <span class="flex justify-end">
        <button ref="button" type="button" :aria-label="`More actions for ${display.name}`" :aria-expanded="open" @click="toggle"
                class="inline-flex h-[30px] w-[30px] items-center justify-center rounded-md text-muted hover:bg-line-soft hover:text-ink">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="2" /><circle cx="12" cy="12" r="2" /><circle cx="12" cy="19" r="2" /></svg>
        </button>
        <Teleport to="body">
            <span v-if="open" ref="menu" role="menu" :style="position"
                  class="fixed z-50 flex w-52 flex-col overflow-hidden rounded-[10px] border border-line bg-surface py-1 text-sm text-ink shadow-lg">
                <template v-if="withEdit">
                    <button type="button" role="menuitem" :class="item" @click="pick('edit')">Edit</button>
                    <button type="button" role="menuitem" :class="item" @click="customize">Customize</button>
                    <span class="my-1 h-px bg-line-soft" aria-hidden="true"></span>
                </template>
                <button v-if="display.status === 'requires_pro'" type="button" role="menuitem" :class="item" @click="pick('makeActive')">Make active</button>
                <button v-else type="button" role="menuitem" :class="item" @click="pick('toggle')">{{ display.status === 'active' ? 'Pause' : 'Resume' }}</button>
                <button v-if="hasPro && !noDiagnose" type="button" role="menuitem" :class="item" @click="pick('diagnose')">Troubleshoot sync</button>
                <button type="button" role="menuitem" :class="[item, 'text-reserved-text']" @click="pick('remove')">Delete</button>
            </span>
        </Teleport>
    </span>
</template>
