<script setup>
// How a workspace gets Pro: one of five modes, the manual unit price, the end date of Pro for a
// time, the billing owner, and the plan label (only a note of what was agreed).
import { useForm } from '@inertiajs/vue3';
import Button from '../../../DesignSystem/Button.vue';
import Card from '../../../DesignSystem/Card.vue';
import Notice from '../../../DesignSystem/Notice.vue';

const props = defineProps({ billing: Object, members: Array, hasLiveSubscription: Boolean, url: String });

const modes = [
    { value: 'lemon_squeezy', label: 'Lemon Squeezy', hint: 'Pro through a subscription, or Free without one.' },
    { value: 'manual', label: 'Manually billed', hint: 'Invoiced through our own accounting. MRR is computed from usage at the unit price below.' },
    { value: 'unlimited', label: 'Unlimited', hint: 'Pro for free with no display limit, never charged and no price shown. For test accounts.' },
    { value: 'nonprofit', label: 'Non-profit', hint: `Pro for free with up to ${props.billing.nonprofitDisplays} displays. Another display asks them to upgrade to paid Pro.` },
    { value: 'granted', label: 'Pro for a time', hint: 'Pro for free until the date below, without a card. After that the workspace is on the free plan again and its extra displays pause.' },
];

// The end of Pro for a time, a number of days from today.
const pad = (n) => String(n).padStart(2, '0');
const inDays = (days) => { const d = new Date(); d.setDate(d.getDate() + days); return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`; };

// Without an owner the browser would preselect the first member, so the form does the same.
const form = useForm({
    billing_mode: props.billing.mode,
    pro_until: props.billing.proUntil ?? inDays(30),
    plan_label: props.billing.planLabel ?? '',
    manual_billing_unit_price: props.billing.unitPrice,
    billing_owner_user_id: props.billing.ownerId ?? props.members[0]?.id ?? null,
});

const submit = () => form.transform((data) => ({ ...data, plan_label: data.plan_label || null })).post(props.url, { preserveScroll: true });

const fieldClass = 'block w-full rounded-md border border-line bg-surface px-3 py-2 text-[13px] text-ink focus:border-navy focus:outline-none';
</script>

<template>
    <Card>
        <h2 class="mb-1 font-display text-base font-bold">Billing</h2>
        <p class="mb-4 text-[13px] text-muted">
            How this workspace gets Pro. Every mode other than Lemon Squeezy gives Pro without a subscription.
        </p>

        <form class="flex flex-col gap-5" @submit.prevent="submit">
            <fieldset class="flex flex-col gap-2">
                <legend class="mb-1 text-[13px] font-semibold">Billing</legend>
                <label v-for="m in modes" :key="m.value" class="flex cursor-pointer items-start gap-2.5 rounded-lg border px-3 py-2.5 text-[13px]"
                       :class="form.billing_mode === m.value ? 'border-navy bg-surface-raised' : 'border-line hover:bg-surface-raised'">
                    <input v-model="form.billing_mode" type="radio" name="billing_mode" :value="m.value" class="mt-0.5 accent-navy">
                    <span>
                        <span class="font-semibold">{{ m.label }}</span>
                        <span class="block text-xs text-muted">{{ m.hint }}</span>
                    </span>
                </label>
                <span v-if="form.errors.billing_mode" class="text-xs text-reserved-text">{{ form.errors.billing_mode }}</span>
            </fieldset>

            <div v-if="form.billing_mode === 'granted'">
                <label for="pro_until" class="mb-1 block text-[13px] font-semibold">Pro until</label>
                <div class="flex flex-wrap items-center gap-2">
                    <input id="pro_until" v-model="form.pro_until" type="date" name="pro_until" :class="[fieldClass, 'max-w-[180px]']">
                    <button v-for="d in [14, 30, 90]" :key="d" type="button" class="rounded-md border border-line bg-surface px-2.5 py-1.5 text-xs font-semibold text-ink-2 hover:bg-surface-raised" @click="form.pro_until = inDays(d)">{{ d }} days</button>
                </div>
                <p class="mt-1 text-xs" :class="billing.proEnded && form.pro_until === billing.proUntil ? 'text-reserved-text' : 'text-muted'">
                    {{ billing.proEnded && form.pro_until === billing.proUntil ? 'This date has passed, so the workspace is on the free plan.' : 'Pro ends at the end of this day.' }}
                </p>
                <span v-if="form.errors.pro_until" class="mt-1 block text-xs text-reserved-text">{{ form.errors.pro_until }}</span>
            </div>

            <Notice v-if="hasLiveSubscription && form.billing_mode !== 'lemon_squeezy'" tone="warning">
                This workspace still has a running Lemon Squeezy subscription. Changing the billing here does not stop it: cancel it in Lemon Squeezy too.
            </Notice>

            <div>
                <label for="manual_billing_unit_price" class="mb-1 block text-[13px] font-semibold">Monthly price per unit</label>
                <div class="relative max-w-xs">
                    <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-[13px] text-muted">$</span>
                    <input id="manual_billing_unit_price" v-model="form.manual_billing_unit_price" type="number" step="0.01" min="0"
                           name="manual_billing_unit_price" :placeholder="billing.globalUnitPrice ?? '0.00'" :class="[fieldClass, 'pl-7']">
                </div>
                <p class="mt-1 text-xs text-muted">
                    Only used when manually billed. Leave empty to use the global default ({{ billing.globalUnitPriceFormatted }}
                    from <code>UNIT_PRICE</code>).
                    Effective MRR: {{ billing.effectiveUnitPrice }} &times; {{ billing.billableUnits }} {{ billing.unitsLabel }} = {{ billing.effectiveMrr }}.
                </p>
                <span v-if="form.errors.manual_billing_unit_price" class="mt-1 block text-xs text-reserved-text">{{ form.errors.manual_billing_unit_price }}</span>
            </div>

            <div>
                <label for="billing_owner_user_id" class="mb-1 block text-[13px] font-semibold">Billing owner</label>
                <select id="billing_owner_user_id" v-model="form.billing_owner_user_id" name="billing_owner_user_id" :class="[fieldClass, 'max-w-xs']">
                    <option v-for="m in members" :key="m.id" :value="m.id">{{ m.name }} ({{ m.email }})</option>
                </select>
                <p class="mt-1 text-xs text-muted">Who Lemon Squeezy invoices, and who we contact about it.</p>
                <span v-if="form.errors.billing_owner_user_id" class="mt-1 block text-xs text-reserved-text">{{ form.errors.billing_owner_user_id }}</span>
            </div>

            <div>
                <label for="plan_label" class="mb-1 block text-[13px] font-semibold">Agreed plan</label>
                <select id="plan_label" v-model="form.plan_label" name="plan_label" :class="[fieldClass, 'max-w-xs']">
                    <option value="">No label</option>
                    <option v-for="p in billing.planLabels" :key="p.value" :value="p.value">{{ p.label }}</option>
                </select>
                <p class="mt-1 text-xs text-muted">Only a label for admins, to note what was agreed. It changes nothing for the workspace.</p>
                <span v-if="form.errors.plan_label" class="mt-1 block text-xs text-reserved-text">{{ form.errors.plan_label }}</span>
            </div>

            <div>
                <Button type="submit" :disabled="form.processing">Save billing settings</Button>
            </div>
        </form>
    </Card>
</template>
