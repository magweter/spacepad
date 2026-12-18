<script setup>
// The device view: one display's status, tablets, calendar, today and profile, in a modal. On the
// Displays page it works on the row data the list already has; the overview loads that row first.
import { computed, ref } from 'vue';
import Button from '../../../DesignSystem/Button.vue';
import Notice from '../../../DesignSystem/Notice.vue';
import StatusDot from '../../../DesignSystem/StatusDot.vue';
import Icon from '../../../Components/Icon.vue';
import { openUpgrade } from '../../../Components/Upgrade/upgrade';

const props = defineProps({ display: Object, hasPro: Boolean, connectCode: String, urls: Object, busy: Boolean });
const emit = defineEmits(['close', 'edit', 'toggle', 'makeActive', 'diagnose', 'remove']);

const hm = (date) => date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', hour12: false });
const code = computed(() => props.connectCode?.match(/.{1,3}/g)?.join(' '));
const copied = ref(false);
async function copy() {
    try {
        await navigator.clipboard.writeText(props.connectCode);
        copied.value = true;
        setTimeout(() => { copied.value = false; }, 2000);
    } catch {
        copied.value = false;
    }
}

const bookings = computed(() => {
    const now = new Date();
    return (props.display?.bookings ?? []).map((b) => {
        const live = b.start <= now && b.end > now;
        const past = b.end <= now;
        let note = '';
        if (live) note = b.checkInUntil && now < b.checkInUntil ? 'Waiting for check-in' : 'Now';
        else if (!past && b.checkInUntil) note = 'Check-in required';
        else if (b.tablet) note = 'Booked on tablet';
        return { ...b, live, past, note, time: `${hm(b.start)} to ${hm(b.end)}` };
    });
});

const badge = { available: 'sp-badge-available', reserved: 'sp-badge-reserved', checkin: 'sp-badge-checkin', offline: 'sp-badge-offline' };
const heading = 'text-xs font-semibold tracking-[0.04em] text-muted uppercase';
</script>

