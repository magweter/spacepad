<script setup>
import { computed } from 'vue';
import { router } from '@inertiajs/vue3';
import Icon from '../../../Components/Icon.vue';
import ProBadge from '../../../Components/Upgrade/ProBadge.vue';
import { openUpgrade } from '../../../Components/Upgrade/upgrade';

const props = defineProps({ checklist: Object, skippedSteps: { type: Array, default: () => [] }, hasPro: Boolean, urls: Object });

// A step is done when the workspace did it, or when someone ticked it off by hand because it is
// not needed. Only a hand-ticked step can be unticked.
const items = computed(() => [
    { key: 'display', label: 'Create your first display', href: props.urls.newDisplay },
    { key: 'tablet', label: 'Pair a tablet', href: props.urls.pairing },
    // No Team link for a member, who cannot invite anyone.
    props.urls.team && { key: 'teammate', label: 'Invite a teammate', href: props.urls.team, pro: !props.hasPro, feature: 'team' },
    { key: 'board', label: 'Create an overview board', href: props.urls.boardsCreate, pro: !props.hasPro, feature: 'boards' },
].filter(Boolean).map((item) => {
    const achieved = Boolean(props.checklist[item.key]);
    return { ...item, achieved, skipped: !achieved && props.skippedSteps.includes(item.key), done: achieved || props.skippedSteps.includes(item.key) };
}));
const done = computed(() => items.value.filter((i) => i.done).length);

function toggle(item) {
    router.post(props.urls.toggleSetupStep.replace('__step__', item.key), {}, { preserveScroll: true, preserveState: true });
}
</script>

<template>
    <div v-if="done < items.length" class="sp-card flex flex-col gap-3 px-5 py-[18px]">
        <div class="flex items-center justify-between">
            <h2 class="font-display text-base font-bold tracking-tight">Finish setup</h2>
            <span class="text-xs text-muted">{{ done }} of {{ items.length }}</span>
        </div>
        <div class="h-1.5 overflow-hidden rounded-full bg-line"><div class="h-full bg-amber" :style="{ width: `${(done / items.length) * 100}%` }"></div></div>
        <ul class="flex flex-col gap-2 text-[13px]">
            <li v-for="item in items" :key="item.key" class="flex items-center gap-2.5" :class="item.done ? 'text-muted' : ''">
                <span v-if="item.achieved" class="flex h-[18px] w-[18px] flex-none items-center justify-center rounded-full bg-available-bg text-available-text"><Icon name="check" :size="11" :stroke="3" /></span>
                <button v-else-if="item.skipped" type="button" class="flex h-[18px] w-[18px] flex-none items-center justify-center rounded-full bg-available-bg text-available-text hover:opacity-75" :aria-label="`Mark '${item.label}' as not done`" :title="'Mark as not done'" @click="toggle(item)"><Icon name="check" :size="11" :stroke="3" /></button>
                <button v-else type="button" class="h-[18px] w-[18px] flex-none rounded-full border-2 border-offline-border hover:border-navy" :aria-label="`Mark '${item.label}' as done`" :title="'Mark as done'" @click="toggle(item)"></button>
                <span v-if="item.done" class="text-left line-through">{{ item.label }}</span>
                <button v-else-if="item.pro" type="button" class="text-left font-medium text-navy hover:underline" @click="openUpgrade(item.feature)">{{ item.label }}</button>
                <a v-else :href="item.href" class="text-left font-medium text-navy hover:underline">{{ item.label }}</a>
                <ProBadge v-if="item.pro && !item.done" :feature="item.feature" class="flex-none" />
            </li>
        </ul>
    </div>
</template>
