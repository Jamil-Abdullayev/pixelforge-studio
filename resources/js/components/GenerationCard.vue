<script setup lang="ts">
import GenerationStatusBadge from '@/components/GenerationStatusBadge.vue';
import { formatUsd } from '@/lib/money';
import type { Generation } from '@/types';
import { ImageOff, LoaderCircle } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

const props = defineProps<{ generation: Generation }>();

// Pixelforge's image URLs stop working after 24 hours. Fall back to a placeholder
// both when we know the URL has expired and when the image simply fails to load.
const imageBroken = ref(false);

watch(
    () => props.generation.image_url,
    () => (imageBroken.value = false),
);

const showImage = computed(() => props.generation.image_url && !props.generation.image_expired && !imageBroken.value);
const running = computed(() => !['succeeded', 'failed'].includes(props.generation.status));
const aspect = computed(() => props.generation.size.replace('x', ' / '));

const createdAt = computed(() => new Date(props.generation.created_at).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }));

// A plain sentence for each way a generation can fail. Every one of them is free.
const failure = computed(() => {
    switch (props.generation.error_code) {
        case 'content_policy_violation':
            return 'The prompt was rejected by the content policy.';
        case 'generation_failed':
            return 'The model could not produce an image for this prompt.';
        case 'internal_error':
            return 'Something went wrong on the provider’s side. Trying again usually works.';
        case 'provider_unavailable':
            return 'The provider had no capacity for this generation. Please try again.';
        case 'daily_limit_exceeded':
            return 'The daily generation limit has been reached. Please try again tomorrow.';
        case 'timed_out':
            return 'The provider did not finish this generation in time.';
        default:
            return props.generation.error_message ?? 'The generation failed.';
    }
});
</script>

<template>
    <article class="flex flex-col overflow-hidden rounded-xl border border-sidebar-border/70 bg-card dark:border-sidebar-border">
        <div class="relative flex items-center justify-center bg-muted" :style="{ aspectRatio: aspect }">
            <img
                v-if="showImage"
                :src="generation.image_url!"
                :alt="generation.prompt"
                class="size-full object-cover"
                loading="lazy"
                @error="imageBroken = true"
            />
            <div v-else-if="running" class="flex flex-col items-center gap-2 text-muted-foreground">
                <LoaderCircle class="size-6 animate-spin" />
                <span class="text-xs">{{ generation.status === 'pending' ? 'Waiting for a free slot' : 'Working on it' }}</span>
            </div>
            <div v-else-if="generation.status === 'failed'" class="px-6 text-center text-sm text-muted-foreground">
                {{ failure }}
            </div>
            <div v-else class="flex flex-col items-center gap-2 text-muted-foreground">
                <ImageOff class="size-6" />
                <span class="text-xs">This image is no longer available</span>
            </div>
        </div>

        <div class="flex flex-1 flex-col gap-3 p-4">
            <div class="flex items-center justify-between gap-2">
                <GenerationStatusBadge :status="generation.status" />
                <time class="text-xs text-muted-foreground" :datetime="generation.created_at">{{ createdAt }}</time>
            </div>

            <p class="line-clamp-3 text-sm" :title="generation.prompt">{{ generation.prompt }}</p>

            <p class="text-xs text-muted-foreground">
                {{ generation.size }} · {{ generation.quality }} quality
                <template v-if="generation.reference_images.length">
                    · {{ generation.reference_images.length }} reference
                    {{ generation.reference_images.length === 1 ? 'image' : 'images' }}
                </template>
            </p>

            <dl class="mt-auto grid grid-cols-2 gap-2 border-t border-sidebar-border/70 pt-3 text-sm dark:border-sidebar-border">
                <div>
                    <dt class="text-xs text-muted-foreground">Estimated</dt>
                    <dd class="tabular-nums">{{ formatUsd(generation.estimated_charge) }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-muted-foreground">Charged</dt>
                    <dd class="tabular-nums">
                        <span v-if="generation.charge" class="font-medium">{{ formatUsd(generation.charge) }}</span>
                        <span v-else-if="generation.status === 'failed'">Not charged</span>
                        <span v-else class="text-muted-foreground">When it finishes</span>
                    </dd>
                </div>
            </dl>
        </div>
    </article>
</template>
