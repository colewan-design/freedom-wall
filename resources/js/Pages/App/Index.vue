<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import DirectoryLayout from '../../Layouts/DirectoryLayout.vue';

// The app's only store. Everything a first install needs is here: the APK,
// how to get Android to accept it, and the certificate to check it against
// (Android itself refuses any later update signed with a different one).

const props = defineProps({
  release: { type: Object, default: null },
  downloads: { type: Number, default: 0 },
  certificateSha256: { type: String, default: '' },
});

const search = ref('');

// The APK is no use on an iPhone; say so instead of offering a dead download.
const onIos = ref(false);
onMounted(() => {
  onIos.value = /iPhone|iPad|iPod/i.test(navigator.userAgent);
});

const size = computed(() => (props.release ? `${(props.release.sizeBytes / 1048576).toFixed(1)} MB` : ''));

const published = computed(() =>
  props.release?.publishedAt
    ? new Date(props.release.publishedAt).toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' })
    : '',
);

const downloadLine = computed(() => {
  if (props.downloads === 0) return 'Just released';
  return `${props.downloads.toLocaleString()} ${props.downloads === 1 ? 'download' : 'downloads'}`;
});

const copied = ref('');
async function copy(label, value) {
  try {
    await navigator.clipboard.writeText(value);
    copied.value = label;
    setTimeout(() => {
      if (copied.value === label) copied.value = '';
    }, 1800);
  } catch {
    copied.value = '';
  }
}

const STEPS = [
  {
    title: 'Download the APK',
    body: 'Tap the green button. Your browser may warn that this type of file can harm your device. It says that about every app from outside the Play Store; tap “Download anyway”.',
  },
  {
    title: 'Let your browser install it',
    body: 'Open the downloaded file. Android asks whether Chrome (or Samsung Internet, or whichever browser you used) may install unknown apps: tap Settings, turn on “Allow from this source”, then go back.',
  },
  {
    title: 'Install',
    body: 'Tap Install. If Play Protect asks to scan the app, let it. If it says the app is unrecognised, tap “More details”, then “Install anyway”.',
  },
  {
    title: 'Let it update itself',
    body: 'When a new version is out, the app tells you. The first time, Android asks to let Freedom Wall install apps: turn it on, and later updates take one tap.',
  },
];
</script>

