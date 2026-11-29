<script setup>
// The Devices column of a display row: whether its tablets are online (a display is online when
// any of them is), how many there are with an info icon that lists them (name, online or offline,
// last seen, app version), and when it last synced or was last seen. The room's own state is in the Room column.
// The list is placed on the page body, so the table's scroll container does not cut it off.
import { computed, ref } from 'vue';
import Icon from '../../../Components/Icon.vue';
import StatusDot from '../../../DesignSystem/StatusDot.vue';
import { deviceState } from './displayState';

const props = defineProps({ devices: { type: Array, default: () => [] }, lastSync: { type: String, default: null } });

const state = computed(() => deviceState({ devices: props.devices, lastSync: props.lastSync }));
const label = computed(() => `${props.devices.length} ${props.devices.length === 1 ? 'tablet' : 'tablets'}`);
const text = { available: 'text-available-text', offline: 'text-ink-3', none: 'text-muted' };

const trigger = ref(null);
const position = ref(null);
function show() {
    const r = trigger.value.getBoundingClientRect();
    position.value = { left: `${r.left}px`, top: `${r.bottom + 6}px` };
}
const hide = () => { position.value = null; };
</script>

<template>
    <span class="flex min-w-0 flex-col">
        <span class="flex items-center gap-1.5 text-xs font-semibold" :class="text[state.tone]">
            <StatusDot v-if="state.tone !== 'none'" :status="state.tone" />
            <span class="truncate">{{ state.label }}</span>
            <button v-if="devices.length" ref="trigger" type="button" :aria-label="`Show the ${label}`" class="inline-flex cursor-help text-muted hover:text-navy"
                    @mouseenter="show" @mouseleave="hide" @focus="show" @blur="hide" @click.stop>
                <Icon name="info" :size="14" />
            </button>
        </span>
        <span v-if="state.detail" class="truncate text-xs text-muted">{{ state.detail }}</span>
        <Teleport to="body">
            <span v-if="position" role="tooltip" :style="position"
                  class="pointer-events-none fixed z-50 flex w-64 flex-col gap-2 rounded-lg bg-navy p-3 text-xs text-white shadow-lg">
                <span v-for="(d, i) in devices" :key="i" class="flex items-start gap-2">
                    <StatusDot :status="d.online ? 'available' : 'offline'" class="mt-1" />
                    <span class="flex min-w-0 flex-col">
                        <span class="truncate font-semibold">{{ d.name || 'Tablet' }}</span>
                        <span class="text-on-navy-muted">{{ d.online ? 'Online' : 'Offline' }}{{ d.lastSeen ? `, seen ${d.lastSeen}` : '' }}</span>
                        <span v-if="d.appVersion" class="text-on-navy-muted">App {{ d.appVersion }}{{ d.updateAvailable ? ', update available' : '' }}</span>
                    </span>
                </span>
            </span>
        </Teleport>
    </span>
</template>
