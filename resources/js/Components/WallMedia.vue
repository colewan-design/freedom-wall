<script setup>
import { onBeforeUnmount, reactive, watch } from 'vue';
import { isVideoUrl } from '../lib/media';

// A post's photos or video as a tile grid, with the full-screen viewer that
// opens from it. Each grid owns its own viewer: only the open one is mounted,
// and only the open one listens for the arrow keys.

const props = defineProps({
  urls: { type: Array, required: true },
  // The post page shows a lone photo taller; the feed keeps rows even.
  tall: { type: Boolean, default: false },
});

const viewer = reactive({ open: false, index: 0 });

function open(index) {
  viewer.index = index;
  viewer.open = true;
}

function close() {
  viewer.open = false;
}

function step(delta) {
  viewer.index = (viewer.index + delta + props.urls.length) % props.urls.length;
}

function onKeydown(event) {
  if (event.key === 'Escape') close();
  else if (event.key === 'ArrowRight') step(1);
  else if (event.key === 'ArrowLeft') step(-1);
}

watch(
  () => viewer.open,
  (isOpen) => {
    if (isOpen) window.addEventListener('keydown', onKeydown);
    else window.removeEventListener('keydown', onKeydown);
  },
);

onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
  <div
    v-if="urls.length"
    class="photo-grid"
    :class="[`tiles-${Math.min(urls.length, 4)}`, { tall }]"
  >
    <button
      v-for="(url, index) in urls.slice(0, 4)"
      :key="index"
      type="button"
      class="photo-tile"
      :aria-label="isVideoUrl(url) ? 'Play video' : `Open photo ${index + 1} of ${urls.length}`"
      @click.stop="open(index)"
    >
      <template v-if="isVideoUrl(url)">
        <video :src="url" class="photo-video" muted playsinline preload="metadata" />
        <span class="photo-play" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M8 5.5v13l11-6.5-11-6.5Z" /></svg>
        </span>
      </template>
      <img v-else :src="url" alt="" loading="lazy" />
      <span v-if="index === 3 && urls.length > 4" class="photo-more">+{{ urls.length - 4 }}</span>
    </button>
  </div>

  <Teleport to="body">
    <div v-if="viewer.open" class="lightbox" @click.self="close">
      <button type="button" class="lightbox-close" aria-label="Close" @click="close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <path d="M6 6l12 12M18 6 6 18" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" />
        </svg>
      </button>

      <button v-if="urls.length > 1" type="button" class="lightbox-nav prev" aria-label="Previous" @click.stop="step(-1)">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <path d="M15 5 8 12l7 7" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
      </button>

      <video
        v-if="isVideoUrl(urls[viewer.index])"
        :key="urls[viewer.index]"
        :src="urls[viewer.index]"
        class="lightbox-image"
        controls
        autoplay
        playsinline
        @click.stop
      />
      <img v-else :src="urls[viewer.index]" alt="" class="lightbox-image" />

      <button v-if="urls.length > 1" type="button" class="lightbox-nav next" aria-label="Next" @click.stop="step(1)">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <path d="m9 5 7 7-7 7" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
      </button>

      <div v-if="urls.length > 1" class="lightbox-counter">{{ viewer.index + 1 }} / {{ urls.length }}</div>
    </div>
  </Teleport>
</template>

<style scoped>
.photo-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 3px;
  border-radius: var(--d-r-lg);
  border: 1px solid var(--d-line);
  overflow: hidden;
}

.photo-grid.tiles-1 {
  grid-template-columns: 1fr;
}

.photo-grid.tiles-3 .photo-tile:first-child {
  grid-column: span 2;
}

.photo-tile {
  position: relative;
  display: block;
  padding: 0;
  border: 0;
  background: var(--d-soft);
  aspect-ratio: 4 / 3;
  overflow: hidden;
  cursor: zoom-in;
}

.photo-grid.tiles-1 .photo-tile {
  aspect-ratio: 16 / 10;
}

/* A single photo on its own page is shown whole, letterboxed, the way the
   post page on a link aggregator shows it — not cropped to a strip. */
.photo-grid.tall.tiles-1 .photo-tile {
  aspect-ratio: auto;
  max-height: 34rem;
  background: #000;
}

.photo-grid.tall.tiles-1 .photo-tile img,
.photo-grid.tall.tiles-1 .photo-video {
  height: auto;
  max-height: 34rem;
  object-fit: contain;
}

.photo-tile img,
.photo-video {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
  transition: transform 0.3s var(--b-ease);
}

.photo-tile:hover img {
  transform: scale(1.02);
}

.photo-play,
.photo-more {
  position: absolute;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: #fff;
}

.photo-play {
  inset: 0;
  margin: auto;
  width: 2.6rem;
  height: 2.6rem;
  border-radius: 50%;
  background: rgba(0, 0, 0, 0.55);
}

.photo-more {
  inset: 0;
  background: rgba(0, 0, 0, 0.5);
  font-size: 1.1rem;
  font-weight: 700;
}

.lightbox {
  position: fixed;
  inset: 0;
  z-index: 80;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 2.5rem;
  background: rgba(0, 0, 0, 0.88);
}

.lightbox-image {
  max-width: 100%;
  max-height: 100%;
  object-fit: contain;
  border-radius: var(--d-r-md);
}

.lightbox-close,
.lightbox-nav {
  position: absolute;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2.4rem;
  height: 2.4rem;
  border: 1px solid rgba(255, 255, 255, 0.25);
  border-radius: 50%;
  background: rgba(0, 0, 0, 0.5);
  color: #fff;
  cursor: pointer;
  transition: background 0.15s ease;
}

.lightbox-close:hover,
.lightbox-nav:hover {
  background: rgba(255, 255, 255, 0.18);
}

.lightbox-close {
  top: 1.1rem;
  right: 1.1rem;
}

.lightbox-nav.prev {
  left: 1.1rem;
}

.lightbox-nav.next {
  right: 1.1rem;
}

.lightbox-counter {
  position: absolute;
  bottom: 1.2rem;
  left: 50%;
  transform: translateX(-50%);
  padding: 0.3rem 0.75rem;
  border-radius: var(--d-r-pill);
  background: rgba(0, 0, 0, 0.6);
  color: #fff;
  font-size: 0.78rem;
}

@media (prefers-reduced-motion: reduce) {
  .photo-tile:hover img {
    transform: none;
  }
}
</style>
