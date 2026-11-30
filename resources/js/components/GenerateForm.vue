<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatUsd, isLessThan } from '@/lib/money';
import type { Estimate, SharedData } from '@/types';
import { useForm, usePage } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import { LoaderCircle, Plus, Trash2 } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    sizes: string[];
    qualities: string[];
}>();

const MAX_REFERENCE_IMAGES = 4;

const page = usePage<SharedData>();

const form = useForm({
    prompt: '',
    size: props.sizes[0],
    quality: 'medium',
    reference_images: [] as string[],
});

const estimate = ref<Estimate | null>(null);
const estimateError = ref<string | null>(null);
const estimating = ref(false);

// Each request gets a number so that a slow, older answer can never overwrite a newer one.
let latestRequest = 0;

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * Ask the server what this generation would cost. The server prices it with
 * the same code that later records the charge, so the two cannot disagree.
 */
const fetchEstimate = useDebounceFn(async () => {
    const request = ++latestRequest;

    if (!form.prompt.trim()) {
        estimate.value = null;
        estimateError.value = null;
        estimating.value = false;

        return;
    }

    try {
        const response = await fetch(route('generations.estimate'), {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify(form.data()),
        });

        if (request !== latestRequest) {
            return;
        }

        if (response.ok) {
            estimate.value = await response.json();
            estimateError.value = null;
        } else {
            estimate.value = null;
            // 422: the input is not valid yet (say, a half-typed URL). Say nothing until it is.
            estimateError.value = response.status === 422 ? null : 'Prices are unavailable right now. Please try again in a moment.';
        }
    } catch {
        if (request === latestRequest) {
            estimate.value = null;
            estimateError.value = 'Could not reach the server to price this generation.';
        }
    } finally {
        if (request === latestRequest) {
            estimating.value = false;
        }
    }
}, 350);

watch(
    () => form.data(),
    () => {
        estimating.value = !!form.prompt.trim();
        fetchEstimate();
    },
    { deep: true },
);

const cannotAfford = computed(() => {
    const wallet = page.props.wallet;

    return !!estimate.value && !!wallet && isLessThan(wallet.available, estimate.value.maximum);
});

const canSubmit = computed(() => !!form.prompt.trim() && !!estimate.value && !estimating.value && !cannotAfford.value && !form.processing);

function submit() {
    form.post(route('generations.store'), {
        preserveScroll: true,
        onSuccess: () => {
            // Keep the settings, clear the prompt: the next image is usually a variation.
            form.reset('prompt');
            estimate.value = null;
        },
    });
}
</script>

<template>
    <form class="flex flex-col gap-5" @submit.prevent="submit">
        <div class="grid gap-2">
            <Label for="prompt">Prompt</Label>
            <textarea
                id="prompt"
                v-model="form.prompt"
                rows="4"
                maxlength="4000"
                placeholder="A lighthouse on a cliff at dawn, oil painting"
                class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-sm placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring"
            />
            <div class="flex justify-between text-xs text-muted-foreground">
                <InputError :message="form.errors.prompt" />
                <span class="ml-auto tabular-nums">{{ form.prompt.length }} / 4000</span>
            </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="grid gap-2">
                <Label for="size">Size</Label>
                <select
                    id="size"
                    v-model="form.size"
                    class="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring"
                >
                    <option v-for="size in sizes" :key="size" :value="size">{{ size.replace('x', ' × ') }}</option>
                </select>
                <InputError :message="form.errors.size" />
            </div>

            <div class="grid gap-2">
                <Label>Quality</Label>
                <div class="grid grid-cols-3 gap-1 rounded-md border border-input p-1">
                    <button
                        v-for="quality in qualities"
                        :key="quality"
                        type="button"
                        class="rounded px-2 py-1 text-sm capitalize transition-colors"
                        :class="form.quality === quality ? 'bg-primary text-primary-foreground' : 'hover:bg-muted'"
                        :aria-pressed="form.quality === quality"
                        @click="form.quality = quality"
                    >
                        {{ quality }}
                    </button>
                </div>
                <InputError :message="form.errors.quality" />
            </div>
        </div>

        <div class="grid gap-2">
            <div class="flex items-center justify-between">
                <Label
                    >Reference images <span class="font-normal text-muted-foreground">(optional, up to {{ MAX_REFERENCE_IMAGES }})</span></Label
                >
                <Button
                    v-if="form.reference_images.length < MAX_REFERENCE_IMAGES"
                    type="button"
                    variant="ghost"
                    size="sm"
                    @click="form.reference_images.push('')"
                >
                    <Plus class="size-4" /> Add URL
                </Button>
            </div>

            <div v-for="(_, index) in form.reference_images" :key="index" class="grid gap-1">
                <div class="flex gap-2">
                    <Input v-model="form.reference_images[index]" type="url" placeholder="https://example.com/style.png" />
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label="Remove reference image"
                        @click="form.reference_images.splice(index, 1)"
                    >
                        <Trash2 class="size-4" />
                    </Button>
                </div>
                <InputError :message="(form.errors as Record<string, string>)[`reference_images.${index}`]" />
            </div>
            <InputError :message="form.errors.reference_images" />
        </div>

        <div class="rounded-lg border border-sidebar-border/70 bg-muted/40 p-4 dark:border-sidebar-border">
            <div v-if="estimate" class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1">
                <div>
                    <span class="text-sm text-muted-foreground">Estimated price</span>
                    <span class="ml-2 text-lg font-semibold tabular-nums">{{ formatUsd(estimate.expected) }}</span>
                </div>
                <div class="text-sm text-muted-foreground">
                    at most <span class="font-medium tabular-nums text-foreground">{{ formatUsd(estimate.maximum) }}</span>
                </div>
            </div>
            <p v-else-if="estimateError" class="text-sm text-red-600 dark:text-red-400">{{ estimateError }}</p>
            <p v-else-if="estimating" class="flex items-center gap-2 text-sm text-muted-foreground">
                <LoaderCircle class="size-4 animate-spin" /> Calculating the price
            </p>
            <p v-else class="text-sm text-muted-foreground">Write a prompt to see what it will cost.</p>

            <p v-if="estimate" class="mt-2 text-xs text-muted-foreground">
                Part of the cost depends on how much the model thinks, so the exact price is known only when the image is done. You pay that exact
                price, never more than the maximum, and nothing if the generation fails.
            </p>
            <p v-if="cannotAfford" class="mt-2 text-sm text-red-600 dark:text-red-400">
                You have {{ formatUsd(page.props.wallet!.available) }} available, which does not cover the maximum price. Buy credits to continue.
            </p>
        </div>

        <div>
            <Button type="submit" :disabled="!canSubmit">
                <LoaderCircle v-if="form.processing" class="size-4 animate-spin" />
                Generate image
            </Button>
        </div>
    </form>
</template>
