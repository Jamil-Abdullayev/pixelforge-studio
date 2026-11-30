<script setup lang="ts">
import GenerateForm from '@/components/GenerateForm.vue';
import GenerationCard from '@/components/GenerationCard.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import type { BreadcrumbItem, Generation, Paginated } from '@/types';
import { Head, Link, usePoll } from '@inertiajs/vue3';
import { computed, watch } from 'vue';

const props = defineProps<{
    generations: Paginated<Generation>;
    options: { sizes: string[]; qualities: string[] };
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Generate', href: '/generations' }];

const hasRunning = computed(() => props.generations.data.some((generation) => !['succeeded', 'failed'].includes(generation.status)));

// Live status: while anything is still running, re-fetch just the list and the
// wallet every two seconds. Polling stops by itself once everything has finished.
const { start, stop } = usePoll(2000, { only: ['generations', 'wallet'] }, { autoStart: false });

watch(hasRunning, (running) => (running ? start() : stop()), { immediate: true });
</script>

<template>
    <Head title="Generate" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto flex w-full max-w-6xl flex-col gap-10 p-4 md:p-6">
            <section class="max-w-2xl">
                <Heading title="Generate an image" description="Describe what you want. You see the price before you submit." />
                <GenerateForm :sizes="options.sizes" :qualities="options.qualities" />
            </section>

            <section>
                <Heading
                    title="Your generations"
                    :description="generations.meta.total ? `${generations.meta.total} in total, newest first.` : undefined"
                />

                <p
                    v-if="!generations.data.length"
                    class="rounded-xl border border-dashed border-sidebar-border p-10 text-center text-sm text-muted-foreground"
                >
                    Nothing here yet. Your images will appear here as soon as you generate one.
                </p>

                <div v-else class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <GenerationCard v-for="generation in generations.data" :key="generation.id" :generation="generation" />
                </div>

                <nav v-if="generations.meta.last_page > 1" class="mt-6 flex items-center justify-between">
                    <Button variant="outline" size="sm" as-child :class="{ 'pointer-events-none opacity-50': !generations.links.prev }">
                        <Link :href="generations.links.prev ?? '#'" preserve-scroll>Newer</Link>
                    </Button>
                    <span class="text-sm text-muted-foreground">Page {{ generations.meta.current_page }} of {{ generations.meta.last_page }}</span>
                    <Button variant="outline" size="sm" as-child :class="{ 'pointer-events-none opacity-50': !generations.links.next }">
                        <Link :href="generations.links.next ?? '#'" preserve-scroll>Older</Link>
                    </Button>
                </nav>
            </section>
        </div>
    </AppLayout>
</template>
