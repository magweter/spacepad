<script setup>
// The CalDAV server details (Nextcloud, iCloud, Fastmail and the like), as used in the connect
// window. Spacepad checks the connection before it saves anything. The submit button lives in the
// window's footer: it points at this form by `formId` and reads `processing` through the ref.
import { useForm } from '@inertiajs/vue3';
import Notice from '../../../DesignSystem/Notice.vue';

const props = defineProps({
    url: { type: String, required: true },
    formId: { type: String, default: 'caldav-form' },
    // From the display setup: come back there afterwards (and to "add a display" with `adding`).
    onboarding: Boolean,
    adding: Boolean,
    // The setup step it was opened from, where a failed sign-in returns to.
    step: { type: String, default: 'calendar' },
});

const form = useForm({ url: '', username: '', password: '' });

function submit() {
    // Always says whether it came from the setup, so an earlier, unfinished setup never redirects it.
    form.transform((data) => ({ ...data, onboarding: props.onboarding ? 1 : 0, new: props.adding ? 1 : 0, step: props.step }))
        .post(props.url, { preserveScroll: true, onError: () => form.reset('password') });
}

defineExpose({ form });

const field = 'w-full rounded-[10px] border border-offline-border bg-surface px-3.5 py-2.5 text-sm focus:border-navy focus:outline-none';
</script>

<template>
    <form :id="formId" class="flex flex-col gap-4" @submit.prevent="submit">
        <Notice v-if="form.errors.connection" tone="danger" title="Could not connect">{{ form.errors.connection }}</Notice>

        <label class="flex flex-col gap-1.5">
            <span class="text-[13px] font-semibold">Server URL</span>
            <input v-model="form.url" type="url" name="url" required autocomplete="url" placeholder="https://example.com/remote.php/dav" :class="field">
            <span v-if="form.errors.url" class="text-xs text-reserved-text">{{ form.errors.url }}</span>
            <span v-else class="text-xs text-muted">The address of your CalDAV server.</span>
        </label>
        <div class="grid gap-4 sm:grid-cols-2">
            <label class="flex flex-col gap-1.5">
                <span class="text-[13px] font-semibold">Username</span>
                <input v-model="form.username" type="text" name="username" required autocomplete="username" :class="field">
                <span v-if="form.errors.username" class="text-xs text-reserved-text">{{ form.errors.username }}</span>
            </label>
            <label class="flex flex-col gap-1.5">
                <span class="text-[13px] font-semibold">Password</span>
                <input v-model="form.password" type="password" name="password" required autocomplete="current-password" :class="field">
                <span v-if="form.errors.password" class="text-xs text-reserved-text">{{ form.errors.password }}</span>
            </label>
        </div>
        <span class="-mt-2 text-xs text-muted">An app password works best, where your server offers one.</span>
    </form>
</template>
