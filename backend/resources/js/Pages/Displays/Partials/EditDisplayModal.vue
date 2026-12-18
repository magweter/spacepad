<script setup>
// Edit a display's details: its name in the portal, the room name on the tablet, where the room is,
// and which room or calendar it shows. Free for anyone who manages the display; Customize (look and
// behaviour) is the Pro part, and holds none of these fields. The Displays page, the overview and
// the Customize page all open this same window. A calendar account that is not connected yet is added on the
// Calendars page, which the window links to.
import { computed, reactive, ref, watch } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import Modal from '../../../DesignSystem/Modal.vue';
import Button from '../../../DesignSystem/Button.vue';
import Icon from '../../../Components/Icon.vue';
import { requestJson } from '../../../Composables/http';
import { inputClass } from '../../Configure/Partials/fields';

// { name, displayName, location, capacity, url, calendar, calendarOptions, suggestion? }
// suggestion: floor and seats the calendar provider has for the room, filled in while empty.
const props = defineProps({ edit: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved']);

const form = useForm({ name: '', display_name: '', location: '', capacity: '' });
const suggested = reactive({ location: null, capacity: null });
const calendarForm = useForm({ provider: '', account: '', room: null, calendar: null });

// Switching the calendar: closed until "Change", then the accounts and their rooms load.
const changing = ref(false);
const options = ref(null);
const resources = ref(null);
const loading = ref(false);
const loadError = ref(null);
const choice = ref('');

watch(() => props.edit, (e) => {
    if (!e) return;
    form.defaults({ name: e.name ?? '', display_name: e.displayName ?? '', location: e.location ?? '', capacity: e.capacity ?? '' });
    form.reset();
    form.clearErrors();
    // Filled in, not stored: the form counts as changed, so Save keeps them.
    suggested.location = e.location == null && e.suggestion?.location ? e.suggestion.location : null;
    suggested.capacity = e.capacity == null && e.suggestion?.capacity ? e.suggestion.capacity : null;
    if (suggested.location) form.location = suggested.location;
    if (suggested.capacity) form.capacity = suggested.capacity;
    calendarForm.reset();
    calendarForm.clearErrors();
    changing.value = false;
    options.value = null;
    resources.value = null;
    loadError.value = null;
    choice.value = '';
}, { immediate: true });

async function startChange() {
    changing.value = true;
    if (options.value) return;
    loading.value = true;
    loadError.value = null;
    try {
        options.value = await requestJson('GET', props.edit.calendarOptions);
        if (options.value.accounts.length === 1) pickAccount(options.value.accounts[0]);
    } catch {
        loadError.value = 'The calendar accounts could not be loaded. Try again.';
    } finally {
        loading.value = false;
    }
}

const accountKey = (a) => `${a.provider}:${a.id}`;
const selectedAccount = ref('');
async function pickAccount(account) {
    selectedAccount.value = account ? accountKey(account) : '';
    calendarForm.provider = account?.provider ?? '';
    calendarForm.account = account?.id ?? '';
    choice.value = '';
    resources.value = null;
    if (!account) return;
    loading.value = true;
    loadError.value = null;
    try {
        resources.value = await requestJson('GET', options.value.urls.resources, { params: { provider: account.provider, account: account.id } });
        if (resources.value.error) loadError.value = resources.value.error;
    } catch {
        loadError.value = 'The rooms and calendars of this account could not be loaded. Try again.';
    } finally {
        loading.value = false;
    }
}
const onAccount = (event) => pickAccount(options.value.accounts.find((a) => accountKey(a) === event.target.value));

// A choice is "room:<id>" or "calendar:<id>"; the server takes "<id>,<name>" like on creation.
const picked = computed(() => {
    if (!choice.value || !resources.value) return null;
    const [kind, ...rest] = choice.value.split(':');
    const id = rest.join(':');
    const item = (kind === 'room' ? resources.value.rooms : resources.value.calendars).find((r) => r.id === id);
    return item ? { kind, value: `${item.id},${item.name}` } : null;
});

const canSave = computed(() => !form.processing && !calendarForm.processing && (form.isDirty || picked.value));

function done() {
    emit('saved');
    emit('close');
}
function saveBasics() {
    if (!form.isDirty) return done();
    form.transform((d) => ({ ...d, location: d.location || null, capacity: d.capacity || null }))
        .put(props.edit.url, { preserveScroll: true, onSuccess: done });
}
function save() {
    if (!picked.value) return saveBasics();
    calendarForm.room = picked.value.kind === 'room' ? picked.value.value : null;
    calendarForm.calendar = picked.value.kind === 'calendar' ? picked.value.value : null;
    calendarForm.put(options.value.urls.update, { preserveScroll: true, onSuccess: saveBasics });
}

const label = 'text-[13px] font-semibold';
const error = 'text-xs text-reserved-text';
</script>

<template>
    <Modal :open="!!edit" title="Edit details" @close="emit('close')">
        <form id="edit-display" class="flex flex-col gap-4" @submit.prevent="save">
            <label class="flex flex-col gap-1.5">
                <span :class="label">Name in the portal</span>
                <input v-model="form.name" type="text" required maxlength="255" :class="inputClass">
                <span v-if="form.errors.name" :class="error">{{ form.errors.name }}</span>
            </label>
            <label class="flex flex-col gap-1.5">
                <span :class="label">Room name on the tablet</span>
                <input v-model="form.display_name" type="text" required maxlength="255" :class="inputClass">
                <span v-if="form.errors.display_name" :class="error">{{ form.errors.display_name }}</span>
            </label>
            <div class="grid grid-cols-[1fr_120px] gap-3">
                <label class="flex flex-col gap-1.5">
                    <span :class="label">Location <span class="font-normal text-muted">(optional)</span></span>
                    <input v-model="form.location" type="text" maxlength="64" placeholder="Floor 2, east wing" :class="inputClass">
                    <span v-if="form.errors.location" :class="error">{{ form.errors.location }}</span>
                </label>
                <label class="flex flex-col gap-1.5">
                    <span :class="label">Seats <span class="font-normal text-muted">(optional)</span></span>
                    <input v-model="form.capacity" type="number" min="1" max="999" :class="inputClass">
                    <span v-if="form.errors.capacity" :class="error">{{ form.errors.capacity }}</span>
                </label>
            </div>
            <p v-if="suggested.location || suggested.capacity" class="-mt-2 text-xs text-muted">Filled in from your calendar. Save to keep it.</p>

            <!-- The room or calendar this display shows. -->
            <div class="flex flex-col gap-2 rounded-md border border-line p-3">
                <div class="flex items-center gap-3">
                    <Icon name="calendars" :size="16" class="flex-none text-muted" />
                    <span class="flex min-w-0 flex-1 flex-col">
                        <span :class="label">Calendar</span>
                        <span class="truncate text-xs text-muted">{{ edit?.calendar || 'No calendar' }}</span>
                    </span>
                    <Button v-if="!changing" variant="secondary" size="sm" @click="startChange">Change</Button>
                    <Button v-else variant="ghost" size="sm" @click="changing = false; choice = ''">Keep current</Button>
                </div>

                <template v-if="changing">
                    <p v-if="loading && !options" class="text-xs text-muted">Loading your calendar accounts...</p>
                    <template v-else-if="options">
                        <p v-if="!options.accounts.length" class="text-xs text-muted">No calendar account is connected in this workspace yet.</p>
                        <label v-else class="flex flex-col gap-1.5">
                            <span class="text-xs font-semibold">Account</span>
                            <select :value="selectedAccount" :class="inputClass" @change="onAccount">
                                <option value="" disabled>Choose an account</option>
                                <option v-for="a in options.accounts" :key="accountKey(a)" :value="accountKey(a)">{{ a.providerLabel }}, {{ a.email || a.name }}</option>
                            </select>
                        </label>
                        <p v-if="loading && selectedAccount" class="text-xs text-muted">Loading rooms and calendars...</p>
                        <label v-else-if="resources && (resources.rooms.length || resources.calendars.length)" class="flex flex-col gap-1.5">
                            <span class="text-xs font-semibold">Room or calendar</span>
                            <select v-model="choice" :class="inputClass">
                                <option value="" disabled>Choose a room or calendar</option>
                                <optgroup v-if="resources.rooms.length" label="Rooms">
                                    <option v-for="r in resources.rooms" :key="r.id" :value="`room:${r.id}`">{{ r.name }}</option>
                                </optgroup>
                                <optgroup v-if="resources.calendars.length" label="Calendars">
                                    <option v-for="c in resources.calendars" :key="c.id" :value="`calendar:${c.id}`">{{ c.name }}</option>
                                </optgroup>
                            </select>
                        </label>
                        <p v-else-if="resources && !loadError" class="text-xs text-muted">This account has no rooms or calendars to show.</p>
                        <p v-if="picked" class="text-xs text-muted">The tablet switches to this room within a minute after you save.</p>
                        <Link :href="options.urls.connect" class="inline-flex items-center gap-1 self-start text-xs font-semibold text-navy hover:underline">
                            <Icon name="plus" :size="12" :stroke="2.5" />Connect another calendar account
                        </Link>
                    </template>
                    <p v-if="loadError" :class="error">{{ loadError }}</p>
                    <p v-for="(message, key) in calendarForm.errors" :key="key" :class="error">{{ message }}</p>
                </template>
            </div>
        </form>
        <template #footer>
            <Button variant="secondary" @click="emit('close')">Cancel</Button>
            <Button type="submit" form="edit-display" :disabled="!canSave">Save</Button>
        </template>
    </Modal>
</template>
