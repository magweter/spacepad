<script setup>
// An info icon that explains something on hover or focus. The text is placed on the page body,
// so a card with overflow hidden or a scrolling table does not cut it off.
import { ref } from 'vue';
import Icon from './Icon.vue';

defineProps({ text: { type: String, required: true }, label: { type: String, default: 'More information' } });

const trigger = ref(null);
const position = ref(null);
function show() {
    const r = trigger.value.getBoundingClientRect();
    const width = 288;
    position.value = { left: `${Math.max(8, Math.min(r.left, window.innerWidth - width - 8))}px`, top: `${r.bottom + 6}px`, width: `${width}px` };
}
const hide = () => { position.value = null; };
</script>

<template>
    <span class="inline-flex">
    <button ref="trigger" type="button" :aria-label="label" :aria-description="text" class="inline-flex cursor-help text-muted hover:text-navy focus-visible:text-navy"
            @mouseenter="show" @mouseleave="hide" @focus="show" @blur="hide" @click.stop>
        <Icon name="info" :size="15" />
    </button>
    <Teleport to="body">
        <span v-if="position" role="tooltip" :style="position" class="pointer-events-none fixed z-50 rounded-lg bg-navy p-3 text-xs leading-relaxed text-white shadow-lg">{{ text }}</span>
    </Teleport>
    </span>
</template>