<template>
    <Teleport to="body">
        <Transition enter-from-class="opacity-0" leave-to-class="opacity-0" enter-active-class="transition-opacity duration-150" leave-active-class="transition-opacity duration-100">
        <div v-if="display" class="fixed inset-0 z-40 flex items-start justify-center overflow-y-auto px-4 pt-[8vh] pb-10">
        <button type="button" aria-label="Close details" class="fixed inset-0 cursor-default bg-navy/45" @click="emit('close')"></button>
        <div role="dialog" aria-modal="true" :aria-label="`Details of ${display.name}`"
             class="relative flex max-h-[84vh] w-full max-w-[600px] flex-col overflow-hidden rounded-[14px] bg-surface text-ink shadow-2xl">
            <div class="flex items-start gap-3 border-b border-line px-6 pt-5 pb-4">
                <div class="flex min-w-0 flex-1 flex-col gap-1">
                    <span v-if="display.calendar?.detail" class="truncate text-xs text-muted">{{ display.calendar.detail }}</span>
                    <h2 class="font-display text-xl font-bold tracking-tight">{{ display.name }}</h2>
                    <span v-if="display.displayName && display.displayName !== display.name" class="text-xs text-muted">Shown on the tablet as {{ display.displayName }}</span>
                    <span :class="['sp-badge', badge[display.view.tone], 'self-start']">
                        <StatusDot :status="display.view.tone" />{{ display.view.label }}{{ display.view.detail ? `, ${display.view.detail}` : '' }}
                    </span>
                </div>
                <button type="button" aria-label="Close details" class="inline-flex h-8 w-8 items-center justify-center rounded-md border border-line text-ink-3 hover:text-ink" @click="emit('close')">
                    <Icon name="close" :size="16" />
                </button>
            </div>

            <!-- One main action, the others as a quiet group, delete apart on the right. -->
            <div class="flex items-center gap-2 border-b border-line px-6 py-3.5">
                <!-- The two ways to change a display, each with one job: Edit details (blue; names, location,
                     calendar; for everyone) and Customize (violet; profile, look, behaviour; Pro). -->
                <button type="button" class="sp-btn sp-btn-info h-9 flex-1 px-3 text-[13px] whitespace-nowrap" @click="emit('edit')">
                    <Icon name="pencil" :size="15" />Edit details
                </button>
                <a v-if="hasPro" :href="display.urls.configure" class="sp-btn sp-btn-violet h-9 flex-1 px-3 text-[13px] whitespace-nowrap">
                    <Icon name="settings" :size="15" />Customize
                </a>
                <button v-else type="button" title="Customizing a display is part of Pro" class="sp-btn sp-btn-violet h-9 flex-1 px-3 text-[13px] whitespace-nowrap" @click="openUpgrade('configure')">
                    <Icon name="settings" :size="15" />Customize<span class="rounded-sm border border-info-border bg-info-bg px-1.5 py-px text-[11px] font-semibold text-info">Pro</span>
                </button>

                <div class="inline-flex h-9 overflow-hidden rounded-md border border-line bg-surface">
                    <button v-if="display.pausedForPlan" type="button" :disabled="busy" title="Use this display instead of the current active one"
                            class="inline-flex items-center gap-1.5 px-3 text-[13px] whitespace-nowrap font-semibold text-ink-2 hover:bg-surface-raised hover:text-ink disabled:opacity-50" @click="emit('makeActive')">
                        <Icon name="play" :size="14" />Make active
                    </button>
                    <button v-else type="button" :disabled="busy" :title="display.status === 'active' ? 'Stop showing this display on its tablet' : 'Show this display on its tablet again'"
                            class="inline-flex items-center gap-1.5 px-3 text-[13px] whitespace-nowrap font-semibold text-ink-2 hover:bg-surface-raised hover:text-ink disabled:opacity-50" @click="emit('toggle')">
                        <Icon :name="display.status === 'active' ? 'pause' : 'play'" :size="14" />{{ display.status === 'active' ? 'Pause' : 'Resume' }}
                    </button>
                    <button v-if="hasPro" type="button" title="Troubleshoot the calendar sync"
                            class="inline-flex items-center gap-1.5 border-l border-line px-3 text-[13px] whitespace-nowrap font-semibold text-ink-2 hover:bg-surface-raised hover:text-ink" @click="emit('diagnose')">
                        <Icon name="search" :size="14" />Troubleshoot
                    </button>
                </div>

                <button type="button" :disabled="busy" aria-label="Delete display" title="Delete display"
                        class="inline-flex h-9 w-9 flex-none items-center justify-center rounded-md border border-line bg-surface text-muted hover:border-reserved-border hover:bg-reserved-bg hover:text-reserved-text disabled:opacity-50" @click="emit('remove')">
                    <Icon name="trash" :size="15" />
                </button>
            </div>

            <div class="flex min-h-0 flex-col gap-[22px] overflow-y-auto px-6 py-5">
                <Notice v-if="display.status === 'error'" tone="warning" title="Calendar sync failed">
                    Try reconnecting the calendar account, then resume the display.
                </Notice>
                <Notice v-else-if="display.pausedForPlan" tone="warning" title="Paused by the free plan" action="Upgrade to Pro" @action="openUpgrade('displays')">
                    The free plan keeps one display on. Make this one the active display, or upgrade and every paused display comes back by itself.
                </Notice>
                <Notice v-else-if="display.status === 'deactivated'" tone="neutral" title="Paused">
                    The tablet shows no room information until you resume the display.
                </Notice>

                <section class="flex flex-col gap-2.5">
                    <h3 :class="heading">{{ display.devices.length > 1 ? 'Tablets' : 'Tablet' }}</h3>
                    <ul v-if="display.devices.length" class="flex flex-col gap-2 text-[13px]">
                        <li v-for="(t, i) in display.devices" :key="i" class="flex items-center gap-3 rounded-[10px] border border-line px-3 py-2.5">
                            <Icon name="tablet" :size="18" class="flex-none text-ink-3" />
                            <span class="flex min-w-0 flex-1 flex-col">
                                <span class="truncate font-semibold">{{ t.name || 'Tablet' }}</span>
                                <span class="text-xs text-muted">{{ t.lastSeen ? `Last seen ${t.lastSeen}.` : 'Not seen yet.' }}{{ t.appVersion ? ` App version ${t.appVersion}.` : '' }}</span>
                                <span v-if="t.updateAvailable" class="mt-1 text-xs font-semibold text-checkin-text">An app update is available. Update Spacepad from the tablet's app store.</span>
                            </span>
                            <span :class="['sp-badge', t.online ? 'sp-badge-available' : 'sp-badge-offline']"><StatusDot :status="t.online ? 'available' : 'offline'" />{{ t.online ? 'Online' : 'Offline' }}</span>
                        </li>
                    </ul>
                    <p v-else class="text-[13px] text-muted">No tablet paired yet. Open the Spacepad app on a tablet and enter the connect code below.</p>
                </section>

                <section class="flex flex-col gap-2.5">
                    <h3 :class="heading">Calendar</h3>
                    <div v-if="display.calendar" class="flex items-center gap-3 rounded-[10px] border border-line p-3">
                        <span class="inline-flex h-9 w-9 flex-none items-center justify-center rounded-lg bg-info-bg text-info"><Icon name="calendars" :size="18" /></span>
                        <span class="flex min-w-0 flex-1 flex-col text-[13px]">
                            <span class="truncate font-semibold">{{ display.calendar.detail || display.calendar.account }}</span>
                            <span class="truncate text-xs text-muted">{{ [display.calendar.provider, display.calendar.account, display.calendar.isRoom ? 'room' : null].filter(Boolean).join(', ') }}</span>
                            <span v-if="display.lastSync" class="text-xs text-muted">Synced {{ display.lastSync }}</span>
                        </span>
                        <a :href="urls.calendars" class="text-xs font-semibold text-navy hover:underline">Calendars</a>
                    </div>
                    <p v-else class="text-[13px] text-muted">No calendar linked.</p>
                </section>

                <section class="flex flex-col gap-2.5">
                    <div class="flex items-center justify-between">
                        <h3 :class="heading">Today</h3>
                        <span v-if="display.hasData" class="text-xs text-muted">{{ bookings.length }} {{ bookings.length === 1 ? 'booking' : 'bookings' }}</span>
                    </div>
                    <!-- Empty states as a card, like the profile below. -->
                    <div v-if="!display.hasData" class="flex items-center gap-3 rounded-[10px] border border-line p-3 text-[13px]">
                        <span class="flex min-w-0 flex-1 flex-col">
                            <span class="font-semibold">No data yet</span>
                            <span class="text-xs text-muted">The bookings show up once the tablet has fetched them.</span>
                        </span>
                    </div>
                    <div v-else-if="!bookings.length" class="flex items-center gap-3 rounded-[10px] border border-line p-3 text-[13px]">
                        <span class="flex min-w-0 flex-1 flex-col">
                            <span class="font-semibold">No bookings today</span>
                            <span class="text-xs text-muted">The room is free all day.</span>
                        </span>
                    </div>
                    <ul v-else class="flex flex-col gap-2 text-[13px]">
                        <li v-for="(b, i) in bookings" :key="i" class="flex items-center gap-3 rounded-lg px-2.5 py-2"
                            :class="b.live ? (b.note === 'Waiting for check-in' ? 'bg-checkin-bg' : 'bg-reserved-bg') : 'bg-surface-raised'">
                            <span class="w-[104px] flex-none font-semibold tabular-nums" :class="b.live ? (b.note === 'Waiting for check-in' ? 'text-checkin-text' : 'text-reserved-text') : b.past ? 'text-muted' : 'text-ink-2'">{{ b.time }}</span>
                            <span class="min-w-0 flex-1 truncate" :class="b.past ? 'text-muted' : ''">{{ b.title }}</span>
                            <span v-if="b.note" class="text-xs" :class="b.live ? 'font-semibold ' + (b.note === 'Waiting for check-in' ? 'text-checkin-text' : 'text-reserved-text') : 'text-muted'">{{ b.note }}</span>
                        </li>
                    </ul>
                </section>

                <section class="flex flex-col gap-2.5">
                    <h3 :class="heading">Profile</h3>
                    <div class="flex items-center gap-3 rounded-[10px] border border-line p-3 text-[13px]">
                        <span class="flex min-w-0 flex-1 flex-col">
                            <template v-if="display.profile">
                                <span class="truncate font-semibold">{{ display.profile.name }}</span>
                                <span class="text-xs text-muted">{{ display.profile.deviates ? 'Follows the profile, with its own settings in one or more sections' : 'Follows the profile in every section' }}</span>
                            </template>
                            <template v-else>
                                <span class="font-semibold">No profile</span>
                                <span class="text-xs text-muted">{{ display.hasOwnSettings ? 'Uses its own settings' : 'Uses the default settings' }}</span>
                            </template>
                        </span>
                        <a v-if="hasPro" :href="`${display.urls.configure}#profile`" class="text-xs font-semibold text-navy hover:underline">Change</a>
                    </div>
                </section>

                <section v-if="code" class="flex flex-col gap-2">
                    <h3 :class="heading">Connect code</h3>
                    <div class="flex flex-wrap items-center gap-2.5">
                        <code class="rounded-lg bg-line-soft px-3.5 py-2 font-mono text-lg tracking-[0.18em] text-navy">{{ code }}</code>
                        <Button size="sm" variant="secondary" @click="copy"><template #icon><Icon :name="copied ? 'check' : 'copy'" :size="14" /></template>{{ copied ? 'Copied' : 'Copy' }}</Button>
                    </div>
                    <span class="text-xs text-muted">Enter it in the Spacepad app on the tablet, then pick this display.</span>
                </section>
            </div>
        </div>
        </div>
        </Transition>
    </Teleport>
</template>