<template>
  <Head title="Android app" />

  <DirectoryLayout v-model:search="search" search-placeholder="Search the wall">
    <div class="get-app">
      <header class="hero">
        <p class="hero-badge">Android app</p>
        <h1>BSU Freedom Wall, on your phone</h1>
        <p class="hero-lede">
          The same wall, threads, chat and JobRadar, in an app that keeps up with new posts and updates itself. Free,
          and you don't need an account to read or post.
        </p>
      </header>

      <section class="download-card" aria-labelledby="download-head">
        <template v-if="release">
          <div class="download-main">
            <h2 id="download-head">Freedom Wall {{ release.versionName }}</h2>
            <p class="download-meta">
              {{ size }} · Android 8.0 or newer<template v-if="published"> · Released {{ published }}</template>
            </p>

            <p v-if="onIos" class="ios-note">
              This is an Android app, so it won't install on an iPhone. The website works the same on every phone:
              open <Link href="/wall">the wall</Link> and use “Add to Home Screen” from the Share menu.
            </p>

            <div class="download-actions">
              <a :href="release.downloadUrl" class="btn btn-green btn-big">
                Download for Android <span aria-hidden="true">&darr;</span>
              </a>
              <p class="download-count" aria-live="polite">
                <svg viewBox="0 0 20 20" aria-hidden="true">
                  <path d="M10 3v9m0 0-3.5-3.5M10 12l3.5-3.5M4 14.5V16h12v-1.5" />
                </svg>
                {{ downloadLine }}
              </p>
            </div>

            <div v-if="release.notes" class="notes">
              <p class="notes-head">What's new</p>
              <p class="notes-body">{{ release.notes }}</p>
            </div>
          </div>
        </template>

        <div v-else class="download-main">
          <h2 id="download-head">Not out yet</h2>
          <p class="download-meta">
            The app is still being tested. Until it's ready, everything it does works on the website:
            <Link href="/wall">open the wall</Link>.
          </p>
        </div>
      </section>

      <section class="steps-card" aria-labelledby="steps-head">
        <h2 id="steps-head">Installing it</h2>
        <p class="steps-sub">
          Apps from outside the Play Store take a few extra taps the first time. You only do this once.
        </p>

        <ol class="steps">
          <li v-for="(step, index) in STEPS" :key="step.title">
            <span class="tile" aria-hidden="true">{{ index + 1 }}</span>
            <div>
              <b>{{ step.title }}</b>
              <p>{{ step.body }}</p>
            </div>
          </li>
        </ol>
      </section>

      <section v-if="certificateSha256" class="verify" aria-labelledby="verify-head">
        <h2 id="verify-head">Checking it's the real app</h2>
        <p>
          Only download the app from this page. Every Freedom Wall build is signed with the certificate below, and
          Android refuses any update signed with a different one, so once installed, the app can only be replaced by
          ours.
        </p>

        <dl class="hashes">
          <div>
            <dt>
              Signing certificate (SHA-256)
              <button type="button" class="copy" @click="copy('cert', certificateSha256)">
                {{ copied === 'cert' ? 'Copied' : 'Copy' }}
              </button>
            </dt>
            <dd>{{ certificateSha256 }}</dd>
          </div>
          <div v-if="release">
            <dt>
              This APK file (SHA-256)
              <button type="button" class="copy" @click="copy('apk', release.sha256)">
                {{ copied === 'apk' ? 'Copied' : 'Copy' }}
              </button>
            </dt>
            <dd>{{ release.sha256 }}</dd>
          </div>
        </dl>
      </section>
    </div>

    <template #rail>
      <section class="rail-card">
        <div class="rail-head">
          <h2>Rather not install anything?</h2>
        </div>
        <p class="rail-text">
          The website is the same wall. Posts, threads, chat and jobs are all here, and nothing is app-only.
        </p>
        <Link href="/wall" class="rail-link">Go to the wall &rarr;</Link>
      </section>

      <section class="rail-card">
        <div class="rail-head">
          <h2>Good to know</h2>
        </div>
        <ul class="rail-list">
          <li>Posting is anonymous in the app too; every post is still read before it goes up.</li>
          <li>The app checks for updates on its own and asks before installing one.</li>
          <li>To remove it, uninstall it like any other app.</li>
          <li>What the app keeps about you is in the <Link href="/privacy#app">privacy notice</Link>.</li>
        </ul>
      </section>
    </template>
  </DirectoryLayout>
</template>

<style scoped>
.get-app {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  container: get-app / inline-size;
}

.btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 0.4rem;
  padding: 0.62rem 1.1rem;
  border: 1px solid transparent;
  border-radius: var(--d-r-md);
  font: inherit;
  font-size: 0.88rem;
  font-weight: 650;
  text-decoration: none;
  cursor: pointer;
  white-space: nowrap;
  transition: background 0.15s ease, border-color 0.15s ease;
}

.btn-green {
  background: var(--d-green);
  color: var(--d-green-ink);
}

.btn-green:hover {
  background: var(--d-green-hover);
}

.btn-big {
  padding: 0.85rem 1.4rem;
  font-size: 0.98rem;
}

.tile {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  width: 1.65rem;
  height: 1.65rem;
  border-radius: var(--d-r-sm);
  background: var(--d-green);
  color: var(--d-green-ink);
  font-size: 0.72rem;
  font-weight: 800;
}

/* --- Hero ----------------------------------------------------------------- */

.hero {
  padding: 1.5rem 0 0.5rem;
}

.hero-badge {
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

.hero h1 {
  margin: 0;
  max-width: 20ch;
  font-size: 2.4rem;
  line-height: 1.1;
  font-weight: 800;
  letter-spacing: -0.035em;
  color: var(--d-ink);
}

.hero-lede {
  margin: 0.85rem 0 0;
  max-width: 52ch;
  font-size: 0.95rem;
  line-height: 1.6;
  color: var(--d-muted);
}

/* --- Cards ---------------------------------------------------------------- */

.download-card,
.steps-card,
.verify {
  padding: 1.4rem;
  background: var(--d-card);
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-lg);
  box-shadow: var(--d-shadow);
}

.download-card h2,
.steps-card h2,
.verify h2 {
  margin: 0;
  font-size: 1.3rem;
  font-weight: 800;
  letter-spacing: -0.025em;
  color: var(--d-ink);
}

