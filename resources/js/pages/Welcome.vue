<script setup lang="ts">
import { Button } from '@/components/ui/button';
import type { SharedData } from '@/types';
import { Head, Link, usePage } from '@inertiajs/vue3';

const page = usePage<SharedData>();
</script>

<template>
    <Head title="Welcome" />

    <main class="flex min-h-screen flex-col items-center justify-center gap-6 bg-background p-6 text-center text-foreground">
        <h1 class="text-3xl font-semibold tracking-tight">Pixelforge Studio</h1>
        <p class="max-w-md text-muted-foreground">
            Generate images from a prompt and see exactly what each one costs: an estimate before you submit, the exact price when it is done.
        </p>

        <div class="flex gap-3">
            <Button v-if="page.props.auth.user" as-child>
                <Link :href="route('generations.index')">Open the studio</Link>
            </Button>
            <template v-else>
                <Button as-child>
                    <Link :href="route('register')">Create an account</Link>
                </Button>
                <Button variant="outline" as-child>
                    <Link :href="route('login')">Log in</Link>
                </Button>
            </template>
        </div>
    </main>
</template>
