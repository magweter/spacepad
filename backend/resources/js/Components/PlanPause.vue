<script setup>
// Displays the free plan paused: a popup once after every sign-in, so nobody misses why their rooms
// went dark. The overview lists them under Needs attention too. Upgrading brings them back.
import { computed, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import Button from '../DesignSystem/Button.vue';
import Modal from '../DesignSystem/Modal.vue';
import Icon from './Icon.vue';
import { openUpgrade } from './Upgrade/upgrade';

const page = usePage();
const pause = computed(() => page.props.planPause ?? null);

const title = computed(() => (pause.value?.count === 1 ? '1 display is paused' : `${pause.value?.count} displays are paused`));
const keeps = computed(() => (pause.value?.limit > 1 ? `keeps ${pause.value.limit} displays on` : 'keeps your first display on'));
const reason = computed(() => {
    if (pause.value?.limit > 1) return `Your plan ${keeps.value} and pauses the others.`;
    return pause.value?.proEnded
        ? `Pro ended for this workspace. The free plan ${keeps.value} and pauses the others.`
        : `This workspace is on the free plan, which ${keeps.value} and pauses the others.`;
});
const more = computed(() => (pause.value ? pause.value.count - pause.value.names.length : 0));

// Seen once per sign-in (the session), per workspace.
const key = computed(() => pause.value && `plan-pause:${pause.value.workspace}:${pause.value.session}`);
const seen = (k) => { try { return localStorage.getItem(k) === '1'; } catch { return false; } };
const open = ref(false);
watch(key, (k) => { open.value = !!k && !seen(k); }, { immediate: true });
function close() {
    open.value = false;
    try { localStorage.setItem(key.value, '1'); } catch { /* private mode: it shows again next page */ }
}
// The overview and the Displays page already list the displays: there it only closes. Elsewhere
// it goes to the Displays page, closed for good, so it does not open again on arrival.
const listsDisplays = computed(() => ['Overview/Index', 'Displays/Index'].includes(page.component));
function seeDisplays() {
    close();
    if (!listsDisplays.value) router.visit(pause.value.displaysUrl);
}
function upgrade() {
    close();
    openUpgrade('displays');
}
</script>

<template>
    <template v-if="pause">
        <Modal :open="open" :title="title" width="520px" @close="close">
            <p class="text-[14px] leading-relaxed text-ink-2">{{ reason }} The tablets of the paused displays show that the display is paused instead of the room.</p>
            <ul class="flex flex-col gap-1.5 rounded-[10px] border border-line p-3 text-[13px]">
                <li v-for="name in pause.names" :key="name" class="flex items-center gap-2">
                    <span class="h-2 w-2 flex-none rounded-full bg-offline"></span><span class="truncate font-semibold">{{ name }}</span><span class="ml-auto text-xs text-muted">Paused</span>
                </li>
                <li v-if="more > 0" class="text-xs text-muted">and {{ more }} more</li>
            </ul>
            <p class="text-[13px] text-muted">Upgrade to Pro and they come back by themselves. To keep the free plan, pick which display stays on with Make active on the Displays page.</p>
            <template #footer>
                <Button variant="ghost" @click="seeDisplays">See displays</Button>
                <Button @click="upgrade"><template #icon><Icon name="sparkles" :size="15" /></template>Upgrade to Pro</Button>
            </template>
        </Modal>
    </template>
</template>
