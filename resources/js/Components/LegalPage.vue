<script setup>
import DirectoryLayout from '../Layouts/DirectoryLayout.vue';

// The frame both legal pages share: a hero with the date it last changed, then
// one card of plain prose. Sections are <section id="…"> so the app and other
// pages can link straight to one (e.g. /privacy#app).

defineProps({
  badge: { type: String, required: true },
  title: { type: String, required: true },
  updated: { type: String, required: true },
  lede: { type: String, default: '' },
});
</script>

<template>
  <DirectoryLayout search-placeholder="Search the wall" hide-search hide-cta>
    <article class="legal">
      <header class="legal-hero">
        <p class="legal-badge">{{ badge }}</p>
        <h1>{{ title }}</h1>
        <p v-if="lede" class="legal-lede">{{ lede }}</p>
        <p class="legal-updated">Last updated {{ updated }}</p>
      </header>

      <div class="legal-card">
        <slot />
      </div>
    </article>

    <template #rail>
      <section class="rail-card">
        <h2>Questions?</h2>
        <p>
          Write to <a href="mailto:support@omaykan.com">support@omaykan.com</a>. A person reads every message.
        </p>
      </section>
      <section class="rail-card">
        <h2>Also read</h2>
        <div class="rail-related">
          <slot name="related" />
        </div>
      </section>
    </template>
  </DirectoryLayout>
</template>

<style scoped>
.legal {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.legal-hero {
  padding: 1.5rem 0 0.5rem;
}

.legal-badge {
  display: inline-block;
  margin: 0 0 0.8rem;
  padding: 0.3rem 0.65rem;
  border-radius: var(--d-r-pill);
  background: var(--d-green-tint);
  border: 1px solid var(--d-green-tint-line);
  font-size: 0.72rem;
  font-weight: 700;
  color: var(--d-green-text);
}

.legal-hero h1 {
  margin: 0;
  font-size: 2.2rem;
  line-height: 1.1;
  font-weight: 800;
  letter-spacing: -0.035em;
  color: var(--d-ink);
}

.legal-lede {
  margin: 0.85rem 0 0;
  max-width: 60ch;
  font-size: 0.95rem;
  line-height: 1.6;
  color: var(--d-muted);
}

.legal-updated {
  margin: 0.6rem 0 0;
  font-size: 0.8rem;
  font-weight: 650;
  color: var(--d-faint);
}

.legal-card {
  padding: 0.4rem 1.6rem 1.6rem;
  background: var(--d-card);
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-lg);
  box-shadow: var(--d-shadow);
}

.legal-card :deep(section) {
  scroll-margin-top: 5rem;
}

.legal-card :deep(section + section) {
  border-top: 1px solid var(--d-line);
}

.legal-card :deep(h2) {
  margin: 1.4rem 0 0.5rem;
  font-size: 1.12rem;
  font-weight: 800;
  letter-spacing: -0.02em;
  color: var(--d-ink);
}

.legal-card :deep(h3) {
  margin: 1.1rem 0 0.3rem;
  font-size: 0.92rem;
  font-weight: 750;
  color: var(--d-ink);
}

.legal-card :deep(p),
.legal-card :deep(li) {
  max-width: 68ch;
  font-size: 0.9rem;
  line-height: 1.65;
  color: var(--d-ink-2, var(--d-ink));
}

.legal-card :deep(p) {
  margin: 0.5rem 0 0;
}

.legal-card :deep(ul),
.legal-card :deep(ol) {
  margin: 0.5rem 0 0;
  padding-left: 1.2rem;
}

.legal-card :deep(li + li) {
  margin-top: 0.35rem;
}

.legal-card :deep(a) {
  font-weight: 650;
  color: var(--d-green-text);
}

.legal-card :deep(.legal-note) {
  margin-top: 0.8rem;
  padding: 0.75rem 0.9rem;
  border: 1px solid var(--d-green-tint-line);
  border-radius: var(--d-r-md);
  background: var(--d-green-tint);
}

.rail-card {
  padding: 0.9rem 0.95rem 1rem;
  background: var(--d-card);
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-lg);
  box-shadow: var(--d-shadow);
}

.rail-card h2 {
  margin: 0 0 0.5rem;
  font-size: 0.92rem;
  font-weight: 750;
  letter-spacing: -0.015em;
  color: var(--d-ink);
}

.rail-card p {
  margin: 0;
  font-size: 0.82rem;
  line-height: 1.55;
  color: var(--d-muted);
}

.rail-card a,
.rail-card :deep(a) {
  font-weight: 650;
  color: var(--d-green-text);
}

.rail-related :deep(a) {
  display: block;
  font-size: 0.84rem;
  text-decoration: none;
}

.rail-related :deep(a + a) {
  margin-top: 0.4rem;
}

@media (max-width: 620px) {
  .legal-hero h1 {
    font-size: 1.8rem;
  }

  .legal-card {
    padding: 0.2rem 1.1rem 1.3rem;
  }
}
</style>
