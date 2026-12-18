<script setup>
// The display details window outside the Displays page (the overview): it loads the display's row,
// works out its status the same way the Displays page does, and opens the same window, so seeing
// a display's details never takes you to another page.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { useRoomDay } from '../../../Composables/useRoomDay';
import { requestJson } from '../../../Composables/http';
import { toastError } from '../../../Components/Toasts/toasts';
import { displayState } from './displayState';
import DisplayPanel from './DisplayPanel.vue';
import DiagnosticsModal from './DiagnosticsModal.vue';

const props = defineProps({ url: { type: String, default: null }, hasPro: Boolean });
const emit = defineEmits(['close', 'changed', 'edit']);

const data = ref(null);
const now = ref(new Date());
const source = computed(() => (data.value ? [data.value.display] : []));
const { list } = useRoomDay(source, now);
const display = computed(() => (list.value[0] ? { ...list.value[0], view: displayState(list.value[0]) } : null));

let ticket = 0;
async function load() {
    const mine = ++ticket;
    try {
        const loaded = await requestJson('GET', props.url);
        if (mine === ticket) data.value = loaded;
    } catch {
        if (mine === ticket) { toastError('The display could not be loaded.'); emit('close'); }
    }
}
// Opened for a display, or closed: url is set or cleared by the page.
watch(() => props.url, (url) => { data.value = null; if (url) load(); }, { immediate: true });

const busy = ref(false);
const diagnosing = ref(null);
const visit = {
    preserveScroll: true,
    onStart: () => { busy.value = true; },
    onFinish: () => { busy.value = false; },
    onSuccess: () => { emit('changed'); load(); },
};
const actions = {
    toggle: (d) => router.patch(d.urls.status, { status: d.status === 'active' ? 'deactivated' : 'active' }, visit),
    makeActive: (d) => router.post(d.urls.makeActive, {}, visit),
    remove: (d) => {
        if (!confirm(`Delete the display ${d.name}? The tablet stops showing this room.`)) return;
        router.delete(d.urls.delete, { ...visit, onSuccess: () => { emit('changed'); emit('close'); } });
    },
};

const onKey = (e) => { if (e.key === 'Escape' && props.url && !diagnosing.value) emit('close'); };
onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
    <DisplayPanel :display="url ? display : null" :has-pro="hasPro" :connect-code="data?.connectCode" :urls="data?.urls ?? {}" :busy="busy"
                  @close="emit('close')" @edit="emit('edit', display.edit)" @toggle="actions.toggle(display)" @make-active="actions.makeActive(display)"
                  @diagnose="diagnosing = display" @remove="actions.remove(display)" />
    <DiagnosticsModal :display="diagnosing" @close="diagnosing = null" />
</template>
