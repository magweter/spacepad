<script setup>
// The moment after a checkout: confetti and a dialog that says Pro is on and what it unlocks.
// Lemon Squeezy sends people back before its webhook has created the subscription, so while the
// workspace has no Pro yet the dialog says it is being activated and reloads the shell until it is.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import confetti from 'canvas-confetti';
import Modal from '../../DesignSystem/Modal.vue';
import Button from '../../DesignSystem/Button.vue';
import Icon from '../Icon.vue';
import PlanBadge from './PlanBadge.vue';

const props = defineProps({ shell: { type: Object, required: true } });

const page = usePage();
const open = ref(false);
const hasPro = computed(() => props.shell.tier !== 'free');
const displaysUrl = computed(() => props.shell.nav.find((n) => n.key === 'displays')?.href);

const unlocked = [
    { icon: 'displays', text: 'A display for every room' },
    { icon: 'sparkles', text: 'Your own background, logo and texts' },
    { icon: 'boards', text: 'Boards for the lobby and the hallway' },
    { icon: 'team', text: 'Your whole team, at no cost per person' },
];

function celebrate() {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    // Brand colours, read from the design tokens: amber, navy, info blue and white.
    const css = getComputedStyle(document.documentElement);
    const colors = ['--brand-amber', '--brand-navy', '--info', '--surface'].map((t) => css.getPropertyValue(t).trim()).filter(Boolean);
    const fire = (x, angle) => confetti({ particleCount: 70, angle, spread: 60, startVelocity: 55, origin: { x, y: 0.7 }, colors, zIndex: 60, disableForReducedMotion: true });
    fire(0.1, 60);
    fire(0.9, 120);
    setTimeout(() => confetti({ particleCount: 90, spread: 100, startVelocity: 35, origin: { x: 0.5, y: 0.3 }, colors, zIndex: 60, disableForReducedMotion: true }), 300);
}

// Waiting for the webhook: reload only the shell every two seconds, for at most a minute.
let timer = null;
let tries = 0;
const slow = ref(false);
function waitForPro() {
    if (hasPro.value) return;
    if (tries >= 30) { slow.value = true; return; }
    timer = setTimeout(() => {
        tries++;
        router.reload({ only: ['shell', 'upgrade', 'hasPro'], onFinish: waitForPro });
    }, 2000);
}
watch(hasPro, (on) => { if (on) clearTimeout(timer); });

onMounted(() => {
    if (!page.props.flash?.celebrate) return;
    open.value = true;
    celebrate();
    waitForPro();
});
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <Modal :open="open" title="Upgrade successful" width="480px" @close="open = false">
        <div class="flex flex-col items-center gap-3 pt-1 text-center">
            <span class="flex h-14 w-14 items-center justify-center rounded-full bg-info-bg text-info"><Icon name="sparkles" :size="28" /></span>
            <p class="font-display text-xl font-bold tracking-tight text-navy">Thanks, you're all set!</p>
            <p v-if="hasPro" class="flex flex-wrap items-center justify-center gap-1.5 text-muted">
                <span class="font-semibold text-ink">{{ shell.workspace }}</span> is now on <PlanBadge :tier="shell.tier" />
            </p>
            <p v-else-if="slow" class="text-muted" role="status">
                Your payment went through. Activating Pro takes a little longer than usual; it shows up here within a few minutes.
            </p>
            <p v-else class="flex items-center gap-2 text-muted" role="status">
                <Icon name="refresh" :size="14" class="animate-spin" />Activating Pro for {{ shell.workspace }}, this takes a few seconds.
            </p>
        </div>
        <ul class="grid gap-2 rounded-xl border border-line-soft bg-ground p-4 text-[13px] sm:grid-cols-2">
            <li v-for="item in unlocked" :key="item.text" class="flex items-start gap-2">
                <span class="mt-0.5 flex h-4 w-4 flex-none items-center justify-center rounded-full bg-info-bg text-info"><Icon name="check" :size="10" :stroke="3" /></span>{{ item.text }}
            </li>
        </ul>
        <template #footer>
            <Button variant="ghost" @click="open = false">Close</Button>
            <Button v-if="displaysUrl" :href="displaysUrl" @click="open = false">Add your displays</Button>
        </template>
    </Modal>
</template>
