<script setup>
// The upgrade banner on a free workspace (design 01d), with the copy of the old dashboard. "Try 14
// days for free" starts the trial checkout straight away for someone who can pay; otherwise (no
// trial left, self-hosted, not an owner or admin) it opens the upgrade dialog, which covers those.
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { openUpgrade } from '../../../Components/Upgrade/upgrade';
import Icon from '../../../Components/Icon.vue';

const page = usePage();
const upgrade = computed(() => page.props.upgrade);
const checkout = computed(() => upgrade.value?.trial && upgrade.value?.canManage && !upgrade.value?.selfHosted);
// Only promise the trial where there is one: a workspace that had a subscription before has none.
const label = computed(() => (upgrade.value?.trial || upgrade.value?.selfHosted ? 'Try 14 days for free' : 'Upgrade to Pro'));
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';
</script>

<template>
    <section aria-label="Upgrade to Pro" class="flex flex-wrap items-center gap-5 rounded-xl border border-amber-300 bg-amber-50 px-7 py-6 text-navy">
        <span class="inline-flex h-10 w-10 flex-none items-center justify-center rounded-[10px] bg-amber"><Icon name="sparkles" :size="18" /></span>
        <span class="flex min-w-0 flex-[1_1_320px] flex-col">
            <span class="text-[15px] font-semibold">Unlock all features</span>
            <span class="text-[13px] text-ink-3">Upgrade to Pro to unlock all features, including multiple displays, creating boards, book on-display, personalize displays, enable check-in and more!</span>
        </span>
        <form v-if="checkout" method="POST" :action="upgrade.urls.checkout">
            <input type="hidden" name="_token" :value="csrf()">
            <button type="submit" class="sp-btn sp-btn-primary sp-btn-md">Try 14 days for free</button>
        </form>
        <button v-else type="button" class="sp-btn sp-btn-primary sp-btn-md" @click="openUpgrade('displays')">{{ label }}</button>
        <button type="button" class="sp-btn sp-btn-secondary sp-btn-md border-amber-300" @click="openUpgrade('displays')">See all Pro features</button>
    </section>
</template>
