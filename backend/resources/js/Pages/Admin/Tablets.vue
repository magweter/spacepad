<script setup>
// Admin: which app versions the paired tablets run, newest first, with how many are active.
// Tablets on an app from before the version header show as "Not reported".
import { Head } from '@inertiajs/vue3';
import PortalShell from '../../Components/PortalShell.vue';
import Card from '../../DesignSystem/Card.vue';
import Chip from '../../DesignSystem/Chip.vue';
import AdminTabs from './Partials/AdminTabs.vue';

const props = defineProps({ shell: Object, stats: Object, pendingRoadmap: Number, versions: Array, summary: Object });

const share = (n) => (props.summary.tablets ? Math.round((n / props.summary.tablets) * 100) : 0);
const figures = [
    { label: 'Paired tablets', value: props.summary.tablets },
    { label: `Active in the last ${props.summary.activeDays} days`, value: props.summary.active },
    { label: props.summary.latest ? `Active on ${props.summary.latest}` : 'Active on the newest version', value: props.summary.onLatest },
    { label: 'Active, version not reported', value: props.summary.notReported },
];

const headClass = 'border-b border-line px-4 py-2.5 text-left text-[11px] font-semibold tracking-[0.04em] text-muted uppercase';
</script>

<template>
    <Head title="Tablet apps" />

    <PortalShell :shell="shell" title="Admin" subtitle="The app version each tablet last reported. Older apps do not report one yet.">
        <div class="flex flex-col gap-6 px-6 pt-6 pb-10 md:px-10">
            <AdminTabs active="tablets" :stats="stats" :pending-roadmap="pendingRoadmap" :figures="figures" />

            <p v-if="!versions.length" class="sp-card px-6 py-8 text-center text-[13px] text-muted">No tablets are paired yet.</p>

            <Card v-else padding="none" class="overflow-x-auto">
                <table class="w-full min-w-[720px] text-[13px]">
                    <thead>
                        <tr>
                            <th :class="headClass">Version</th>
                            <th :class="headClass">Tablets</th>
                            <th :class="[headClass, 'w-[28%]']">Share</th>
                            <th :class="headClass">Active ({{ summary.activeDays }} days)</th>
                            <th :class="headClass">Workspaces</th>
                            <th :class="headClass">Last seen</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="v in versions" :key="v.version ?? 'none'" class="border-b border-line-soft last:border-b-0">
                            <td class="px-4 py-3">
                                <span class="flex items-center gap-2">
                                    <span class="font-semibold" :class="v.version ? '' : 'text-muted'">{{ v.label }}</span>
                                    <span v-if="v.build" class="text-xs text-muted">build {{ v.build }}</span>
                                    <Chip v-if="v.latest" tone="available">Newest</Chip>
                                </span>
                            </td>
                            <td class="px-4 py-3 tabular-nums">{{ v.tablets }}</td>
                            <td class="px-4 py-3">
                                <span class="flex items-center gap-2.5">
                                    <span class="h-1.5 flex-1 overflow-hidden rounded-full bg-line"><span class="block h-full bg-navy" :style="{ width: `${share(v.tablets)}%` }"></span></span>
                                    <span class="w-9 text-right text-xs text-ink-3 tabular-nums">{{ share(v.tablets) }}%</span>
                                </span>
                            </td>
                            <td class="px-4 py-3 tabular-nums">{{ v.active }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ v.workspaces }}</td>
                            <td class="px-4 py-3 whitespace-nowrap text-ink-3">{{ v.lastSeen ?? '-' }}</td>
                        </tr>
                    </tbody>
                </table>
            </Card>
        </div>
    </PortalShell>
</template>
