<script setup lang="ts">
import type { GenerationStatus } from '@/types';
import { Check, Clock, LoaderCircle, X } from 'lucide-vue-next';
import { computed } from 'vue';

const props = defineProps<{ status: GenerationStatus }>();

const display = computed(() => {
    switch (props.status) {
        case 'pending':
            return {
                label: 'Waiting for a free slot',
                icon: Clock,
                spin: false,
                class: 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200',
            };
        case 'queued':
            return { label: 'Queued', icon: Clock, spin: false, class: 'bg-sky-100 text-sky-900 dark:bg-sky-950 dark:text-sky-200' };
        case 'processing':
            return {
                label: 'Generating',
                icon: LoaderCircle,
                spin: true,
                class: 'bg-indigo-100 text-indigo-900 dark:bg-indigo-950 dark:text-indigo-200',
            };
        case 'succeeded':
            return { label: 'Done', icon: Check, spin: false, class: 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200' };
        default:
            return { label: 'Failed', icon: X, spin: false, class: 'bg-red-100 text-red-900 dark:bg-red-950 dark:text-red-200' };
    }
});
</script>

<template>
    <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium" :class="display.class">
        <component :is="display.icon" class="size-3" :class="{ 'animate-spin': display.spin }" />
        {{ display.label }}
    </span>
</template>
