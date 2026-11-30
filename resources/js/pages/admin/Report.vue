<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatUsd } from '@/lib/money';
import type { BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import { Check, TriangleAlert } from 'lucide-vue-next';
import { reactive } from 'vue';

interface Totals {
    generations: number;
    charged: string;
    provider_cost: string;
    profit: string;
}

interface Day extends Totals {
    date: string;
    reported_provider_cost: string | null;
    matches_pixelforge: boolean | null;
    users: (Totals & { name: string; email: string })[];
}

const props = defineProps<{
    filters: { from: string; to: string };
    days: Day[];
    totals: Totals;
    pixelforge_available: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Admin report', href: '/admin/report' }];

const filters = reactive({ ...props.filters });

function apply() {
    router.get(route('admin.report'), filters, { preserveState: true, preserveScroll: true });
}
</script>

<template>
    <Head title="Admin report" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 md:p-6">
            <Heading
                title="Spend, cost and profit"
                description="Per UTC day and per user. A generation counts on the day it completed, the same rule Pixelforge uses for its usage report."
            />

            <form class="flex flex-wrap items-end gap-3" @submit.prevent="apply">
                <div class="grid gap-1">
                    <Label for="from">From</Label>
                    <Input id="from" v-model="filters.from" type="date" :max="filters.to" />
                </div>
                <div class="grid gap-1">
                    <Label for="to">To</Label>
                    <Input id="to" v-model="filters.to" type="date" :min="filters.from" />
                </div>
                <Button type="submit" variant="outline">Show</Button>
            </form>

            <p
                v-if="!pixelforge_available"
                class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200"
            >
                Pixelforge's usage report could not be loaded, so our provider costs are shown without the comparison. Reload to try again.
            </p>

            <dl class="grid gap-4 sm:grid-cols-4">
                <div class="rounded-xl border border-sidebar-border/70 p-4 dark:border-sidebar-border">
                    <dt class="text-xs text-muted-foreground">Generations</dt>
                    <dd class="text-xl font-semibold tabular-nums">{{ totals.generations }}</dd>
                </div>
                <div class="rounded-xl border border-sidebar-border/70 p-4 dark:border-sidebar-border">
                    <dt class="text-xs text-muted-foreground">Charged to users</dt>
                    <dd class="text-xl font-semibold tabular-nums">{{ formatUsd(totals.charged) }}</dd>
                </div>
                <div class="rounded-xl border border-sidebar-border/70 p-4 dark:border-sidebar-border">
                    <dt class="text-xs text-muted-foreground">Paid to Pixelforge</dt>
                    <dd class="text-xl font-semibold tabular-nums">{{ formatUsd(totals.provider_cost) }}</dd>
                </div>
                <div class="rounded-xl border border-sidebar-border/70 p-4 dark:border-sidebar-border">
                    <dt class="text-xs text-muted-foreground">Profit</dt>
                    <dd class="text-xl font-semibold tabular-nums">{{ formatUsd(totals.profit) }}</dd>
                </div>
            </dl>

            <div class="overflow-x-auto rounded-xl border border-sidebar-border/70 dark:border-sidebar-border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                        <tr>
                            <th class="px-4 py-2 font-medium">Day (UTC) / user</th>
                            <th class="px-4 py-2 text-right font-medium">Generations</th>
                            <th class="px-4 py-2 text-right font-medium">Charged</th>
                            <th class="px-4 py-2 text-right font-medium">Provider cost</th>
                            <th class="px-4 py-2 text-right font-medium">Profit</th>
                            <th class="px-4 py-2 text-right font-medium">Pixelforge reports</th>
                        </tr>
                    </thead>
                    <tbody v-for="day in days" :key="day.date" class="border-t border-sidebar-border/70 dark:border-sidebar-border">
                        <tr class="font-medium">
                            <td class="px-4 py-2">{{ day.date }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ day.generations }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ formatUsd(day.charged) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ formatUsd(day.provider_cost) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ formatUsd(day.profit) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                <span v-if="day.reported_provider_cost === null" class="text-muted-foreground">Unavailable</span>
                                <span
                                    v-else
                                    class="inline-flex items-center gap-1"
                                    :class="day.matches_pixelforge ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-red-400'"
                                    :title="day.matches_pixelforge ? 'Matches our records exactly' : 'Differs from our records'"
                                >
                                    {{ formatUsd(day.reported_provider_cost) }}
                                    <Check v-if="day.matches_pixelforge" class="size-4" />
                                    <TriangleAlert v-else class="size-4" />
                                </span>
                            </td>
                        </tr>
                        <tr v-for="user in day.users" :key="user.email" class="text-muted-foreground">
                            <td class="py-1.5 pl-8 pr-4">
                                {{ user.name }} <span class="text-xs">({{ user.email }})</span>
                            </td>
                            <td class="px-4 py-1.5 text-right tabular-nums">{{ user.generations }}</td>
                            <td class="px-4 py-1.5 text-right tabular-nums">{{ formatUsd(user.charged) }}</td>
                            <td class="px-4 py-1.5 text-right tabular-nums">{{ formatUsd(user.provider_cost) }}</td>
                            <td class="px-4 py-1.5 text-right tabular-nums">{{ formatUsd(user.profit) }}</td>
                            <td />
                        </tr>
                    </tbody>
                </table>
            </div>

            <p class="text-xs text-muted-foreground">
                "Pixelforge reports" comes from GET /v1/usage for this environment's API key. A green tick means it equals our own total for that day
                to the nanodollar.
            </p>
        </div>
    </AppLayout>
</template>
