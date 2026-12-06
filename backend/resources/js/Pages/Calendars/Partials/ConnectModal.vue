<script setup>
// Connect a calendar account: pick Microsoft 365, Google or a CalDAV server. Microsoft and
// Google ask what Spacepad may do and then sign in there; that leaves the app, so it is a real form
// post rather than an Inertia visit. CalDAV asks for the server details right here.
//
// With `reconnect` (an account that lost access) it signs in again for that account: same
// provider, and the server updates that account instead of adding a new one. With `onboarding`
// (opened from the display setup) the sign-in returns to the setup; `adding` keeps it in the
// "add a display" flow.
import { computed, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import Modal from '../../../DesignSystem/Modal.vue';
import Button from '../../../DesignSystem/Button.vue';
import ChoiceCard from '../../../Components/ChoiceCard.vue';
import CalDavForm from './CalDavForm.vue';

const props = defineProps({
    open: Boolean,
    provider: { type: String, default: null },
    permission: { type: String, default: 'write' },
    reconnect: { type: Object, default: null },
    onboarding: Boolean,
    adding: Boolean,
    // The setup step it was opened from, where a failed sign-in returns to.
    step: { type: String, default: 'calendar' },
    // Only `provider`, without the tiles: the provider was already picked on the page.
    locked: Boolean,
    urls: { type: Object, required: true },
});
defineEmits(['close']);

const page = usePage();
const enabled = computed(() => page.props.app?.providers ?? {});
const providers = computed(() => [
    { key: 'microsoft', tile: 'M', title: 'Microsoft 365', body: 'Room mailboxes at work, or the calendars of a personal Outlook account.', action: props.urls.outlookAuth },
    { key: 'google', tile: 'G', title: 'Google', body: 'Google Workspace rooms, or the calendars of a personal Google account.', action: props.urls.googleAuth },
    { key: 'caldav', tile: 'C', title: 'CalDAV', body: 'Nextcloud, iCloud, Fastmail or another CalDAV server.', action: null },
].filter((p) => enabled.value[p.key] && (!props.reconnect || p.key === props.reconnect.provider) && (!props.locked || p.key === props.provider)));

const picked = ref(null);
const access = ref('write');
const sending = ref(false);
const caldav = ref(null);
const chosen = computed(() => providers.value.find((p) => p.key === picked.value) ?? null);
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

watch(() => props.open, (open) => {
    if (!open) return;
    picked.value = providers.value.some((p) => p.key === props.provider) ? props.provider : (providers.value[0]?.key ?? null);
    access.value = props.permission === 'read' ? 'read' : 'write';
    sending.value = false;
}, { immediate: true });
</script>

<template>
    <Modal :open="open" :title="reconnect ? 'Sign in again' : locked && chosen ? `Connect ${chosen.title}` : 'Connect a calendar'" width="600px" @close="$emit('close')">
        <div v-if="providers.length" class="flex flex-col gap-4">
            <div v-if="!reconnect && !locked" class="grid gap-3" :class="providers.length === 3 ? 'sm:grid-cols-3' : 'sm:grid-cols-2'">
                <ChoiceCard v-for="p in providers" :key="p.key" :selected="picked === p.key" @select="picked = p.key">
                    <span class="flex min-w-0 flex-col gap-2">
                        <span class="flex h-9 w-9 flex-none items-center justify-center rounded-lg bg-info-bg text-[15px] font-bold text-info">{{ p.tile }}</span>
                        <span class="font-semibold">{{ p.title }}</span>
                        <span class="text-xs text-muted">{{ p.body }}</span>
                    </span>
                </ChoiceCard>
            </div>

            <CalDavForm v-if="picked === 'caldav'" ref="caldav" :url="urls.caldavStore" form-id="connect-caldav" :onboarding="onboarding" :adding="adding" :step="step" />

            <form v-else id="connect-source" method="POST" :action="chosen?.action" class="flex flex-col gap-4" @submit="sending = true">
                <input type="hidden" name="_token" :value="csrf()">
                <input type="hidden" name="permission_type" :value="access">
                <input v-if="reconnect" type="hidden" name="reconnect" :value="reconnect.id">
                <template v-if="onboarding">
                    <input type="hidden" name="onboarding" value="1">
                    <input type="hidden" name="new" :value="adding ? 1 : 0">
                    <input type="hidden" name="step" :value="step">
                </template>
                <p v-if="reconnect" class="text-[13px] text-ink-2">Sign in with <span class="font-semibold">{{ reconnect.email }}</span>. Its displays keep their rooms and pick up again right after.</p>

                <div class="flex flex-col gap-2.5">
                    <span class="text-[13px] font-semibold">What may Spacepad do?</span>
                    <ChoiceCard :selected="access === 'write'" @select="access = 'write'">
                        <span class="flex flex-col gap-0.5">
                            <span class="font-semibold">Read and book <span class="ml-1 text-[11px] font-semibold text-muted">Recommended</span></span>
                            <span class="text-xs text-muted">Shows what is booked and lets people book a free room from the display. Bookings are written to the calendar.</span>
                        </span>
                    </ChoiceCard>
                    <ChoiceCard :selected="access === 'read'" @select="access = 'read'">
                        <span class="flex flex-col gap-0.5">
                            <span class="font-semibold">Read only</span>
                            <span class="text-xs text-muted">Shows what is booked. Bookings made on a display do not appear in your calendar.</span>
                        </span>
                    </ChoiceCard>
                </div>
            </form>
        </div>

        <p v-else class="text-[13px] text-muted">
            No calendar provider is enabled on this instance. Ask your administrator to configure Microsoft, Google or CalDAV.
        </p>

        <template #footer>
            <Button variant="ghost" @click="$emit('close')">Cancel</Button>
            <Button v-if="picked === 'caldav'" type="submit" form="connect-caldav" :disabled="caldav?.form.processing">
                {{ caldav?.form.processing ? 'Checking the connection' : 'Connect' }}
            </Button>
            <Button v-else-if="chosen" type="submit" form="connect-source" :disabled="sending">{{ sending ? 'Opening sign-in' : `Sign in with ${chosen.title}` }}</Button>
        </template>
    </Modal>
</template>
