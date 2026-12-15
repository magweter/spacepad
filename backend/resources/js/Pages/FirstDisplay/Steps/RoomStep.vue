<script setup>
import Icon from '../../../Components/Icon.vue';
import { computed, onMounted, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import StepHeading from '../../../Components/StepHeading.vue';
import Button from '../../../DesignSystem/Button.vue';
import Card from '../../../DesignSystem/Card.vue';
import Chip from '../../../DesignSystem/Chip.vue';
import EmptyState from '../../../DesignSystem/EmptyState.vue';
import Notice from '../../../DesignSystem/Notice.vue';
import ConnectModal from '../../Calendars/Partials/ConnectModal.vue';
import Segmented from '../../Configure/Partials/Segmented.vue';

defineOptions({ inheritAttrs: false });

const props = defineProps({
    accounts: Array, display: Object, canCreateDisplay: Boolean, urls: Object, eyebrow: String, flow: Object,
    first: { type: Boolean, default: true }, selectedAccount: { type: String, default: null },
});

// The account just connected from here, else the first one.
const accountId = ref(props.accounts.find((a) => a.id === props.selectedAccount)?.id ?? props.accounts[0]?.id ?? null);

// Connecting another calendar, or signing in again for one that lost access, without leaving the
// setup: the window returns here (and to "add a display" when that is where it started).
const connect = ref(null);
const providerKey = (a) => (a.provider === 'outlook' ? 'microsoft' : a.provider);
const signInAgain = (a) => { connect.value = { reconnect: { id: a.id, email: a.email || a.name, provider: providerKey(a) }, provider: providerKey(a), permission: a.readOnly ? 'read' : 'write' }; };
const canSignInAgain = computed(() => account.value && account.value.provider !== 'caldav');
const account = computed(() => props.accounts.find((a) => a.id === accountId.value) ?? null);
const loading = ref(false);
const error = ref(null);
const rooms = ref([]);
const calendars = ref([]);
const search = ref('');
const filter = ref('all');
const picked = ref(null);

const form = useForm({ name: '', displayName: '', account: '', provider: '', from_onboarding: 1 });

// Rooms (resource calendars) and the account's own calendars, both usable for a display. A room
// is what most offices pick; a personal account (Gmail, Outlook.com) only has calendars.
const all = computed(() => [
    ...rooms.value.map((r) => ({ ...r, kind: 'room' })),
    ...calendars.value.map((c) => ({ ...c, kind: 'calendar' })),
]);
const hasBoth = computed(() => rooms.value.length > 0 && calendars.value.length > 0);
const filterOptions = computed(() => [
    { value: 'all', label: `All (${all.value.length})` },
    { value: 'room', label: `Rooms (${rooms.value.length})` },
    { value: 'calendar', label: `Calendars (${calendars.value.length})` },
]);
const items = computed(() => {
    const list = hasBoth.value && filter.value !== 'all' ? all.value.filter((i) => i.kind === filter.value) : all.value;
    const q = search.value.trim().toLowerCase();
    return q ? list.filter((i) => `${i.name} ${i.detail ?? ''}`.toLowerCase().includes(q)) : list;
});
const searchPlaceholder = computed(() => {
    if (hasBoth.value) return filter.value === 'room' ? 'Search rooms' : filter.value === 'calendar' ? 'Search calendars' : 'Search rooms and calendars';
    return rooms.value.length ? 'Search rooms' : 'Search calendars';
});
const intro = computed(() => {
    if (!account.value || loading.value || error.value) return '';
    const r = rooms.value.length;
    const c = calendars.value.length;
    const label = account.value.providerLabel;
    if (r && c) return `We found ${r} ${r === 1 ? 'room' : 'rooms'} and ${c} ${c === 1 ? 'calendar' : 'calendars'} in ${label}. A room is a meeting room set up in ${label}; a calendar is your own or one shared with you.`;
    if (r) return `We found ${r} ${r === 1 ? 'room' : 'rooms'} in ${label}.`;
    return `No meeting rooms in ${label}, so these are your own calendars and the ones shared with you. Pick the one this display shows.`;
});

async function load() {
    if (!account.value) return;
    loading.value = true;
    error.value = null;
    picked.value = null;
    filter.value = 'all';
    lookupOpen.value = false;
    lookupError.value = null;
    const params = new URLSearchParams({ provider: account.value.provider, account: account.value.id });
    try {
        const response = await fetch(`${props.urls.resources}?${params}`, { headers: { Accept: 'application/json' } });
        const data = await response.json();
        rooms.value = data.rooms ?? [];
        calendars.value = data.calendars ?? [];
        error.value = data.error;
    } catch {
        error.value = 'We could not load your rooms and calendars. Try again.';
    } finally {
        loading.value = false;
    }
}

// A Microsoft 365 room missing from the list (most often one hidden from the address book) is
// looked up by its email address: the server checks that Spacepad can read its calendar.
const lookupOpen = ref(false);
const lookupEmail = ref('');
const lookupBusy = ref(false);
const lookupError = ref(null);
const canLookup = computed(() => account.value?.provider === 'outlook' && !loading.value && !error.value);

function openLookup() {
    lookupOpen.value = true;
    lookupError.value = null;
    if (!lookupEmail.value && search.value.includes('@')) lookupEmail.value = search.value.trim();
}

async function lookup() {
    const email = lookupEmail.value.trim();
    if (!email || !account.value) return;
    lookupBusy.value = true;
    lookupError.value = null;
    const params = new URLSearchParams({ account: account.value.id, email });
    try {
        const response = await fetch(`${props.urls.roomLookup}?${params}`, { headers: { Accept: 'application/json' } });
        const data = await response.json();
        if (response.status === 422) {
            lookupError.value = data.errors?.email?.[0] ?? 'Enter a valid email address.';
        } else if (!response.ok || !data.room) {
            lookupError.value = data.error ?? (response.status === 429 ? 'Too many lookups. Wait a minute and try again.' : 'We could not look up this room. Try again.');
        } else {
            const id = data.room.id.toLowerCase();
            const existing = rooms.value.find((r) => r.id.toLowerCase() === id);
            const room = existing ?? { ...data.room, added: true };
            if (!existing) rooms.value = [room, ...rooms.value];
            filter.value = 'all';
            search.value = '';
            pick({ ...room, kind: 'room' });
            lookupOpen.value = false;
            lookupEmail.value = '';
        }
    } catch {
        lookupError.value = 'We could not look up this room. Try again.';
    } finally {
        lookupBusy.value = false;
    }
}

const isPicked = (item) => picked.value?.id === item.id && picked.value?.kind === item.kind;

function pick(item) {
    picked.value = item;
    form.displayName = item.name;
}

function submit() {
    if (!picked.value || !account.value) return;
    form.transform((data) => ({
        ...data,
        name: data.displayName || picked.value.name,
        account: account.value.id,
        provider: account.value.provider,
        // Only the key that applies: the store rules expect a string when a key is sent.
        [picked.value.kind]: `${picked.value.id},${picked.value.name}`,
    })).post(props.urls.displaysStore, { preserveScroll: true });
}

watch(accountId, load);
onMounted(() => {
    if (!props.display && props.canCreateDisplay) load();
});
</script>

<template>
    <template v-if="display">
        <StepHeading :eyebrow="eyebrow" title="The display is created">Next, put it on a tablet.</StepHeading>
        <Card rule="available"><span class="font-semibold">{{ display.name }}</span></Card>
        <div class="flex justify-end"><Button @click="flow.completeAndGo('room', 'tablet')">Pair a tablet</Button></div>
    </template>

    <template v-else>
        <StepHeading :eyebrow="eyebrow" title="Which room goes on this display?">{{ intro }}</StepHeading>

        <EmptyState v-if="!accounts.length" title="Connect a calendar first">The room list comes from your calendar.
            <template #actions><Button @click="connect = {}"><template #icon><Icon name="plus" :size="16" :stroke="2.5" /></template>Connect a calendar</Button></template>
        </EmptyState>

        <EmptyState v-else-if="!canCreateDisplay" title="This workspace already has its free display">More displays need Pro.</EmptyState>

        <div v-else class="flex flex-col gap-4">
            <div class="flex flex-col gap-1.5">
                <div class="flex items-center justify-between gap-3">
                    <label for="setup-account" class="text-[13px] font-semibold">Calendar account</label>
                    <button type="button" class="inline-flex items-center gap-1 text-[13px] font-semibold text-navy hover:underline" @click="connect = {}">
                        <Icon name="plus" :size="13" :stroke="2.5" />Connect another calendar
                    </button>
                </div>
                <select v-if="accounts.length > 1" id="setup-account" v-model="accountId" class="rounded-[10px] border border-offline-border bg-surface px-3.5 py-[11px] text-sm focus:border-navy focus:outline-none">
                    <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.providerLabel }}, {{ a.email || a.name }}{{ a.needsSignIn ? ' (sign in again)' : '' }}</option>
                </select>
                <span v-else id="setup-account" class="rounded-[10px] border border-line bg-surface-raised px-3.5 py-[11px] text-sm">{{ account?.providerLabel }}, {{ account?.email || account?.name }}</span>
            </div>

            <!-- An account that lost access: sign in again right here, the room list follows. -->
            <Notice v-if="account?.needsSignIn && !error && !loading" tone="warning" :title="`${account.email || account.name} needs to sign in again`">
                Spacepad lost access to this account, so its rooms may not load.
                <template v-if="canSignInAgain">
                    <span class="mt-2 block"><Button size="sm" @click="signInAgain(account)">Sign in again</Button></span>
                </template>
                <template v-else> Check the server address and password on the <a :href="urls.calendars" class="font-semibold underline">Calendars page</a>.</template>
            </Notice>

            <div class="flex flex-col overflow-hidden rounded-lg border border-line bg-surface">
                <div class="flex flex-col gap-2.5 border-b border-line-soft p-3">
                    <Segmented v-if="hasBoth && !loading && !error" v-model="filter" label="Show" :options="filterOptions" class="self-start" />
                    <input v-model="search" type="search" :placeholder="searchPlaceholder"
                           class="w-full rounded-md border border-offline-border px-3 py-2 text-sm focus:border-navy focus:outline-none">
                </div>
                <p v-if="loading" class="p-4 text-[13px] text-muted">Loading rooms and calendars…</p>
                <div v-else-if="error" class="flex flex-col gap-2.5 p-4 text-[13px]">
                    <p class="text-reserved-text">{{ error }}</p>
                    <p class="text-muted">
                        This often means the account's sign-in expired or its permissions changed.
                        <template v-if="canSignInAgain">Sign in again with {{ account.email || account.name }} and the rooms load right after.</template>
                        <template v-else>Check the server address and password on the <a :href="urls.calendars" class="font-semibold text-navy underline">Calendars page</a>.</template>
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <Button v-if="canSignInAgain" size="sm" @click="signInAgain(account)">Sign in again</Button>
                        <Button size="sm" variant="secondary" @click="load">Try again</Button>
                    </div>
                </div>
                <p v-else-if="!items.length" class="p-4 text-[13px] text-muted">Nothing found in this account.</p>
                <ul v-else class="max-h-80 divide-y divide-line-soft overflow-y-auto" role="listbox">
                    <li v-for="item in items" :key="`${item.kind}:${item.id}`">
                        <button type="button" role="option" :aria-selected="isPicked(item)" @click="pick(item)"
                                class="flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-surface-raised" :class="isPicked(item) ? 'bg-navy-50' : ''">
                            <span class="flex h-[18px] w-[18px] flex-none items-center justify-center rounded-full border-2" :class="isPicked(item) ? 'border-navy' : 'border-offline-border'">
                                <span v-if="isPicked(item)" class="h-2 w-2 rounded-full bg-navy"></span>
                            </span>
                            <span class="flex min-w-0 flex-1 flex-col">
                                <span class="truncate font-semibold">{{ item.name }}</span>
                                <span v-if="item.detail" class="truncate text-xs text-muted">{{ item.detail }}</span>
                            </span>
                            <Chip v-if="item.added" tone="neutral" class="flex-none">Added by email</Chip>
                            <Chip :tone="item.kind === 'room' ? 'info' : 'neutral'" class="flex-none">{{ item.kind === 'room' ? 'Room' : 'Calendar' }}</Chip>
                        </button>
                    </li>
                </ul>
            </div>

            <!-- Rooms hidden from the address book are not in Microsoft's room list: find one by its address. -->
            <div v-if="canLookup" class="flex flex-col gap-2">
                <button v-if="!lookupOpen" type="button" class="self-start text-[13px] font-semibold text-navy hover:underline" @click="openLookup">
                    Room not in the list? Look it up by email address
                </button>
                <form v-else class="flex flex-col gap-1.5 rounded-lg border border-line bg-surface p-4" @submit.prevent="lookup">
                    <label for="room-lookup" class="text-[13px] font-semibold">Room email address</label>
                    <p class="text-[13px] text-muted">
                        Rooms hidden from the address book in Microsoft 365 do not show in the list above.
                        Enter the room's email address and we check that Spacepad can read its calendar.
                    </p>
                    <div class="flex flex-wrap items-stretch gap-2">
                        <input id="room-lookup" v-model="lookupEmail" type="email" required autocomplete="off" placeholder="room@company.com"
                               class="min-w-0 flex-1 rounded-[10px] border border-offline-border bg-surface px-3.5 py-2.5 text-sm focus:border-navy focus:outline-none">
                        <Button type="submit" :disabled="lookupBusy || !lookupEmail.trim()">{{ lookupBusy ? 'Looking up…' : 'Look up' }}</Button>
                        <Button type="button" variant="ghost" @click="lookupOpen = false">Cancel</Button>
                    </div>
                    <p v-if="lookupError" class="text-xs text-reserved-text" role="alert">{{ lookupError }}</p>
                </form>
            </div>

            <label v-if="picked" class="flex flex-col gap-1.5">
                <span class="text-[13px] font-semibold">Name on the tablet</span>
                <input v-model="form.displayName" type="text" required
                       class="max-w-sm rounded-[10px] border border-offline-border bg-surface px-3.5 py-[11px] text-sm focus:border-navy focus:outline-none">
            </label>
            <span v-for="(message, field) in form.errors" :key="field" class="text-xs text-reserved-text">{{ message }}</span>
        </div>

        <div class="flex items-center justify-between">
            <Button v-if="first" variant="ghost" @click="flow.goTo('calendar')"><template #icon><Icon name="arrowLeft" :size="16" /></template>Back</Button>
            <Button v-else variant="ghost" :href="urls.displays" external>Cancel</Button>
            <div class="flex items-center gap-2">
                <Button :disabled="!picked || form.processing" @click="submit">Create display</Button>
            </div>
        </div>

        <ConnectModal :open="!!connect" :provider="connect?.provider" :permission="connect?.permission" :reconnect="connect?.reconnect"
                      onboarding step="room" :adding="!first" :urls="urls" @close="connect = null" />
    </template>
</template>
