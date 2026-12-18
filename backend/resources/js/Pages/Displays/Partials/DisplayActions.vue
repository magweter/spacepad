<script setup>
// The actions every display row shows inline: Details and Customize (profile, look and behaviour,
// the Pro configure page; on a free workspace it explains Pro). Edit details (names, location,
// calendar) is changed less often and sits in the "more" menu passed in the slot, and in the
// Details panel. Keeping the two apart on the row is what stops them reading as the same thing.
import { Link } from '@inertiajs/vue3';
import { openUpgrade } from '../../../Components/Upgrade/upgrade';
import Icon from '../../../Components/Icon.vue';

const props = defineProps({
    configureUrl: { type: String, required: true },
    hasPro: Boolean,
    // On the overview Details is a link to the Displays page; there it opens the side panel.
    detailsHref: { type: String, default: null },
});
const emit = defineEmits(['details']);
// Details only looks; Customize (violet) changes the display.
const button = 'sp-btn sp-btn-secondary sp-btn-sm';
const customize = 'sp-btn sp-btn-violet sp-btn-sm';
</script>

<template>
    <span class="flex items-center justify-end gap-1.5" @click.stop>
        <Link v-if="detailsHref" :href="detailsHref" :class="button"><Icon name="eye" :size="14" />Details</Link>
        <button v-else type="button" :class="button" @click="emit('details')"><Icon name="eye" :size="14" />Details</button>
        <Link v-if="hasPro" :href="props.configureUrl" :class="customize"><Icon name="settings" :size="14" />Customize</Link>
        <button v-else type="button" :class="customize" @click="openUpgrade('configure')"><Icon name="settings" :size="14" />Customize</button>
        <slot />
    </span>
</template>
