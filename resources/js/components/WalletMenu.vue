<script setup lang="ts">
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { formatUsd } from '@/lib/money';
import type { SharedData } from '@/types';
import { router, usePage } from '@inertiajs/vue3';
import { Wallet } from 'lucide-vue-next';
import { computed } from 'vue';

const page = usePage<SharedData>();
const wallet = computed(() => page.props.wallet);
const hasHold = computed(() => !!wallet.value && /[1-9]/.test(wallet.value.held));

function buy(dollars: number) {
    router.post(route('credits.store'), { dollars }, { preserveScroll: true, preserveState: true });
}
</script>

<template>
    <DropdownMenu v-if="wallet">
        <DropdownMenuTrigger as-child>
            <Button variant="outline" size="sm" class="gap-2">
                <Wallet class="size-4" />
                <span class="tabular-nums">{{ formatUsd(wallet.available) }}</span>
                <span class="hidden text-muted-foreground sm:inline">available</span>
            </Button>
        </DropdownMenuTrigger>

        <DropdownMenuContent align="end" class="w-64">
            <DropdownMenuLabel class="font-normal">
                <dl class="grid grid-cols-2 gap-y-1 text-sm">
                    <dt class="text-muted-foreground">Balance</dt>
                    <dd class="text-right tabular-nums">{{ formatUsd(wallet.balance) }}</dd>
                    <template v-if="hasHold">
                        <dt class="text-muted-foreground">Reserved</dt>
                        <dd class="text-right tabular-nums">{{ formatUsd(wallet.held) }}</dd>
                    </template>
                    <dt class="font-medium">Available</dt>
                    <dd class="text-right font-medium tabular-nums">{{ formatUsd(wallet.available) }}</dd>
                </dl>
                <p v-if="hasHold" class="mt-2 text-xs text-muted-foreground">
                    The maximum price of each running generation is reserved until it finishes.
                </p>
            </DropdownMenuLabel>

            <DropdownMenuSeparator />
            <DropdownMenuLabel>Buy credits</DropdownMenuLabel>
            <DropdownMenuItem v-for="dollars in page.props.credit_packs" :key="dollars" @select="buy(dollars)">
                Add ${{ dollars }}.00
            </DropdownMenuItem>
            <p class="px-2 pb-2 pt-1 text-xs text-muted-foreground">Demo only: no payment is taken.</p>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
