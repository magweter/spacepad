<script setup>
// The actions every display row shows inline: Details, Edit (names and location, in a window, for
// everyone) and Customize (look and behaviour, the Pro configure page; on a free workspace it
// explains Pro). Anything else lives in the "more" menu passed in the slot.
import { Link } from '@inertiajs/vue3';
import { openUpgrade } from '../../../Components/Upgrade/upgrade';
import Icon from '../../../Components/Icon.vue';

const props = defineProps({
    configureUrl: { type: String, required: true },
    hasPro: Boolean,
    // On the overview Details is a link to the Displays page; there it opens the side panel.
    detailsHref: { type: String, default: null },
});
const emit = defineEmits(['details', 'edit']);
// Details only looks; Edit (blue) and Customize (violet) change the display, each in its own colour.
const button = 'sp-btn sp-btn-secondary sp-btn-sm';
const edit = 'sp-btn sp-btn-info sp-btn-sm';
const customize = 'sp-btn sp-btn-violet sp-btn-sm';
</script>

<template>
    <span class="flex items-center justify-end gap-1.5" @click.stop>
        <Link v-if="detailsHref" :href="detailsHref" :class="button"><Icon name="eye" :size="14" />Details</Link>
        <button v-else type="button" :class="button" @click="emit('details')"><Icon name="eye" :size="14" />Details</button>
        <button type="button" :class="edit" @click="emit('edit')"><Icon name="pencil" :size="14" />Edit</button>
        <Link v-if="hasPro" :href="`${props.configureUrl}#display`" :class="customize"><Icon name="settings" :size="14" />Customize</Link>
        <button v-else type="button" :class="customize" @click="openUpgrade('configure')"><Icon name="settings" :size="14" />Customize</button>
        <slot />
    </span>
</template>