.download-meta,
.steps-sub {
  margin: 0.3rem 0 0;
  font-size: 0.86rem;
  line-height: 1.5;
  color: var(--d-muted);
}

.download-meta :deep(a),
.ios-note :deep(a) {
  font-weight: 650;
  color: var(--d-green-text);
}

.ios-note {
  margin: 1rem 0 0;
  padding: 0.75rem 0.9rem;
  border: 1px solid var(--d-green-tint-line);
  border-radius: var(--d-r-md);
  background: var(--d-green-tint);
  font-size: 0.84rem;
  line-height: 1.5;
  color: var(--d-ink);
}

.download-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.6rem 1rem;
  margin-top: 1.2rem;
}

.download-count {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  margin: 0;
  font-size: 0.86rem;
  font-weight: 650;
  font-variant-numeric: tabular-nums;
  color: var(--d-muted);
}

.download-count svg {
  width: 1rem;
  height: 1rem;
  fill: none;
  stroke: currentColor;
  stroke-width: 1.8;
  stroke-linecap: round;
  stroke-linejoin: round;
}

.notes {
  margin-top: 1.2rem;
  padding-top: 1rem;
  border-top: 1px solid var(--d-line);
}

.notes-head {
  margin: 0;
  font-size: 0.78rem;
  font-weight: 700;
  color: var(--d-ink);
}

.notes-body {
  margin: 0.25rem 0 0;
  font-size: 0.86rem;
  line-height: 1.55;
  color: var(--d-muted);
  white-space: pre-line;
}

/* --- Steps ---------------------------------------------------------------- */

.steps {
  display: flex;
  flex-direction: column;
  gap: 0.8rem;
  margin: 1.1rem 0 0;
  padding: 0;
  list-style: none;
}

.steps li {
  display: flex;
  gap: 0.7rem;
}

.steps b {
  font-size: 0.9rem;
  font-weight: 700;
  color: var(--d-ink);
}

.steps p {
  margin: 0.15rem 0 0;
  font-size: 0.84rem;
  line-height: 1.5;
  color: var(--d-muted);
}

/* --- Verify --------------------------------------------------------------- */

.verify > p {
  margin: 0.4rem 0 0;
  max-width: 62ch;
  font-size: 0.84rem;
  line-height: 1.55;
  color: var(--d-muted);
}

.hashes {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  margin: 1rem 0 0;
}

.hashes dt {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  font-size: 0.76rem;
  font-weight: 700;
  color: var(--d-ink);
}

.hashes dd {
  margin: 0.3rem 0 0;
  padding: 0.6rem 0.75rem;
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-md);
  background: var(--d-soft);
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 0.76rem;
  line-height: 1.5;
  color: var(--d-ink);
  word-break: break-all;
  user-select: all;
}

.copy {
  padding: 0.2rem 0.55rem;
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-pill);
  background: var(--d-card);
  font: inherit;
  font-size: 0.72rem;
  font-weight: 650;
  color: var(--d-muted);
  cursor: pointer;
}

.copy:hover {
  border-color: var(--d-line-strong);
  color: var(--d-ink);
}

/* --- Rail ----------------------------------------------------------------- */

.rail-card {
  padding: 0.9rem 0.95rem 1rem;
  background: var(--d-card);
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-lg);
  box-shadow: var(--d-shadow);
}

.rail-head {
  margin-bottom: 0.6rem;
}

.rail-head h2 {
  margin: 0;
  font-size: 0.92rem;
  font-weight: 750;
  letter-spacing: -0.015em;
  color: var(--d-ink);
}

.rail-text {
  margin: 0;
  font-size: 0.82rem;
  line-height: 1.55;
  color: var(--d-muted);
}

.rail-link {
  display: inline-block;
  margin-top: 0.6rem;
  font-size: 0.84rem;
  font-weight: 650;
  color: var(--d-green-text);
  text-decoration: none;
}

.rail-list {
  margin: 0;
  padding-left: 1rem;
  font-size: 0.82rem;
  line-height: 1.55;
  color: var(--d-muted);
}

.rail-list li + li {
  margin-top: 0.35rem;
}

.rail-list :deep(a) {
  font-weight: 650;
  color: var(--d-green-text);
}

/* --- Responsive ----------------------------------------------------------- */

@container get-app (max-width: 620px) {
  .hero h1 {
    font-size: 1.9rem;
  }

  .btn-big {
    width: 100%;
  }
}
</style>
