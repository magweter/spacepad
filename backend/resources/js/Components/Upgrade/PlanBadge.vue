<script setup>
// The workspace's plan as a label: Pro in blue, Enterprise in amber, Non-profit in green. A free
// workspace gets nothing, so the label only ever says something worth showing.
import { computed } from 'vue';
import Chip from '../../DesignSystem/Chip.vue';
import Icon from '../Icon.vue';

const props = defineProps({
    tier: { type: String, default: 'free' }, // free | pro | enterprise | nonprofit
    // Beside the logo: as tall as the wordmark, a little tighter.
    compact: { type: Boolean, default: false },
});

const badge = computed(() => ({
    pro: { tone: 'info', label: 'Pro' },
    enterprise: { tone: 'amber', label: 'Enterprise' },
    nonprofit: { tone: 'available', label: 'Non-profit' },
}[props.tier] ?? null));
</script>

<template>
    <Chip v-if="badge" :tone="badge.tone" :class="compact ? 'h-6 !gap-1 !px-1.5 !py-0' : ''"><Icon name="sparkles" :size="compact ? 11 : 12" :stroke="2.25" />{{ badge.label }}</Chip>
</template>
