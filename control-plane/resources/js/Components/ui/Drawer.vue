<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';

/**
 * A panel that slides over the right of the page, over a dimmed backdrop:
 *   <Drawer :open="open" title="Firewall" note="Rules are rebuilt each time." @close="open = false">
 *     body…
 *     <template #footer>…buttons…</template>
 *   </Drawer>
 * #tabs sits under the title. `expandable` adds a Full screen button that makes the drawer cover the whole
 * screen, and back; `wide` starts it wider. Escape leaves full screen first, then closes.
 * Its left edge drags to make it wider or narrower (arrow keys on the focused edge do the same; a double-click goes
 * back to the starting width). The width lasts while the page is open.
 */
const props = defineProps({ open: Boolean, title: String, note: String, wide: Boolean, expandable: Boolean });
const emit = defineEmits(['close']);
const full = ref(false);
// The width the left edge was dragged to, in pixels; null for the starting width.
const width = ref(null);
const MIN_WIDTH = 360;
const clampWidth = (px) => Math.round(Math.min(window.innerWidth - 24, Math.max(MIN_WIDTH, px)));

function startResize(e) {
    e.preventDefault();
    const select = document.body.style.userSelect;
    document.body.style.userSelect = 'none';
    // The drawer sits 12px from the right edge, so its width is the distance from the pointer to there.
    const move = (ev) => { width.value = clampWidth(window.innerWidth - 12 - ev.clientX); };
    const stop = () => {
        window.removeEventListener('pointermove', move);
        window.removeEventListener('pointerup', stop);
        document.body.style.userSelect = select;
    };
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', stop);
}

function resizeByKey(e, aside) {
    const step = e.key === 'ArrowLeft' ? 40 : e.key === 'ArrowRight' ? -40 : 0;
    if (step !== 0) {
        e.preventDefault();
        width.value = clampWidth((width.value ?? aside.offsetWidth) + step);
    }
}

watch(() => props.open, (now) => {
    if (!now) {
        full.value = false;
    }
});

function key(e) {
    if (e.key !== 'Escape' || !props.open) {
        return;
    }
    if (full.value) {
        full.value = false;
    } else {
        emit('close');
    }
}
document.addEventListener('keydown', key);
onBeforeUnmount(() => document.removeEventListener('keydown', key));
</script>

<template>
  <Teleport to="body">
    <div v-if="open" class="fixed inset-0 z-[60] bg-black/55" aria-hidden="true" @click="emit('close')"></div>
    <aside
      v-if="open"
      ref="aside"
      class="fixed z-[61] flex flex-col border border-line bg-panel shadow-panel"
      :class="full ? 'inset-0 rounded-none border-0' : ['top-3 right-3 bottom-3 max-w-[calc(100vw-24px)] rounded-[18px]', wide ? 'w-[760px]' : 'w-[480px]']"
      :style="!full && width ? { width: `${width}px` } : null"
      role="dialog" aria-modal="true" :aria-label="title"
    >
      <div
        v-if="!full"
        class="group absolute inset-y-0 -left-1.5 z-10 flex w-3 cursor-ew-resize touch-none items-center justify-center outline-none"
        role="separator" aria-orientation="vertical" aria-label="Drag to make the panel wider or narrower" tabindex="0"
        @pointerdown="startResize" @dblclick="width = null" @keydown="resizeByKey($event, $refs.aside)"
      ><span class="h-10 w-1 rounded-full bg-line opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100"></span></div>
      <header class="flex flex-none items-start gap-3 px-6 pt-5">
        <div class="min-w-0 flex-1">
          <h2 class="m-0 font-display text-[21px] leading-tight font-semibold text-ink-strong">{{ title }}</h2>
          <p v-if="note" class="m-0 mt-0.5 text-[13px] text-faint">{{ note }}</p>
        </div>
        <button v-if="expandable" type="button" class="min-h-[34px] cursor-pointer rounded-[10px] border border-line bg-raised px-3 text-[13px] text-ink hover:border-line-control" @click="full = !full">{{ full ? '⤡ Narrow' : '⤢ Full screen' }}</button>
        <button type="button" class="size-[34px] cursor-pointer rounded-[10px] border border-line bg-raised text-lg leading-none text-muted hover:border-line-control hover:text-ink" aria-label="Close" @click="emit('close')">&times;</button>
      </header>
      <div v-if="$slots.tabs" class="flex-none px-4 pt-3"><slot name="tabs" /></div>
      <div class="flex min-h-0 flex-1 flex-col gap-1 overflow-auto px-6 py-3"><slot /></div>
      <footer v-if="$slots.footer" class="flex flex-none flex-wrap items-center gap-2.5 border-t border-line-soft px-6 py-3.5"><slot name="footer" /></footer>
    </aside>
  </Teleport>
</template>
