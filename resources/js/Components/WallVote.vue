<script setup>
// Up arrow, the up and down counts, down arrow. A row by default — the pill in
// a post's action bar — or stacked into a box where it sits beside a card.

defineProps({
  up: { type: Number, default: 0 },
  down: { type: Number, default: 0 },
  yours: { type: Number, default: 0 },
  stacked: { type: Boolean, default: false },
  noun: { type: String, default: 'post' },
});

defineEmits(['vote']);
</script>

<template>
  <span class="vote" :class="{ stacked }">
    <button
      type="button"
      class="vote-arrow up"
      :class="{ on: yours === 1 }"
      :aria-pressed="yours === 1"
      :aria-label="`Upvote this ${noun}`"
      @click.stop="$emit('vote', 1)"
    >
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">
        <path d="m6 14 6-6 6 6" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" />
      </svg>
    </button>
    <b :class="{ up: up > 0 }" :aria-label="`${up} upvotes`">{{ up }}</b>
    <b :class="{ down: down > 0 }" :aria-label="`${down} downvotes`">{{ down ? `-${down}` : 0 }}</b>
    <button
      type="button"
      class="vote-arrow down"
      :class="{ on: yours === -1 }"
      :aria-pressed="yours === -1"
      :aria-label="`Downvote this ${noun}`"
      @click.stop="$emit('vote', -1)"
    >
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">
        <path d="m6 10 6 6 6-6" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" />
      </svg>
    </button>
  </span>
</template>

<style scoped>
.vote {
  display: inline-flex;
  align-items: center;
  gap: 0.15rem;
  padding: 0.15rem 0.3rem;
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-pill);
  background: var(--d-card);
  color: var(--d-muted);
}

.vote.stacked {
  flex-direction: column;
  gap: 0.05rem;
  min-width: 2.6rem;
  padding: 0.2rem 0.3rem;
  border-radius: var(--d-r-md);
}

.vote b {
  min-width: 1.1rem;
  font-size: 0.78rem;
  font-weight: 700;
  color: var(--d-ink);
  text-align: center;
  font-variant-numeric: tabular-nums;
}

.vote b.up {
  color: var(--d-green-text);
}

.vote b.down {
  /* A light red: a dark one all but vanished on the card. */
  color: #f87171;
}

.vote-arrow {
  display: inline-flex;
  padding: 0.2rem;
  border: 0;
  border-radius: 50%;
  background: none;
  color: var(--d-muted);
  cursor: pointer;
  transition: color 0.15s ease, background 0.15s ease;
}

.vote-arrow:hover {
  background: var(--d-line);
  color: var(--d-ink);
}

/* Your own vote needs to read at a glance, and colour alone is thin at this
   size. The tint is mixed from currentColor so it follows the arrow in both
   themes; a browser without color-mix just keeps the colour change. */
.vote-arrow.on {
  color: var(--d-green-text);
  background: color-mix(in srgb, currentColor 16%, transparent);
}

.vote-arrow.down.on {
  color: #e05252;
}

.vote-arrow.on:hover {
  background: color-mix(in srgb, currentColor 26%, transparent);
}
</style>
