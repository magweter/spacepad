<script setup>
// Customize one display: how it looks and behaves. The profile it follows, then each settings
// section, saved on its own. A section with a linked profile either follows that profile or holds
// its own values; saving a section is what gives it its own values, and "Follow profile" drops
// them again. The tablet preview follows the form as you edit.
//
// The display's details (names, location, seats, calendar) are not fields here: they are shown for
// reference and change in the same Edit details window the Displays page opens, so every setting
// has exactly one place.
import { computed, reactive, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PortalShell from '../../Components/PortalShell.vue';
import Button from '../../DesignSystem/Button.vue';
import Chip from '../../DesignSystem/Chip.vue';
import Modal from '../../DesignSystem/Modal.vue';
import Notice from '../../DesignSystem/Notice.vue';
import StatusBadge from '../../DesignSystem/StatusBadge.vue';
import SectionCard from './Partials/SectionCard.vue';
import SectionNav from './Partials/SectionNav.vue';
import FieldRow from './Partials/FieldRow.vue';
import TabletPreview from './Partials/TabletPreview.vue';
import BehaviorFields from './Partials/BehaviorFields.vue';
import DisplayFields from './Partials/DisplayFields.vue';
import TextsFields from './Partials/TextsFields.vue';
import BrandingFields from './Partials/BrandingFields.vue';
import AdvertisementFields from './Partials/AdvertisementFields.vue';
import Icon from '../../Components/Icon.vue';
import EditDisplayModal from '../Displays/Partials/EditDisplayModal.vue';
import { inputClass, keysFor, uploadFields } from './Partials/fields';
import { usePreviewImages } from './Partials/useSettingsPreview';

const props = defineProps({
    shell: Object, display: Object, edit: Object, profiles: Array, profile: Object, sections: Object, values: Object, images: Object, options: Object, urls: Object,
});

const fields = { behavior: BehaviorFields, display: DisplayFields, texts: TextsFields, branding: BrandingFields, advertisement: AdvertisementFields };

// Each section's fields get only the props they declare.
function fieldProps(key) {
    const base = { form: forms[key] };
    if (key === 'display') return { ...base, hasProfile: !!props.profile };
    if (key === 'texts') return { ...base, fallback: props.profile ? "the profile's text, or the built-in one" : 'the built-in text' };
    if (key === 'branding') return { ...base, images: props.images, options: props.options, inheritedFrom: props.profile?.name };
    if (key === 'advertisement') return { ...base, images: props.images, inheritedFrom: props.profile?.name };
    return base;
}

// One form per section, holding only that section's keys (plus its uploads).
const initial = (section) => ({
    ...Object.fromEntries(keysFor(section, props.options).map((k) => [k, props.values[k]])),
    ...(uploadFields[section] || {}),
});
const forms = reactive(Object.fromEntries(Object.keys(props.sections).map((key) => [key, useForm(initial(key))])));

// After a save or reset the page comes back with fresh values: start the section over from them.
function refresh(keys) {
    keys.forEach((key) => { forms[key].defaults(initial(key)); forms[key].reset(); });
}

function save(key) {
    forms[key]
        .transform((data) => ({ ...data, _method: 'put' }))
        .post(props.sections[key].update, { forceFormData: true, preserveScroll: true, onSuccess: () => refresh([key]) });
}

const resetting = ref(null);
function followProfile(key) {
    resetting.value = key;
    router.post(props.sections[key].reset, {}, { preserveScroll: true, onSuccess: () => refresh([key]), onFinish: () => { resetting.value = null; } });
}

const confirmReset = ref(false);
const resettingAll = ref(false);
function resetAll() {
    resettingAll.value = true;
    router.post(props.urls.resetToProfile, {}, {
        preserveScroll: true,
        onSuccess: () => { confirmReset.value = false; refresh(Object.keys(forms)); },
        onFinish: () => { resettingAll.value = false; },
    });
}

// The Edit details window, opened from the Details card. Saving reloads the page with the new
// names, so the preview picks them up.
const editing = ref(null);

// Which profile this display follows. Changing it saves straight away: sections with their own
// values keep them, the rest follow the new profile (or, without one, the defaults).
const profileForm = useForm({ display_profile_id: props.profile?.id ?? '' });
const profileChanged = computed(() => String(profileForm.display_profile_id || '') !== String(props.profile?.id ?? ''));
function saveProfile() {
    profileForm
        .transform((d) => ({ display_profile_id: d.display_profile_id || null }))
        .put(props.urls.profile, { preserveScroll: true, onSuccess: () => { profileForm.defaults({ display_profile_id: props.profile?.id ?? '' }); refresh(Object.keys(forms)); } });
}

// The line under the room name on the tablet, as the app joins it.
const subline = computed(() => {
    const capacity = Number(props.display.capacity);
    const seats = capacity > 0 ? `${capacity} ${capacity === 1 ? 'seat' : 'seats'}` : null;
    return [String(props.display.location || '').trim(), seats].filter(Boolean).join(', ');
});

// Everything the preview needs, straight from the forms.
const settings = computed(() => Object.assign({}, props.values, ...Object.values(forms).map((f) => f.data())));
const preview = usePreviewImages(forms.branding, forms.advertisement, () => props.images, () => props.options);

const ownSections = computed(() => Object.values(props.sections).filter((s) => !s.follows).length);
const chip = computed(() => {
    if (!props.profile) return 'No profile';
    if (!ownSections.value) return `Profile: ${props.profile.name}`;
    return `Profile: ${props.profile.name}, ${ownSections.value} ${ownSections.value === 1 ? 'section' : 'sections'} its own`;
});

const nav = computed(() => [
    { id: 'details', label: 'Details' },
    ...(props.urls.profile ? [{ id: 'profile', label: 'Profile', note: profileChanged.value ? 'Unsaved' : null }] : []),
    ...Object.entries(props.sections).map(([key, s]) => ({ id: key, label: s.label, note: forms[key].isDirty ? 'Unsaved' : null })),
]);

const status = computed(() => {
    if (!props.display.device) return { tone: 'offline', word: 'No tablet' };
    return props.display.device.online ? { tone: 'available', word: 'Online' } : { tone: 'offline', word: 'Offline' };
});
// Save this display's settings as a new profile that it then follows.
const saveAsProfile = ref(false);
const newProfileForm = useForm({ name: '' });
function openSaveAsProfile() {
    newProfileForm.reset();
    newProfileForm.clearErrors();
    newProfileForm.name = `${props.display.name} settings`;
    saveAsProfile.value = true;
}
function createProfile() {
    newProfileForm.post(props.urls.saveAsProfile, {
        preserveScroll: true,
        onSuccess: () => { saveAsProfile.value = false; refresh(Object.keys(forms)); },
    });
}

const errorBag = computed(() => Object.values(forms).map((f) => f.errors.error).find(Boolean));
</script>

<template>
    <Head :title="`Configure ${display.name}`" />

    <PortalShell :shell="shell">
        <header class="flex flex-wrap items-center gap-x-4 gap-y-2 px-6 pt-7 md:px-10 md:pt-9">
            <Link :href="urls.back" class="inline-flex items-center gap-2 text-[13px] font-semibold text-ink-3 hover:text-navy">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6" /></svg>Displays
            </Link>
            <span class="text-offline-border" aria-hidden="true">/</span>
            <h1 class="text-base font-semibold">{{ display.name }}</h1>
            <Chip :tone="profile ? 'navy' : 'neutral'">{{ chip }}</Chip>
            <span class="flex-1"></span>
            <Button v-if="profile?.deviates" variant="secondary" size="sm" @click="confirmReset = true">Reset to profile</Button>
            <Button v-if="urls.saveAsProfile" variant="secondary" size="sm" @click="openSaveAsProfile">Save as profile</Button>
        </header>

        <div class="flex flex-col gap-6 px-6 pt-6 pb-10 md:px-10">
            <Notice v-if="errorBag" tone="danger" :title="errorBag" />

            <div class="flex flex-wrap items-start gap-7">
                <SectionNav :items="nav" />

                <div class="flex max-w-[600px] min-w-0 flex-[1_1_380px] flex-col gap-5">
                    <SectionCard id="details" title="Details" description="The names of this display, where the room is and which calendar it shows.">
                        <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-[13px] sm:grid-cols-2">
                            <div class="flex flex-col gap-0.5"><dt class="text-muted">Name in the portal</dt><dd class="truncate font-medium">{{ display.name }}</dd></div>
                            <div class="flex flex-col gap-0.5"><dt class="text-muted">Room name on the tablet</dt><dd class="truncate font-medium">{{ display.roomName || '-' }}</dd></div>
                            <div class="flex flex-col gap-0.5"><dt class="text-muted">Location and seats</dt><dd class="truncate font-medium">{{ subline || '-' }}</dd></div>
                            <div class="flex flex-col gap-0.5"><dt class="text-muted">Calendar</dt><dd class="truncate font-medium">{{ display.calendar || '-' }}</dd></div>
                        </dl>
                        <template #footer>
                            <Button variant="secondary" size="sm" @click="editing = edit"><Icon name="pencil" :size="14" />Edit details</Button>
                        </template>
                    </SectionCard>
                    <SectionCard v-if="urls.profile" id="profile" title="Profile" description="Where the settings below come from. A profile keeps many displays in step.">
                        <FieldRow label="Follows" for="display_profile_id"
                                  :help="profiles.length ? 'Sections with their own settings keep them. The rest follow the profile, or the defaults without one.' : 'There are no profiles yet. Save these settings as one to give other displays the same look.'">
                            <select id="display_profile_id" v-model="profileForm.display_profile_id" :class="inputClass">
                                <option value="">No profile</option>
                                <option v-for="p in profiles" :key="p.id" :value="p.id">{{ p.name }}</option>
                            </select>
                        </FieldRow>
                        <template #footer>
                            <Link v-if="profile && !profileChanged" :href="profile.editUrl" class="mr-auto text-xs font-semibold text-navy hover:underline">Edit {{ profile.name }}</Link>
                            <button v-if="!profiles.length && urls.saveAsProfile" type="button" class="mr-auto text-xs font-semibold text-navy hover:underline" @click="openSaveAsProfile">Save these settings as a profile</button>
                            <Button v-if="profileChanged" variant="ghost" size="sm" @click="profileForm.reset()">Discard</Button>
                            <Button size="sm" :disabled="profileForm.processing || !profileChanged" @click="saveProfile">Save profile</Button>
                        </template>
                    </SectionCard>
                    <SectionCard v-for="(section, key) in sections" :id="key" :key="key" :title="section.label" :description="section.description">
                        <template v-if="profile" #state>
                            <Chip v-if="section.follows" tone="available">Follows profile</Chip>
                            <template v-else>
                                <Chip tone="amber">Own settings</Chip>
                                <Button variant="ghost" size="sm" :disabled="resetting === key" @click="followProfile(key)">Follow profile</Button>
                            </template>
                        </template>

                        <component :is="fields[key]" v-bind="fieldProps(key)" />

                        <template #footer>
                            <span v-if="profile && section.follows" class="mr-auto text-xs text-muted">Saving gives this section its own values; the rest keeps following {{ profile.name }}.</span>
                            <span v-if="forms[key].recentlySuccessful" class="text-xs font-medium text-available-text">Saved</span>
                            <Button v-if="forms[key].isDirty" variant="ghost" size="sm" @click="forms[key].reset()">Discard</Button>
                            <Button size="sm" :disabled="forms[key].processing || !forms[key].isDirty" @click="save(key)">Save {{ section.label.toLowerCase() }}</Button>
                        </template>
                    </SectionCard>
                </div>

                <aside aria-label="Live preview" class="sticky top-6 flex max-w-[640px] min-w-0 flex-[1_1_420px] flex-col gap-3.5">
                    <TabletPreview :settings="settings" :room="display.roomName || display.name" :subline="subline"
                                   :logo="preview.logo.value" :background="preview.background.value" :advertisement="preview.advertisement.value" />

                    <div class="sp-card flex flex-col gap-2 px-[18px] py-3.5 text-[13px]">
                        <div class="flex items-center justify-between gap-3">
                            <span class="text-muted">Tablet</span>
                            <span class="flex items-center gap-2 font-medium">
                                <span v-if="display.device" class="truncate">{{ display.device.name }}</span>
                                <StatusBadge :status="status.tone">{{ status.word }}</StatusBadge>
                            </span>
                        </div>
                        <div v-if="display.device?.lastSeen" class="flex justify-between gap-3"><span class="text-muted">Last seen</span><span class="font-medium">{{ display.device.lastSeen }}</span></div>
                        <div class="flex justify-between gap-3"><span class="text-muted">Status</span><span class="font-medium">{{ display.statusLabel || '-' }}</span></div>
                        <div class="flex justify-between gap-3"><span class="text-muted">Last sync</span><span class="font-medium">{{ display.lastSync || 'Never' }}</span></div>
                        <p class="border-t border-line-soft pt-2 text-xs text-muted">Saved changes reach the tablet within a minute.</p>
                    </div>
                </aside>
            </div>
        </div>

        <Modal :open="confirmReset" title="Reset every section to the profile?" @close="confirmReset = false">
            <p class="text-ink-2">All settings this display holds on its own are removed, and it follows {{ profile?.name }} again in every section.</p>
            <template #footer>
                <Button variant="secondary" @click="confirmReset = false">Cancel</Button>
                <Button variant="danger" :disabled="resettingAll" @click="resetAll">Reset to profile</Button>
            </template>
        </Modal>
        <Modal :open="saveAsProfile" title="Save as profile" @close="saveAsProfile = false">
            <form id="save-as-profile" class="flex flex-col gap-3" @submit.prevent="createProfile">
                <p class="text-[13px] text-ink-2">A new profile gets all settings of {{ display.name }}, including its logo and background. This display then follows the profile, so you can give other displays the same settings in one go.</p>
                <FieldRow label="Profile name" for="profile_name" :error="newProfileForm.errors.name">
                    <input id="profile_name" v-model="newProfileForm.name" type="text" maxlength="255" required :class="inputClass">
                </FieldRow>
            </form>
            <template #footer>
                <Button variant="secondary" @click="saveAsProfile = false">Cancel</Button>
                <Button type="submit" form="save-as-profile" :disabled="newProfileForm.processing || !newProfileForm.name.trim()">Create profile</Button>
            </template>
        </Modal>
        <EditDisplayModal :edit="editing" @close="editing = null" />
    </PortalShell>
</template>
