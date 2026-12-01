<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import StepHeading from '../../../Components/StepHeading.vue';
import Icon from '../../../Components/Icon.vue';
import Card from '../../../DesignSystem/Card.vue';
import StatusDot from '../../../DesignSystem/StatusDot.vue';
import NextSteps from '../Partials/NextSteps.vue';

defineOptions({ inheritAttrs: false });

const props = defineProps({ display: Object, device: Object, signedInDevice: String, connectCode: String, urls: Object, eyebrow: String, flow: Object });

const paired = ref(props.device);
// Entered the code but has not picked this display on the tablet yet.
const signedIn = ref(props.signedInDevice);
let timer = null;

const code = computed(() => props.connectCode ?? '');
const room = computed(() => props.display?.name || 'the room');

// Pairing takes two things on the tablet: the code signs it in, picking the room links it.
const title = computed(() => {
    if (!props.display) return 'Pair a tablet';
    if (paired.value) return `${props.display.name} is connected.`;
    if (signedIn.value) return `The tablet is connected. Now pick ${props.display.name}.`;
    return `Pair the tablet outside ${props.display.name}`;
});
const checklist = computed(() => [
    signedIn.value
        ? { state: 'done', title: 'Code entered', detail: `${signedIn.value} is signed in to your workspace.` }
        : { state: 'current', title: 'Enter the code on the tablet', detail: 'Waiting for a tablet.' },
    signedIn.value
        ? { state: 'current', title: `Pick ${room.value} on the tablet`, detail: 'Then it shows the room.' }
        : { state: 'todo', title: `Pick ${room.value} on the tablet`, detail: 'Comes up right after the code.' },
]);
const pretty = computed(() => (code.value ? `${code.value.slice(0, 3)} ${code.value.slice(3)}` : ''));

async function poll() {
    try {
        const response = await fetch(props.urls.deviceStatus, { headers: { Accept: 'application/json' } });
        const data = await response.json();
        signedIn.value = data.signedIn ?? null;
        if (data.paired) {
            paired.value = { name: data.name };
            stop();
            // Pairing completes the step; there is no separate "done" screen any more.
            props.flow.track('tablet', 'completed');
        }
    } catch {
        // A missed poll is retried on the next tick.
    }
}

function stop() {
    if (timer) clearInterval(timer);
    timer = null;
}


onMounted(() => {
    if (!paired.value && props.connectCode) timer = setInterval(poll, 3000);
});

// Leaving through one of the next steps without a tablet: the step was skipped, to pair later.
function leave() {
    if (!paired.value) props.flow.track('tablet', 'skipped');
}
onUnmounted(stop);
</script>

<template>
    <StepHeading :eyebrow="eyebrow" :title="title">
        <template v-if="paired">The tablet now shows whether {{ display.name }} is free or in use, straight from its calendar.</template>
        <template v-else-if="signedIn">It is signed in to your workspace but does not show a room yet. Choose {{ display.name }} in the list on the tablet; this page updates the moment it does.</template>
        <template v-else>Install Spacepad from the App Store or Play Store, type this code, then pick {{ display?.name || 'the room' }} from the list. This page follows along.</template>
    </StepHeading>

    <Card v-if="!display" padding="md"><span class="text-[13px] text-muted">Create the display first, then pair a tablet.</span></Card>

    <!-- Paired: only the confirmation; the tablet mock-up and the code are for pairing. -->
    <Card v-else-if="paired" rule="available">
        <span class="flex items-center gap-2 font-semibold"><StatusDot status="available" />{{ paired.name || 'Tablet' }} connected</span>
        <span class="text-[13px] text-muted">Online now and showing {{ display.name }}.</span>
    </Card>
    <div v-else class="grid gap-4 sm:grid-cols-[1.1fr_1fr]">
        <!-- What the tablet shows now: the code screen, then the list of displays to pick from. -->
        <div class="flex rounded-[17.6px] bg-console-ground p-3 shadow-[var(--shadow-device)]">
            <div v-if="!signedIn" class="flex min-h-[200px] flex-1 flex-col items-center justify-center gap-3 rounded-md bg-[#0B1221] p-4 text-white">
                <span class="font-display text-lg font-bold">Connect this display</span>
                <span class="text-xs text-slate-400">Enter the code from the portal</span>
                <span class="flex gap-1.5 font-mono text-base font-semibold">
                    <span v-for="(digit, i) in code.split('')" :key="i" class="flex h-9 w-7 items-center justify-center rounded-md border border-[var(--glass-border)] bg-white/10">{{ i < 2 ? digit : '' }}</span>
                </span>
            </div>
            <div v-else class="flex min-h-[200px] flex-1 flex-col justify-center gap-2 rounded-md bg-[#0B1221] p-5 text-white">
                <span class="font-display text-lg font-bold">Choose a display</span>
                <span class="text-xs text-slate-400">Which room is this tablet for?</span>
                <span class="mt-1 flex items-center justify-between rounded-md border border-[var(--brand-amber)] bg-white/10 px-3 py-2 text-[13px] font-semibold">{{ display.name }}<Icon name="arrowRight" :size="14" /></span>
                <span class="rounded-md border border-[var(--glass-border)] bg-white/5 px-3 py-2 text-[13px] text-slate-400">Another room</span>
            </div>
        </div>

        <!-- The code and the two things to do on the tablet, in one card as tall as the tablet. -->
        <Card rule="checkin" class="justify-center gap-0">
            <span class="eyebrow text-muted uppercase">Connect code</span>
            <span class="mt-2 font-mono text-[32px] leading-none font-semibold tracking-[0.12em] text-navy tabular-nums">{{ pretty }}</span>
            <span class="mt-2 text-xs text-muted">Valid for 30 minutes on one tablet</span>
            <div class="my-4 h-px bg-line-soft"></div>
            <ol class="flex flex-col gap-2.5">
                <li v-for="(item, i) in checklist" :key="i" class="flex items-start gap-2.5">
                    <span class="mt-px flex h-5 w-5 flex-none items-center justify-center rounded-full text-[11px] font-bold"
                          :class="item.state === 'done' ? 'bg-available-bg text-available-text' : item.state === 'current' ? 'bg-checkin-bg text-checkin-text' : 'bg-line-soft text-muted'">
                        <Icon v-if="item.state === 'done'" name="check" :size="12" :stroke="3" /><template v-else>{{ i + 1 }}</template>
                    </span>
                    <span class="flex flex-col">
                        <span class="text-[13px] font-semibold" :class="item.state === 'todo' ? 'text-muted' : 'text-ink'">{{ item.title }}</span>
                        <span class="text-xs text-muted">{{ item.detail }}</span>
                    </span>
                </li>
            </ol>
        </Card>
    </div>

    <NextSteps v-if="display" :display="display" :paired="!!paired" :urls="urls" @leave="leave" />
</template>
