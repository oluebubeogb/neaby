<script setup>
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { BadgeCheck, HandCoins, Megaphone, ShieldCheck } from 'lucide-vue-next';
import AppShell from '@/Layouts/AppShell.vue';
import SeoHead from '@/Components/SeoHead.vue';

const props = defineProps({ buyerSellerOnPlatform: Boolean, provider: String, seo: Object });
const on = ref(props.buyerSellerOnPlatform);
const saving = ref(false);

function toggle() {
    const next = !on.value;
    const msg = next
        ? 'Turn ON buyer–seller payments? Buyers will pay for items on neaby (checkout, wallet, refunds) again.'
        : 'Turn OFF buyer–seller payments? New orders will be placed without payment and buyers pay sellers directly.';
    if (!confirm(msg)) return;
    saving.value = true;
    router.post(route('admin.payments.update'), { buyer_seller_on_platform: next ? 1 : 0 }, {
        preserveScroll: true,
        onSuccess: () => (on.value = next),
        onFinish: () => (saving.value = false),
    });
}
</script>

<template>
    <SeoHead :seo="seo" />
    <AppShell title="Payments" :back="route('admin.index')">
        <div class="mx-auto grid max-w-3xl gap-4">
            <section class="surface p-5">
                <div class="flex items-start gap-4">
                    <div class="min-w-0 flex-1">
                        <h2 class="font-display text-lg font-bold text-ink-900">Process buyer–seller payments on platform</h2>
                        <p class="mt-1 text-sm text-ink-600">
                            When <b>off</b>, buyers place orders on neaby without paying here: no item checkout charge, wallet spend, escrow or refunds.
                            Order pages tell both sides to arrange payment directly (chat / WhatsApp), and sellers mark the order processing once paid.
                        </p>
                        <p class="mt-2 text-sm text-ink-600">When <b>on</b>, item orders go through the normal neaby checkout ({{ provider === 'fake' ? 'test provider' : 'Monnify' }}).</p>
                    </div>
                    <button
                        type="button"
                        role="switch"
                        :aria-checked="on"
                        aria-label="Process buyer–seller payments on platform"
                        class="relative mt-1 inline-flex h-7 w-12 shrink-0 items-center rounded-full transition"
                        :class="on ? 'bg-brand-500' : 'bg-ink-300'"
                        :disabled="saving"
                        @click="toggle"
                    >
                        <span class="inline-block h-5 w-5 rounded-full bg-white shadow transition" :class="on ? 'translate-x-6' : 'translate-x-1'" />
                    </button>
                </div>
                <div class="mt-4 inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-bold" :class="on ? 'bg-brand-50 text-brand-800' : 'bg-amber-50 text-amber-800'">
                    <ShieldCheck v-if="on" :size="14" /><HandCoins v-else :size="14" />
                    {{ on ? 'On — buyers pay on neaby' : 'Off — buyers pay sellers directly' }}
                </div>
            </section>

            <section class="surface p-5 text-sm text-ink-600">
                <h3 class="section-title mb-2">Always on neaby (not affected by this switch)</h3>
                <ul class="grid gap-1.5">
                    <li class="flex items-center gap-2"><Megaphone :size="15" class="text-brand-600" /> Promoted / sponsored listings</li>
                    <li class="flex items-center gap-2"><BadgeCheck :size="15" class="text-brand-600" /> Memberships: Seller Pro, reseller and supplier plans</li>
                    <li class="flex items-center gap-2"><ShieldCheck :size="15" class="text-brand-600" /> Other platform fees and payments already in progress</li>
                </ul>
            </section>
        </div>
    </AppShell>
</template>
