<script setup>
/**
 * Hover / focus label. Wrap any icon-only control: <Tip label="Share"><button…/></Tip>
 * The label is display:none until shown (not just opacity-0): an invisible but laid-out
 * label near the right edge widened the page on phones (blank strip on the right, and a
 * wider layout viewport that pushed the fixed bottom nav off-screen). Touch screens never
 * show it (no hover; a tap would otherwise leave it stuck open).
 */
const props = defineProps({
    label: { type: String, required: true },
    side: { type: String, default: 'top' }, // top | bottom | left | right
    wide: { type: Boolean, default: false },
    dark: { type: Boolean, default: false },
});
const pos = {
    top: 'bottom-[calc(100%+8px)] left-1/2 -translate-x-1/2',
    bottom: 'top-[calc(100%+8px)] left-1/2 -translate-x-1/2',
    left: 'right-[calc(100%+10px)] top-1/2 -translate-y-1/2',
    right: 'left-[calc(100%+10px)] top-1/2 -translate-y-1/2',
};
</script>

<template>
    <span class="group/tip relative inline-flex">
        <slot />
        <span
            role="tooltip"
            class="pointer-events-none absolute z-50 hidden rounded-lg px-2.5 py-1 text-[11.5px] font-semibold leading-snug shadow-lift backdrop-blur group-focus-within/tip:block [@media(hover:hover)]:group-hover/tip:block [@media(hover:none)]:!hidden"
            :class="[pos[side], wide ? 'w-56 whitespace-normal text-left font-medium' : 'whitespace-nowrap', dark ? 'bg-white/95 text-ink-900' : 'bg-ink-900/90 text-white']"
        >{{ label }}</span>
    </span>
</template>
