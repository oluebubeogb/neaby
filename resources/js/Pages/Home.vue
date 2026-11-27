<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { Compass, Loader2, Maximize2, Sparkles } from 'lucide-vue-next';
import ImmersiveViewer from '@/Components/ImmersiveViewer.vue';
import Tip from '@/Components/Tip.vue';
import AppShell from '@/Layouts/AppShell.vue';
import SeoHead from '@/Components/SeoHead.vue';
import AppIcon from '@/Components/AppIcon.vue';
import ProductGrid from '@/Components/ProductGrid.vue';
import StoreChip from '@/Components/StoreChip.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { autoLocate } from '@/composables/location';

const props = defineProps({
    feed: Array,
    page: Number,
    hasMore: Boolean,
    personalised: Boolean,
    nearby: Boolean,
    activeCategory: String,
    spotlightStores: Array,
    seo: Object,
});

const loading = ref(false);
const sentinel = ref(null);
let observer;

function loadMore() {
    if (loading.value || !props.hasMore) return;
    loading.value = true;
    router.reload({
        data: { page: props.page + 1, category: props.activeCategory || undefined },
        only: ['feed', 'page', 'hasMore'],
        preserveUrl: true,
        onFinish: () => (loading.value = false),
    });
}

function pickCategory(slug) {
    // Stay on whichever entry point we're on: `/` and `/home` are the same feed.
    const base = route().current('home') ? route('home') : route('landing');
    router.get(base, slug ? { category: slug } : {}, { preserveScroll: false, reset: ['feed'] });
}

const page = usePage();

onMounted(() => {
    // No "Near me" control on the feed: when location is on, nearby items show automatically.
    autoLocate(page.props.near);
    observer = new IntersectionObserver((entries) => entries[0]?.isIntersecting && loadMore(), { rootMargin: '600px' });
    if (sentinel.value) observer.observe(sentinel.value);
});
onBeforeUnmount(() => observer?.disconnect());

const immersive = ref(false);
</script>

<template>
    <SeoHead :seo="seo" />
    <AppShell wide guest-avatar>
        <!-- Mobile: immersive view sits right beside the profile picture (or the sign-in avatar). -->
        <template #mobile-beside-avatar>
            <button
                v-if="feed.length"
                type="button"
                class="flex h-8 w-8 items-center justify-center rounded-full bg-ink-900 text-white shadow-lift transition active:scale-95"
                aria-label="Open For you in immersive view"
                @click="immersive = true"
            >
                <Maximize2 :size="15" />
            </button>
        </template>

        <!-- 1 · For you -->
        <section class="mb-4 md:mb-5">
            <h1 class="flex items-center font-display text-xl font-extrabold tracking-tight text-ink-900 md:text-[1.375rem]">
                For you
                <span class="ml-2 inline-flex items-center gap-1 rounded-full bg-brand-50 px-2 py-0.5 align-middle text-xs font-semibold text-brand-700"><Sparkles :size="12" /> AI tuned for you</span>
                <Tip v-if="feed.length" label="Immersive view" side="right" class="hidden md:inline-flex">
                    <button class="ml-2 hidden h-8 w-8 items-center justify-center rounded-full bg-ink-900 text-white shadow-lift transition hover:bg-ink-800 md:flex" aria-label="Open For you in immersive view" @click="immersive = true"><Maximize2 :size="15" /></button>
                </Tip>
            </h1>
        </section>

        <!-- 2 · Stores card (no heading) -->
        <section v-if="spotlightStores?.length && !activeCategory" class="mb-4 md:mb-5" aria-label="Stores">
            <div class="no-scrollbar -mx-3 flex gap-3 overflow-x-auto px-3 pb-2 sm:-mx-4 sm:px-4 md:mx-0 md:px-0">
                <StoreChip v-for="s in spotlightStores" :key="s.id" :store="s" />
            </div>
        </section>

        <!-- 3 · Category stripes -->
        <section class="mb-5 md:mb-7" aria-label="Categories">
            <div class="no-scrollbar -mx-3 flex gap-2 overflow-x-auto px-3 pb-1 sm:-mx-4 sm:px-4 md:mx-0 md:px-0">
                <button class="chip" :class="!activeCategory && 'chip-active'" @click="pickCategory(null)"><Compass :size="15" /> All</button>
                <button
                    v-for="c in $page.props.categories"
                    :key="c.id"
                    class="chip"
                    :class="activeCategory === c.slug && 'chip-active'"
                    @click="pickCategory(c.slug)"
                >
                    <AppIcon :name="c.icon" :size="15" :style="activeCategory === c.slug ? {} : { color: c.accent }" />
                    {{ c.name }}
                </button>
            </div>
        </section>

        <!-- 4 · Items -->
        <ProductGrid v-if="feed.length" :products="feed" />
        <EmptyState v-else title="Nothing here yet" body="Be the first to list something in this corner of neaby.">
            <template #icon><Compass :size="28" /></template>
            <Link :href="route('sell.products.create')" class="btn-primary">List an item</Link>
        </EmptyState>

        <ImmersiveViewer :show="immersive" :items="feed" title="For you" @close="immersive = false" @end="loadMore" />

        <div ref="sentinel" class="flex h-20 items-center justify-center">
            <Loader2 v-if="loading" :size="22" class="animate-spin text-brand-500" />
            <button v-else-if="hasMore" class="btn-ghost" @click="loadMore">Load more</button>
            <span v-else-if="feed.length > 12" class="text-sm text-ink-400">You're all caught up ✨</span>
        </div>
    </AppShell>
</template>
