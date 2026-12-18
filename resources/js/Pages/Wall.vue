<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import DirectoryLayout from '../Layouts/DirectoryLayout.vue';
import TurnstileWidget from '../Components/TurnstileWidget.vue';
import WallMedia from '../Components/WallMedia.vue';
import WallVote from '../Components/WallVote.vue';
import { timeAgo } from '../lib/date';
import {
  ACCEPTED_UPLOAD_TYPES,
  describeAttachments,
  MAX_VIDEO_SECONDS,
  validateAttachments,
} from '../lib/media';
import { hashtagError, MAX_HASHTAG_LENGTH, normalizeHashtag } from '../lib/hashtag';
import { EXTERNAL_APPS } from '../lib/apps';
import {
  excerpt,
  formatCount,
  markOpenedFromFeed,
  postBody,
  postCategory,
  postUrl,
  shareLink,
  tagInitial,
  takeFeedStale,
  useWallVotes,
} from '../lib/wall';

// The rail teases a few; /tools lists every one of them.
const SIDEBAR_APPS = EXTERNAL_APPS.slice(0, 4);

// The layout is rendered here rather than through defineOptions because the
// page fills the shell's #rail slot, and Inertia's persistent-layout option
// only ever hands a page to the default slot.

const props = defineProps({
  posts: { type: Array, required: true },
  // Hashtag list comes from Submission::CATEGORIES so the chips can never drift
  // from what the form request accepts.
  categories: { type: Array, default: () => [] },
  // Totals for the whole wall, counted in SQL. Deriving them from `posts` would
  // only ever describe the most recent 50 rows the page actually renders.
  stats: {
    type: Object,
    default: () => ({ total: 0, withPhotos: 0, textOnly: 0, today: 0 }),
  },
  // The best-scoring posts per time window, for the leaderboard tabs.
  postBoard: {
    type: Object,
    default: () => ({ today: [], week: [], month: [], all: [] }),
  },
  // Every vote ever cast, for the leaderboard headline.
  voteTotal: { type: Number, default: 0 },
  // All-time hashtag counts, for the directory in the rail.
  tagCounts: { type: Array, default: () => [] },
});

const page = usePage();
const successMessage = computed(() => page.props.flash?.success ?? null);
const supportNote = computed(() => page.props.flash?.support ?? null);
const composerTextarea = ref(null);
const fileInput = ref(null);
const composerModalOpen = ref(false);

const totalPosts = computed(() => props.stats.total ?? 0);
const withPhotos = computed(() => props.stats.withPhotos ?? 0);
const textOnly = computed(() => props.stats.textOnly ?? 0);
const postsToday = computed(() => props.stats.today ?? 0);

const composerForm = useForm({
  content: '',
  category: '',
  images: [],
  captchaToken: null,
});

const customTagOpen = ref(false);
const customTag = ref('');
const customTagInput = ref(null);
const customTagError = computed(() => hashtagError(customTag.value));

const composerReady = computed(
  () =>
    composerForm.content.trim().length > 0 &&
    composerForm.category !== '' &&
    customTagError.value === null,
);

const attachmentSummary = computed(() => describeAttachments(composerForm.images));

async function onComposerFileChange(e) {
  const files = Array.from(e.target.files || []);
  const error = await validateAttachments(files);

  if (error) {
    composerForm.images = [];
    if (fileInput.value) fileInput.value.value = '';
    composerForm.setError('images', error);
    return;
  }

  composerForm.clearErrors('images');
  composerForm.images = files;
}

function selectCategory(category) {
  composerForm.category = category;
  customTagOpen.value = false;
  customTag.value = '';
  composerForm.clearErrors('category');
}

function toggleCustomTag() {
  customTagOpen.value = !customTagOpen.value;
  // Opening deselects whichever chip was active, so the two never disagree
  // about which single tag the post is going out with.
  composerForm.category = customTagOpen.value ? normalizeHashtag(customTag.value) : '';
  composerForm.clearErrors('category');

  if (customTagOpen.value) {
    nextTick(() => customTagInput.value?.focus());
  } else {
    customTag.value = '';
  }
}

function onCustomTagInput() {
  customTag.value = normalizeHashtag(customTag.value);
  composerForm.category = customTag.value;
  composerForm.clearErrors('category');
}

function onComposerSubmit() {
  if (!composerForm.content.trim()) {
    composerForm.setError('content', 'Please write something before submitting.');
    return;
  }
  if (!composerForm.category) {
    composerForm.setError('category', 'Please pick or write a hashtag for your post.');
    return;
  }
  if (customTagError.value) {
    composerForm.setError('category', customTagError.value);
    return;
  }
  if (composerForm.captchaToken === null) {
    composerForm.setError('captchaToken', 'Please complete the CAPTCHA challenge.');
    return;
  }

  composerForm.post(route('submissions.store'), {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => {
      composerForm.reset();
      customTag.value = '';
      customTagOpen.value = false;
      if (fileInput.value) fileInput.value.value = '';
      closeComposerModal();
    },
  });
}

function openComposerModal() {
  composerModalOpen.value = true;
  nextTick(() => composerTextarea.value?.focus());
}

function closeComposerModal() {
  composerModalOpen.value = false;
}

onMounted(() => {
  if (window.location.hash === '#composer') {
    openComposerModal();
  }

  // Back from a post page restores this page from history, comment counts
  // and all. If a comment went in over there, those counts are now stale.
  if (takeFeedStale()) {
    router.reload({ only: ['posts'], preserveScroll: true });
  }
});

// The shell's search box writes straight into this ref, so filtering stays
// here on the page that owns the posts.
const search = ref('');

const filteredPosts = computed(() => {
  const query = search.value.trim().toLowerCase();
  if (!query) return props.posts;
  return props.posts.filter((post) => post.content?.toLowerCase().includes(query));
});

// --- Feed sort ---------------------------------------------------------------
// Re-orders the posts already on the page rather than asking for new ones: the
// feed is the newest fifty, and the leaderboard above already covers the best
// of all time. Sorted on the server's numbers, not the live ones, so a post
// does not jump out from under the cursor the moment someone votes on it.

const FEED_SORTS = [
  { id: 'new', label: 'New' },
  { id: 'top', label: 'Top' },
  { id: 'discussed', label: 'Most discussed' },
];

const feedSort = ref('new');

const sortedPosts = computed(() => {
  const posts = filteredPosts.value;
  if (feedSort.value === 'new') return posts;

  // The incoming order is newest first, so the original index breaks ties
  // toward the fresher post.
  const rank = feedSort.value === 'top'
    ? (post) => Number(post.score ?? 0)
    : (post) => Number(post.comment_count ?? 0);

  return posts
    .map((post, index) => ({ post, index }))
    .sort((a, b) => rank(b.post) - rank(a.post) || a.index - b.index)
    .map(({ post }) => post);
});

// --- Votes -----------------------------------------------------------------

const { seed, voteFor, castVote, voteTally, voteError } = useWallVotes();

// Seed from props up front: a watcher would miss the posts the page opened on.
// The board is seeded too, so a post sitting in both shares one entry and the
// two copies can never show different numbers.
watch(
  () => [props.posts, props.postBoard],
  () => {
    props.posts.forEach(seed);
    Object.values(props.postBoard ?? {}).forEach((rows) => rows.forEach(seed));
  },
  { immediate: true, deep: true },
);

// --- Saves -----------------------------------------------------------------
// A personal bookmark with no account behind it, kept on the device the same
// way the forum keeps its saved threads.

const savedPosts = ref([]);

onMounted(() => {
  try {
    const stored = JSON.parse(localStorage.getItem('wall-saved') ?? '[]');
    savedPosts.value = Array.isArray(stored) ? stored : [];
  } catch {
    savedPosts.value = [];
  }
});

function isSaved(post) {
  return savedPosts.value.includes(post.id);
}

function toggleSave(post) {
  savedPosts.value = isSaved(post)
    ? savedPosts.value.filter((id) => id !== post.id)
    : [...savedPosts.value, post.id];

  try {
    localStorage.setItem('wall-saved', JSON.stringify(savedPosts.value));
  } catch {
    // A browser with storage blocked still gets the in-page state.
  }
}

// Shares the post's own page, so whoever opens the link lands on the post and
// its comments rather than somewhere in a feed that has since moved on.
async function sharePost(post) {
  if (await shareLink(postUrl(post), postBody(post))) flash('Link copied.');
}

const notice = ref('');
let noticeTimer = null;

function flash(message) {
  notice.value = message;
  window.clearTimeout(noticeTimer);
  noticeTimer = window.setTimeout(() => { notice.value = ''; }, 3000);
}

// --- Opening a post ----------------------------------------------------------
// The whole card opens the post, the way a feed of links behaves. Anything in
// it that does its own thing — a button, a link, a video, selected text — is
// left to do that thing instead.

function openPost(post, event) {
  if (event.target.closest('a, button, video, input, textarea, select')) return;
  if (window.getSelection()?.toString()) return;

  markOpenedFromFeed();

  if (event.metaKey || event.ctrlKey) {
    window.open(route('wall.show', post.id), '_blank', 'noopener');
    return;
  }

  router.visit(route('wall.show', post.id));
}

function commentLabel(count) {
  return `${formatCount(count)} ${Number(count) === 1 ? 'comment' : 'comments'}`;
}

const BOARD_TABS = [
  { id: 'today', label: 'Today' },
  { id: 'week', label: 'This week' },
  { id: 'month', label: 'This month' },
  { id: 'all', label: 'All time' },
];

// A quiet day would otherwise open the page on an empty board.
const boardTab = ref(props.postBoard?.today?.length ? 'today' : 'all');
const boardRows = computed(() => props.postBoard?.[boardTab.value] ?? []);
const boardTabLabel = computed(
  () => BOARD_TABS.find((tab) => tab.id === boardTab.value)?.label.toLowerCase() ?? '',
);

function applyTag(tag) {
  search.value = search.value === tag ? '' : tag;
  document.querySelector('#latest')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

// --- Post of the day -------------------------------------------------------
// Seeded on the date so everyone sees the same pick all day, and drawn from the
// newest posts so the slot keeps moving instead of pinning one post forever.

const today = new Date();
const todayLabel = today.toLocaleDateString(undefined, {
  weekday: 'long',
  month: 'long',
  day: 'numeric',
  year: 'numeric',
});

const featuredPost = computed(() => {
  const pool = props.posts.slice(0, 20);
  if (pool.length === 0) return null;
  const seed = today.getFullYear() * 10000 + (today.getMonth() + 1) * 100 + today.getDate();
  return pool[seed % pool.length];
});

const proofTags = computed(() => props.posts.slice(0, 4).map((post) => tagInitial(postCategory(post))));

// --- Feed plumbing ---------------------------------------------------------
// A long post is clamped in the feed and read in full on its own page, so all
// the feed needs to know is which ones were actually cut short.

const overflowingPosts = reactive({});
const contentEls = {};

function registerContent(id) {
  return (el) => {
    if (el) contentEls[id] = el;
  };
}

function checkContentOverflow(id) {
  requestAnimationFrame(() => {
    requestAnimationFrame(() => {
      const el = contentEls[id];
      if (!el) return;
      overflowingPosts[id] = el.scrollHeight > el.clientHeight + 2;
    });
  });
}

watch(
  sortedPosts,
  (posts) => {
    nextTick(() => {
      posts.forEach((post) => checkContentOverflow(post.id));
    });
  },
  { immediate: true },
);

// Entrance stagger caps out a few steps down the page so late cards don't crawl in.
function riseDelay(index) {
  return { '--i': Math.min(index, 4) };
}

function onKeydown(e) {
  if (e.key === 'Escape' && composerModalOpen.value) closeComposerModal();
}

onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
  <Head title="News Feed" />

  <DirectoryLayout v-model:search="search">
    <div class="wall">
      <!-- Support note ------------------------------------------------------
           Shown when a submission read as someone in trouble. It sits on the
           page rather than in the composer because the composer closes the
           moment a post goes through, and this is the one message that has to
           be seen. The post itself was accepted and queued either way. -->
      <aside v-if="supportNote" class="support-note rise" :style="riseDelay(0)">
        <p class="support-lede">{{ supportNote.message }}</p>
        <ul>
          <li v-for="line in supportNote.lines" :key="line">{{ line }}</li>
        </ul>
      </aside>

      <!-- Hero ------------------------------------------------------------ -->
      <header class="hero rise" :style="riseDelay(0)">
        <h1>Anonymous posts from the BSU community</h1>
        <p class="hero-lede">
          Confessions, rants, questions, and kilig — written without a name,
          read by a human before it goes up, then posted for everyone.
        </p>

        <div class="hero-actions">
          <button type="button" class="btn btn-green" @click="openComposerModal">
            Write a post <span aria-hidden="true">&rarr;</span>
          </button>
          <Link href="/threads" class="btn btn-plain">Browse threads</Link>

          <p v-if="proofTags.length" class="hero-proof">
            <span class="proof-stack" aria-hidden="true">
              <i v-for="(initial, index) in proofTags" :key="index">{{ initial }}</i>
            </span>
            <span>+{{ formatCount(totalPosts) }} posts</span>
          </p>
        </div>
      </header>

      <!-- Post of the day -------------------------------------------------- -->
      <section v-if="featuredPost" class="spotlight rise" :style="riseDelay(1)">
        <div class="spotlight-head">
          <span class="spotlight-flag">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
              <path d="m12 3 2.6 5.6 6.1.8-4.5 4.2 1.2 6-5.4-3-5.4 3 1.2-6L3.3 9.4l6.1-.8L12 3Z" />
            </svg>
            Featured post of the day
          </span>
          <span class="spotlight-date">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" aria-hidden="true">
              <rect x="3.5" y="5" width="17" height="15" rx="2" stroke="currentColor" stroke-width="1.6" />
              <path d="M3.5 10h17M8 3.5v3M16 3.5v3" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" />
            </svg>
            {{ todayLabel }}
          </span>
        </div>

        <div class="spotlight-body">
          <span class="tile tile-lg" aria-hidden="true">{{ tagInitial(postCategory(featuredPost)) }}</span>

          <div class="spotlight-text">
            <p class="meta-line">
              <b>#{{ postCategory(featuredPost) }}</b>
              <i aria-hidden="true">•</i>
              <span>Anonymous</span>
            </p>
            <h2>{{ postBody(featuredPost) }}</h2>
            <p class="spotlight-sub">Posted {{ timeAgo(featuredPost.reviewed_at) }}</p>
          </div>

          <WallVote
            stacked
            class="spotlight-vote"
            :up="voteTally(featuredPost).up"
            :down="voteTally(featuredPost).down"
            :yours="voteFor(featuredPost).yours"
            @vote="(value) => castVote(featuredPost, value)"
          />

          <Link
            :href="route('wall.show', featuredPost.id)"
            class="btn btn-green btn-sm spotlight-read"
            @click="markOpenedFromFeed"
          >
            Read post <span aria-hidden="true">&rarr;</span>
          </Link>
        </div>
      </section>

      <!-- Hashtag leaderboard ---------------------------------------------- -->
      <section class="board rise" :style="riseDelay(2)" aria-labelledby="board-heading">
        <div class="board-head">
          <div>
            <p id="board-heading" class="card-kicker">Community leaderboard</p>
            <p class="board-total">{{ formatCount(voteTotal) }} {{ voteTotal === 1 ? 'vote' : 'votes' }} cast</p>
          </div>

          <div class="board-tabs" role="group" aria-label="Leaderboard period">
            <button
              v-for="tab in BOARD_TABS"
              :key="tab.id"
              type="button"
              :aria-pressed="boardTab === tab.id"
              :class="{ active: boardTab === tab.id }"
              @click="boardTab = tab.id"
            >
              {{ tab.label }}
            </button>
          </div>
        </div>

        <ol v-if="boardRows.length" class="board-list">
          <li v-for="(row, index) in boardRows" :key="row.id" :class="{ lead: index < 3 }">
            <span class="board-rank">{{ index + 1 }}</span>
            <span class="tile" aria-hidden="true">{{ tagInitial(postCategory(row)) }}</span>

            <div class="board-text">
              <p class="meta-line">
                <b>#{{ postCategory(row) }}</b>
                <i aria-hidden="true">•</i>
                <span>Anonymous</span>
              </p>
              <Link class="board-name" :href="route('wall.show', row.id)" @click="markOpenedFromFeed">
                {{ excerpt(postBody(row), 64) }}
              </Link>
              <p class="board-sub">Posted {{ timeAgo(row.reviewed_at) }}</p>
            </div>

            <WallVote
              stacked
              :up="voteTally(row).up"
              :down="voteTally(row).down"
              :yours="voteFor(row).yours"
              @vote="(value) => castVote(row, value)"
            />
          </li>
        </ol>

        <p v-else class="empty">
          {{ boardTab === 'all'
            ? 'No votes yet. Upvote a post and it lands here.'
            : `Nothing posted ${boardTabLabel} has been voted up yet.` }}
        </p>
      </section>

      <!-- Feed -------------------------------------------------------------- -->
      <div id="latest" class="feed-head rise" :style="riseDelay(3)">
        <div>
          <h2>Fresh from the wall</h2>
          <p>Newer submissions from the community, straight out of the review queue.</p>
        </div>
        <a href="#hashtags" class="link-green">Browse hashtags <span aria-hidden="true">&rarr;</span></a>
      </div>

      <section
        id="composer"
        class="composer-trigger rise"
        :style="riseDelay(3)"
        role="button"
        tabindex="0"
        aria-label="Create an anonymous post"
        @click="openComposerModal"
        @keydown.enter="openComposerModal"
        @keydown.space.prevent="openComposerModal"
      >
        <img src="/images/branding/bsufw-mark-64.png" alt="" class="composer-avatar" />
        <span class="composer-trigger-text">Share something anonymously…</span>
        <span class="composer-trigger-photo" aria-hidden="true">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none">
            <rect x="3" y="4" width="18" height="16" rx="3" stroke="currentColor" stroke-width="1.5" />
            <circle cx="8.5" cy="10" r="1.6" fill="currentColor" />
            <path d="m4 17 5-5 4 4 3-3 4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" />
          </svg>
        </span>
        <span class="composer-post">Post</span>
      </section>

      <div class="feed-tabs" role="group" aria-label="Sort the feed">
        <button
          v-for="option in FEED_SORTS"
          :key="option.id"
          type="button"
          :class="{ active: feedSort === option.id }"
          :aria-pressed="feedSort === option.id"
          @click="feedSort = option.id"
        >
          {{ option.label }}
        </button>
      </div>

      <p v-if="voteError" class="vote-error" role="status">{{ voteError }}</p>

      <p v-if="sortedPosts.length === 0" class="empty">
        {{ posts.length === 0 ? 'No approved posts yet.' : 'No posts match your search.' }}
      </p>

      <!-- One column, newest first, each post a row that opens its own page —
           the shape of a link aggregator's feed. -->
      <div v-else class="feed">
        <article
          v-for="(post, index) in sortedPosts"
          :id="`post-${post.id}`"
          :key="post.id"
          class="post rise"
          :class="{ 'is-featured': featuredPost && post.id === featuredPost.id }"
          :style="riseDelay(index + 4)"
          @click="openPost(post, $event)"
        >
          <div class="post-head">
            <span class="tile tile-sm post-tile" aria-hidden="true">{{ tagInitial(postCategory(post)) }}</span>
            <button type="button" class="post-tag" @click="applyTag(postCategory(post))">#{{ postCategory(post) }}</button>
            <i aria-hidden="true">•</i>
            <time :datetime="post.reviewed_at">{{ timeAgo(post.reviewed_at) }}</time>
            <span v-if="featuredPost && post.id === featuredPost.id" class="post-flag">Featured</span>
          </div>

          <Link
            :href="route('wall.show', post.id)"
            class="post-link"
            @click="markOpenedFromFeed"
          >
            <p :ref="registerContent(post.id)" class="post-content">{{ postBody(post) }}</p>
          </Link>
          <Link
            v-if="overflowingPosts[post.id]"
            :href="route('wall.show', post.id)"
            class="post-seemore"
            @click="markOpenedFromFeed"
          >
            Read more
          </Link>

          <div v-if="post.image_urls?.length" class="post-media">
            <WallMedia :urls="post.image_urls" />
          </div>

          <div class="post-actions">
            <WallVote
              class="pill-vote"
              :up="voteTally(post).up"
              :down="voteTally(post).down"
              :yours="voteFor(post).yours"
              @vote="(value) => castVote(post, value)"
            />

            <Link
              :href="`${route('wall.show', post.id)}#comments`"
              class="pill"
              :aria-label="commentLabel(post.comment_count ?? 0)"
              @click="markOpenedFromFeed"
            >
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="M20 12a8 8 0 0 1-11.6 7.1L4 20l1-4.1A8 8 0 1 1 20 12Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" />
              </svg>
              <span>{{ formatCount(post.comment_count ?? 0) }}</span>
            </Link>

            <button type="button" class="pill" @click="sharePost(post)">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="M12 4v11M7.5 8.5 12 4l4.5 4.5M5 14v4.5A1.5 1.5 0 0 0 6.5 20h11a1.5 1.5 0 0 0 1.5-1.5V14" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" />
              </svg>
              <span class="pill-label">Share</span>
            </button>

            <button
              type="button"
              class="pill"
              :class="{ active: isSaved(post) }"
              :aria-pressed="isSaved(post)"
              :aria-label="isSaved(post) ? 'Saved' : 'Save'"
              @click="toggleSave(post)"
            >
              <svg width="16" height="16" viewBox="0 0 24 24" :fill="isSaved(post) ? 'currentColor' : 'none'" aria-hidden="true">
                <path d="M6 4h12v16l-6-4-6 4V4Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" />
              </svg>
              <span class="pill-label">{{ isSaved(post) ? 'Saved' : 'Save' }}</span>
            </button>
          </div>
        </article>
      </div>
    </div>

    <!-- Rail ---------------------------------------------------------------- -->
    <template #rail>
      <p class="rail-stat">
        <span>Wall posts</span>
        <strong>{{ formatCount(totalPosts) }}</strong>
        <i>· {{ postsToday }} today</i>
      </p>

      <section id="hashtags" class="rail-card">
        <div class="rail-head">
          <h2>Hashtags</h2>
          <button v-if="search" type="button" class="rail-all" @click="search = ''">Clear</button>
          <span v-else class="rail-all muted">All</span>
        </div>

        <div v-if="tagCounts.length" class="tag-grid">
          <button
            v-for="entry in tagCounts"
            :key="entry.tag"
            type="button"
            class="tag-cell"
            :class="{ active: search === entry.tag }"
            @click="applyTag(entry.tag)"
          >
            <span class="tile tile-sm" aria-hidden="true">{{ tagInitial(entry.tag) }}</span>
            <span class="tag-cell-text">
              <b>{{ entry.tag }}</b>
              <small>{{ formatCount(entry.count) }} posted</small>
            </span>
          </button>
        </div>
        <p v-else class="empty">No hashtags in use yet.</p>
      </section>

      <section class="rail-card">
        <div class="rail-head">
          <h2>Wall at a glance</h2>
        </div>
        <ul class="rail-stats">
          <li><span>Total posts</span><strong>{{ formatCount(totalPosts) }}</strong></li>
          <li><span>With media</span><strong>{{ formatCount(withPhotos) }}</strong></li>
          <li><span>Text only</span><strong>{{ formatCount(textOnly) }}</strong></li>
          <li><span>Posted today</span><strong>{{ formatCount(postsToday) }}</strong></li>
        </ul>
      </section>

      <section class="rail-card rail-promo">
        <h2>Before you post</h2>
        <ol class="rail-rules">
          <li><b>Be respectful.</b> No hate, harassment, or personal attacks.</li>
          <li><b>Keep names out of it.</b> Protect yourself and everyone else.</li>
          <li><b>Keep it real.</b> Genuine thoughts beat ragebait.</li>
          <li><b>Every post is read.</b> A human reviews it before it goes live.</li>
        </ol>
        <button type="button" class="btn btn-green btn-block" @click="openComposerModal">
          Write a post <span aria-hidden="true">&rarr;</span>
        </button>
      </section>

      <section class="rail-card">
        <div class="rail-head">
          <h2>Other tools</h2>
          <Link href="/tools" class="rail-all">See all</Link>
        </div>
        <ul class="rail-apps">
          <li v-for="app in SIDEBAR_APPS" :key="app.id">
            <a :href="app.url" target="_blank" rel="noopener noreferrer">
              <img v-if="app.logo" :src="app.logo" alt="" loading="lazy" decoding="async" />
              <span v-else class="tile tile-sm" aria-hidden="true">{{ app.mark }}</span>
              <span class="rail-app-text">
                <b>{{ app.name }}</b>
                <small>{{ app.host }}</small>
              </span>
            </a>
          </li>
        </ul>
      </section>
    </template>
  </DirectoryLayout>

  <Teleport to="body">
    <p v-if="notice" class="wall-toast" role="status">{{ notice }}</p>
  </Teleport>

  <Teleport to="body">
    <div v-if="composerModalOpen" class="composer-modal-overlay" @click.self="closeComposerModal">
      <div class="composer-modal" role="dialog" aria-modal="true" aria-label="Create post">
        <div class="composer-modal-header">
          <h3>Create post</h3>
          <button type="button" class="composer-modal-close" aria-label="Close" @click="closeComposerModal">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
              <path d="M6 6l12 12M18 6 6 18" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" />
            </svg>
          </button>
        </div>

        <div class="composer-modal-user">
          <img src="/images/branding/bsufw-mark-64.png" alt="" class="composer-avatar" />
          <div class="composer-modal-user-text">
            <span class="composer-modal-name">BSU Freedom Wall</span>
            <span class="composer-modal-sub">Anonymous · reviewed before posting</span>
          </div>
        </div>

        <form class="composer-form" @submit.prevent="onComposerSubmit">
          <textarea
            ref="composerTextarea"
            v-model="composerForm.content"
            rows="5"
            placeholder="What's on your mind?"
            class="composer-modal-textarea"
          ></textarea>

          <div class="composer-tags">
            <p class="composer-tags-label">
              Pick a hashtag or write your own <span class="composer-tags-required">required</span>
            </p>
            <div class="composer-tag-row">
              <button
                v-for="category in categories"
                :key="category"
                type="button"
                class="composer-tag"
                :class="{ active: composerForm.category === category }"
                :aria-pressed="composerForm.category === category"
                @click="selectCategory(category)"
              >
                #{{ category }}
              </button>
              <button
                type="button"
                class="composer-tag composer-tag-custom"
                :class="{ active: customTagOpen }"
                :aria-pressed="customTagOpen"
                @click="toggleCustomTag"
              >
                + your own
              </button>
            </div>

            <div v-if="customTagOpen" class="composer-custom-tag">
              <span class="composer-custom-tag-hash" aria-hidden="true">#</span>
              <input
                ref="customTagInput"
                v-model="customTag"
                type="text"
                class="composer-custom-tag-input"
                :maxlength="MAX_HASHTAG_LENGTH"
                placeholder="your-hashtag"
                aria-label="Write your own hashtag"
                autocomplete="off"
                @input="onCustomTagInput"
              />
            </div>

            <p v-if="customTagError" class="composer-tags-error">{{ customTagError }}</p>
            <p v-else-if="composerForm.category" class="composer-tags-hint">
              #{{ composerForm.category }} will be added to the end of your post.
            </p>
          </div>

          <label class="composer-attach-row">
            <span>
              {{ composerForm.images.length ? `${attachmentSummary} selected` : 'Add photos or a video' }}
            </span>
            <span class="composer-attach-icon">
              <input
                ref="fileInput"
                type="file"
                :accept="ACCEPTED_UPLOAD_TYPES"
                multiple
                @change="onComposerFileChange"
              />
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <rect x="3" y="4" width="18" height="16" rx="3" stroke="currentColor" stroke-width="1.4" />
                <circle cx="8.5" cy="10" r="1.6" fill="currentColor" />
                <path d="m4 17 5-5 4 4 3-3 4 4" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" />
              </svg>
            </span>
          </label>

          <ul v-if="composerForm.images.length" class="composer-file-list">
            <li v-for="image in composerForm.images" :key="`${image.name}-${image.lastModified}`">{{ image.name }}</li>
          </ul>
          <p v-else class="composer-attach-hint">
            Up to 4 photos, or one video of {{ MAX_VIDEO_SECONDS }} seconds or less.
          </p>

          <TurnstileWidget @verified="(token) => (composerForm.captchaToken = token)" />

          <p v-if="composerForm.errors.content" class="composer-banner error">{{ composerForm.errors.content }}</p>
          <p v-else-if="composerForm.errors.category" class="composer-banner error">{{ composerForm.errors.category }}</p>
          <p v-else-if="composerForm.errors.captchaToken" class="composer-banner error">{{ composerForm.errors.captchaToken }}</p>
          <p v-else-if="composerForm.errors.images" class="composer-banner error">{{ composerForm.errors.images }}</p>
          <p v-else-if="composerForm.errors['images.0']" class="composer-banner error">{{ composerForm.errors['images.0'] }}</p>
          <p v-if="successMessage" class="composer-banner success">{{ successMessage }}</p>

          <button type="submit" class="composer-modal-submit" :disabled="composerForm.processing || !composerReady">
            {{ composerForm.processing ? 'Posting…' : 'Post anonymously' }}
          </button>
          <p class="composer-terms">
            By posting you agree to the <Link href="/terms">terms of use</Link> and confirm you're 18 or older.
          </p>
        </form>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
/* ==========================================================================
   Wall — directory skin. Cards on a soft canvas, one accent green, hairline
   borders. Everything reads the --d-* tokens in app.css so dark mode is a
   palette swap rather than a second stylesheet.
   ========================================================================== */

.wall {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  /* The main column is narrower than the viewport, so the breakpoints below
     measure this element rather than the window. */
  container: wall / inline-size;
}

/* --- Shared furniture ----------------------------------------------------- */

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
  transition: background 0.15s ease, border-color 0.15s ease, transform 0.15s var(--b-ease);
}

.btn-green {
  background: var(--d-green);
  color: var(--d-green-ink);
}

.btn-green:hover {
  background: var(--d-green-hover);
}

.btn-plain {
  background: var(--d-card);
  border-color: var(--d-line);
  color: var(--d-ink);
}

.btn-plain:hover {
  border-color: var(--d-line-strong);
}

.btn-sm {
  padding: 0.5rem 0.85rem;
  font-size: 0.82rem;
}

.btn-block {
  width: 100%;
  margin-top: 0.9rem;
}

.link-green {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  font-size: 0.84rem;
  font-weight: 650;
  color: var(--d-green-text);
  text-decoration: none;
  white-space: nowrap;
}

.link-green:hover {
  text-decoration: underline;
}

.card-kicker {
  margin: 0;
  font-size: 0.75rem;
  font-weight: 600;
  color: var(--d-muted);
}

.meta-line {
  display: flex;
  align-items: center;
  gap: 0.35rem;
  margin: 0;
  font-size: 0.66rem;
  font-weight: 700;
  letter-spacing: 0.07em;
  text-transform: uppercase;
  color: var(--d-muted);
}

.meta-line b {
  color: var(--d-green-text);
  font-weight: 700;
}

.meta-line i {
  font-style: normal;
  color: var(--d-faint);
}

.tile {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2.3rem;
  height: 2.3rem;
  flex-shrink: 0;
  border-radius: var(--d-r-md);
  background: var(--d-green);
  color: var(--d-green-ink);
  font-size: 0.95rem;
  font-weight: 800;
  line-height: 1;
}

.tile-lg {
  width: 2.9rem;
  height: 2.9rem;
  font-size: 1.15rem;
  border-radius: var(--d-r-lg);
}

.tile-sm {
  width: 1.65rem;
  height: 1.65rem;
  font-size: 0.72rem;
  border-radius: var(--d-r-sm);
}

.empty {
  margin: 0;
  padding: 1.4rem;
  background: var(--d-card);
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-lg);
  font-size: 0.88rem;
  color: var(--d-muted);
  text-align: center;
}

/* --- Hero ----------------------------------------------------------------- */

.hero {
  padding: 1.5rem 0 0.5rem;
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
  max-width: 46ch;
  font-size: 0.95rem;
  line-height: 1.6;
  color: var(--d-muted);
}

.hero-actions {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  flex-wrap: wrap;
  margin-top: 1.35rem;
}

.hero-proof {
  display: flex;
  align-items: center;
  gap: 0.55rem;
  margin: 0 0 0 0.35rem;
  font-size: 0.8rem;
  font-weight: 650;
  color: var(--d-muted);
}

.proof-stack {
  display: inline-flex;
}

.proof-stack i {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 1.7rem;
  height: 1.7rem;
  margin-left: -0.5rem;
  border-radius: 50%;
  border: 2px solid var(--d-canvas);
  background: var(--d-green);
  color: var(--d-green-ink);
  font-size: 0.66rem;
  font-style: normal;
  font-weight: 800;
}

.proof-stack i:first-child {
  margin-left: 0;
}

/* --- Post of the day ------------------------------------------------------ */

.spotlight {
  padding: 0.85rem 1.1rem 1.1rem;
  background: linear-gradient(135deg, var(--d-green-tint), var(--d-green-tint-2));
  border: 1px solid var(--d-green-tint-line);
  border-radius: var(--d-r-lg);
}

.spotlight-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  flex-wrap: wrap;
  margin-bottom: 0.85rem;
}

.spotlight-flag,
.spotlight-date {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  font-size: 0.66rem;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
}

.spotlight-flag {
  color: var(--d-green-text);
}

.spotlight-date {
  color: var(--d-muted);
}

.spotlight-body {
  display: flex;
  align-items: center;
  gap: 0.8rem;
}

.spotlight-text {
  flex: 1;
  min-width: 0;
}

.spotlight-text h2 {
  margin: 0.25rem 0 0.2rem;
  font-size: 1.15rem;
  font-weight: 750;
  letter-spacing: -0.02em;
  line-height: 1.3;
  color: var(--d-ink);
  /* The whole post, line breaks and all: it is the one card on the page that
     exists to be read, so cutting it short defeats it. */
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.spotlight-sub {
  margin: 0;
  font-size: 0.78rem;
  color: var(--d-muted);
}

/* --- Vote errors ---------------------------------------------------------- */
/* The vote pill itself lives in Components/WallVote.vue. */

.vote-error {
  margin: 0;
  padding: 0.6rem 0.9rem;
  background: #fee2e2;
  border-radius: var(--d-r-md);
  font-size: 0.82rem;
  color: #991b1b;
}

/* --- Leaderboard ---------------------------------------------------------- */

.board {
  background: var(--d-card);
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-lg);
  box-shadow: var(--d-shadow);
  overflow: hidden;
}

.board-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  flex-wrap: wrap;
  padding: 1rem 1.1rem;
}

.board-total {
  margin: 0.15rem 0 0;
  font-size: 1.15rem;
  font-weight: 800;
  letter-spacing: -0.025em;
  color: var(--d-ink);
}

.board-tabs {
  display: inline-flex;
  gap: 0.15rem;
  padding: 0.2rem;
  background: var(--d-soft);
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-pill);
}

.board-tabs button {
  padding: 0.35rem 0.7rem;
  border: 0;
  border-radius: var(--d-r-pill);
  background: none;
  font: inherit;
  font-size: 0.76rem;
  font-weight: 600;
  color: var(--d-muted);
  cursor: pointer;
  white-space: nowrap;
  transition: background 0.15s ease, color 0.15s ease;
}

.board-tabs button:hover {
  color: var(--d-ink);
}

.board-tabs button.active {
  background: var(--d-card);
  color: var(--d-ink);
  box-shadow: var(--d-shadow);
}

.board-list {
  margin: 0;
  padding: 0;
  list-style: none;
  border-top: 1px solid var(--d-line);
}

.board-list li {
  display: flex;
  align-items: center;
  gap: 0.7rem;
  padding: 0.7rem 1.1rem 0.7rem 0.85rem;
  border-bottom: 1px solid var(--d-line);
}

.board-list li:last-child {
  border-bottom: 0;
}

.board-list li.lead {
  background: linear-gradient(90deg, var(--d-green-tint-2), transparent 55%);
}

.board-rank {
  width: 1rem;
  flex-shrink: 0;
  font-size: 0.8rem;
  font-weight: 700;
  color: var(--d-faint);
  text-align: center;
}

.board-text {
  flex: 1;
  min-width: 0;
}

.board-name {
  display: block;
  margin: 0.1rem 0 0.05rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 0.92rem;
  font-weight: 700;
  letter-spacing: -0.015em;
  color: var(--d-ink);
  text-decoration: none;
}

a.board-name:hover {
  color: var(--d-green-text);
  text-decoration: underline;
}

.board-sub {
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 0.78rem;
  color: var(--d-muted);
}

/* --- Feed ----------------------------------------------------------------- */

.feed-head {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 1rem;
  margin-top: 1.4rem;
}

.feed-head h2 {
  margin: 0;
  font-size: 1.45rem;
  font-weight: 800;
  letter-spacing: -0.03em;
  color: var(--d-ink);
}

.feed-head p {
  margin: 0.3rem 0 0;
  font-size: 0.86rem;
  color: var(--d-muted);
}

.composer-trigger {
  display: flex;
  align-items: center;
  gap: 0.65rem;
  padding: 0.7rem 0.75rem 0.7rem 0.7rem;
  background: var(--d-card);
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-pill);
  box-shadow: var(--d-shadow);
  cursor: pointer;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

.composer-trigger:hover,
.composer-trigger:focus-visible {
  border-color: var(--d-green);
  box-shadow: var(--d-shadow-lift);
  outline: none;
}

.composer-avatar {
  width: 2.1rem;
  height: 2.1rem;
  border-radius: 50%;
  object-fit: cover;
  flex-shrink: 0;
}

.composer-trigger-text {
  flex: 1;
  min-width: 0;
  font-size: 0.88rem;
  color: var(--d-muted);
}

.composer-trigger-photo {
  display: inline-flex;
  color: var(--d-muted);
}

.composer-post {
  padding: 0.4rem 0.9rem;
  border-radius: var(--d-r-pill);
  background: var(--d-green);
  color: var(--d-green-ink);
  font-size: 0.8rem;
  font-weight: 700;
}

/* Sort tabs over the feed: plain words, the active one underlined. */
.feed-tabs {
  display: flex;
  gap: 1.2rem;
  border-bottom: 1px solid var(--d-line);
}

.feed-tabs button {
  position: relative;
  padding: 0.55rem 0 0.65rem;
  border: 0;
  background: none;
  font: inherit;
  font-size: 0.86rem;
  font-weight: 650;
  color: var(--d-muted);
  cursor: pointer;
  transition: color 0.15s ease;
}

.feed-tabs button:hover {
  color: var(--d-ink);
}

.feed-tabs button.active {
  color: var(--d-ink);
}

.feed-tabs button.active::after {
  content: '';
  position: absolute;
  left: 0;
  right: 0;
  bottom: -1px;
  height: 2px;
  border-radius: 2px;
  background: var(--d-green);
}

/* The feed is one column of rows on the page canvas, split by hairlines. A
   row lights up on hover and the whole of it opens the post. */
.feed {
  display: flex;
  flex-direction: column;
}

.post {
  position: relative;
  display: flex;
  flex-direction: column;
  gap: 0.55rem;
  margin: 0 -0.75rem;
  padding: 0.8rem 0.75rem 0.75rem;
  border-radius: var(--d-r-lg);
  cursor: pointer;
  transition: background 0.15s ease;
}

/* The divider sits inside the row's padding so it lines up with the text,
   not with the hover box. */
.post + .post::before {
  content: '';
  position: absolute;
  top: 0;
  left: 0.75rem;
  right: 0.75rem;
  height: 1px;
  background: var(--d-line);
}

.post:hover {
  background: var(--d-card);
}

.post:hover::before,
.post:hover + .post::before {
  opacity: 0;
}

.post-head {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.76rem;
  color: var(--d-muted);
}

.post-head i {
  font-style: normal;
  color: var(--d-faint);
}

.post-tile {
  width: 1.5rem;
  height: 1.5rem;
  border-radius: 50%;
  font-size: 0.66rem;
}

.post-tag {
  position: relative;
  padding: 0;
  border: 0;
  background: none;
  font: inherit;
  font-weight: 700;
  color: var(--d-ink);
  cursor: pointer;
}

.post-tag:hover {
  color: var(--d-green-text);
  text-decoration: underline;
}

.post-flag {
  margin-left: auto;
  padding: 0.12rem 0.5rem;
  border-radius: var(--d-r-pill);
  background: var(--d-green-tint);
  font-size: 0.66rem;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: var(--d-green-text);
}

.post-link {
  display: block;
  color: inherit;
  text-decoration: none;
}

.post-content {
  display: -webkit-box;
  margin: 0;
  -webkit-line-clamp: 6;
  line-clamp: 6;
  -webkit-box-orient: vertical;
  overflow: hidden;
  font-size: 0.95rem;
  line-height: 1.55;
  color: var(--d-ink);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.post-seemore {
  align-self: flex-start;
  margin-top: -0.3rem;
  font-size: 0.78rem;
  font-weight: 650;
  color: var(--d-green-text);
  text-decoration: none;
}

.post-seemore:hover {
  text-decoration: underline;
}

.post-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.45rem;
  margin-top: 0.1rem;
}

/* Every control in the bar is the same soft pill, the vote pill included —
   two classes deep so it outranks the vote component's own border. */
.post-actions .pill,
.post-actions .pill-vote {
  height: 2rem;
  border: 0;
  border-radius: var(--d-r-pill);
  background: var(--d-soft);
}

.post:hover .post-actions .pill,
.post:hover .post-actions .pill-vote {
  background: var(--d-canvas);
}

.pill {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0 0.8rem;
  font: inherit;
  font-size: 0.78rem;
  font-weight: 650;
  color: var(--d-ink);
  text-decoration: none;
  cursor: pointer;
  transition: background 0.15s ease, color 0.15s ease;
}

.post .post-actions .pill:hover {
  background: var(--d-line);
}

.pill.active {
  color: var(--d-green-text);
}

.wall-toast {
  position: fixed;
  z-index: 70;
  left: 50%;
  bottom: 1.4rem;
  margin: 0;
  padding: 0.6rem 1rem;
  border-radius: var(--d-r-pill);
  background: var(--d-ink);
  box-shadow: var(--d-shadow-lift);
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--d-canvas);
  transform: translateX(-50%);
}

/* --- Rail ----------------------------------------------------------------- */

.rail-stat {
  display: flex;
  align-items: baseline;
  gap: 0.4rem;
  margin: 0 0 0.1rem;
  padding: 0 0.2rem;
  font-size: 0.7rem;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: var(--d-faint);
}

.rail-stat strong {
  font-size: 0.9rem;
  letter-spacing: -0.01em;
  color: var(--d-ink);
}

.rail-stat i {
  font-style: normal;
  letter-spacing: 0.02em;
  text-transform: none;
  font-weight: 600;
}

.rail-card {
  padding: 0.9rem 0.95rem 1rem;
  background: var(--d-card);
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-lg);
  box-shadow: var(--d-shadow);
}

/* Inside a rail card the shared empty state would read as a card in a card. */
.rail-card .empty {
  padding: 0.3rem 0;
  border: 0;
  background: none;
  font-size: 0.8rem;
  text-align: left;
}

.rail-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  margin-bottom: 0.75rem;
}

.rail-head h2 {
  margin: 0;
  font-size: 0.92rem;
  font-weight: 750;
  letter-spacing: -0.015em;
  color: var(--d-ink);
}

.rail-all {
  padding: 0;
  text-decoration: none;
  border: 0;
  background: none;
  font: inherit;
  font-size: 0.78rem;
  font-weight: 650;
  color: var(--d-green-text);
  cursor: pointer;
}

.rail-all.muted {
  color: var(--d-faint);
  cursor: default;
}

.tag-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.3rem;
}

.tag-cell {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  padding: 0.4rem;
  border: 1px solid transparent;
  border-radius: var(--d-r-md);
  background: none;
  font: inherit;
  text-align: left;
  cursor: pointer;
  transition: background 0.15s ease, border-color 0.15s ease;
}

.tag-cell:hover {
  background: var(--d-soft);
}

.tag-cell.active {
  border-color: var(--d-green);
  background: var(--d-green-tint);
}

.tag-cell-text {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.tag-cell-text b {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 0.78rem;
  font-weight: 650;
  color: var(--d-ink);
}

.tag-cell-text small {
  font-size: 0.68rem;
  color: var(--d-muted);
}

.rail-apps {
  margin: 0;
  padding: 0;
  list-style: none;
}

.rail-apps a {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  padding: 0.4rem;
  border-radius: var(--d-r-md);
  text-decoration: none;
  transition: background 0.15s ease;
}

.rail-apps a:hover {
  background: var(--d-soft);
}

.rail-apps img {
  width: 1.65rem;
  height: 1.65rem;
  flex-shrink: 0;
  border-radius: var(--d-r-sm);
  object-fit: cover;
  background: var(--d-soft);
}

.rail-app-text {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.rail-app-text b {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 0.8rem;
  font-weight: 650;
  color: var(--d-ink);
}

.rail-app-text small {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 0.68rem;
  color: var(--d-muted);
}

.rail-stats {
  margin: 0;
  padding: 0;
  list-style: none;
}

.rail-stats li {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0.38rem 0;
  border-bottom: 1px dashed var(--d-line);
  font-size: 0.82rem;
  color: var(--d-muted);
}

.rail-stats li:last-child {
  border-bottom: 0;
}

.rail-stats strong {
  font-weight: 700;
  color: var(--d-ink);
}

.rail-promo h2 {
  margin: 0 0 0.6rem;
  font-size: 0.92rem;
  font-weight: 750;
  letter-spacing: -0.015em;
  color: var(--d-ink);
}

.rail-rules {
  margin: 0;
  padding-left: 1.05rem;
  font-size: 0.8rem;
  line-height: 1.5;
  color: var(--d-muted);
}

.rail-rules li {
  margin-bottom: 0.4rem;
}

.rail-rules b {
  color: var(--d-ink);
  font-weight: 650;
}

/* --- Composer modal ------------------------------------------------------- */

.composer-modal-overlay {
  position: fixed;
  inset: 0;
  z-index: 90;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1.25rem;
  background: var(--d-scrim);
  overflow-y: auto;
}

.composer-modal {
  width: min(34rem, 100%);
  max-height: 90vh;
  overflow-y: auto;
  padding: 1.1rem 1.2rem 1.3rem;
  background: var(--d-card);
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-xl);
  box-shadow: var(--d-shadow-lift);
  animation: modal-in 0.2s var(--b-ease);
}

@keyframes modal-in {
  from {
    opacity: 0;
    transform: translateY(8px);
  }
}

.composer-modal-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding-bottom: 0.8rem;
  border-bottom: 1px solid var(--d-line);
}

.composer-modal-header h3 {
  margin: 0;
  font-size: 1.05rem;
  font-weight: 750;
  letter-spacing: -0.02em;
  color: var(--d-ink);
}

.composer-modal-close {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 1.9rem;
  height: 1.9rem;
  border: 1px solid var(--d-line);
  border-radius: 50%;
  background: var(--d-card);
  color: var(--d-muted);
  cursor: pointer;
}

.composer-modal-close:hover {
  color: var(--d-ink);
  border-color: var(--d-line-strong);
}

.composer-modal-user {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  padding: 0.9rem 0;
}

.composer-modal-user-text {
  display: flex;
  flex-direction: column;
}

.composer-modal-name {
  font-size: 0.88rem;
  font-weight: 700;
  color: var(--d-ink);
}

.composer-modal-sub {
  font-size: 0.75rem;
  color: var(--d-muted);
}

.composer-form {
  display: flex;
  flex-direction: column;
  gap: 0.85rem;
}

.composer-modal-textarea {
  width: 100%;
  padding: 0.8rem 0.9rem;
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-md);
  background: var(--d-soft);
  font: inherit;
  font-size: 0.92rem;
  line-height: 1.55;
  color: var(--d-ink);
  resize: vertical;
}

.composer-modal-textarea:focus {
  outline: none;
  border-color: var(--d-green);
  background: var(--d-card);
}

.composer-modal-textarea::placeholder {
  color: var(--d-faint);
}

.composer-tags-label {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  margin: 0 0 0.5rem;
  font-size: 0.78rem;
  font-weight: 650;
  color: var(--d-ink);
}

.composer-tags-required {
  font-size: 0.66rem;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: var(--d-muted);
}

.composer-tag-row {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem;
}

.composer-tag {
  padding: 0.35rem 0.7rem;
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-pill);
  background: var(--d-card);
  font: inherit;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--d-muted);
  cursor: pointer;
  transition: border-color 0.15s ease, color 0.15s ease, background 0.15s ease;
}

.composer-tag:hover {
  border-color: var(--d-green);
  color: var(--d-green-text);
}

.composer-tag.active {
  background: var(--d-green);
  border-color: var(--d-green);
  color: var(--d-green-ink);
}

.composer-custom-tag {
  display: flex;
  align-items: center;
  gap: 0.3rem;
  margin-top: 0.5rem;
  padding: 0.4rem 0.7rem;
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-pill);
  background: var(--d-soft);
}

.composer-custom-tag-hash {
  font-weight: 700;
  color: var(--d-green-text);
}

.composer-custom-tag-input {
  flex: 1;
  min-width: 0;
  border: 0;
  outline: none;
  background: none;
  font: inherit;
  font-size: 0.82rem;
  color: var(--d-ink);
}

.composer-tags-hint,
.composer-tags-error {
  margin: 0.45rem 0 0;
  font-size: 0.76rem;
}

.composer-tags-hint {
  color: var(--d-muted);
}

.composer-tags-error {
  color: #dc2626;
}

.composer-attach-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.6rem;
  padding: 0.6rem 0.8rem;
  border: 1px dashed var(--d-line-strong);
  border-radius: var(--d-r-md);
  font-size: 0.82rem;
  color: var(--d-muted);
  cursor: pointer;
}

.composer-attach-row:hover {
  border-color: var(--d-green);
  color: var(--d-green-text);
}

.composer-attach-icon {
  position: relative;
  display: inline-flex;
}

.composer-attach-icon input[type='file'] {
  position: absolute;
  inset: 0;
  opacity: 0;
  cursor: pointer;
}

.composer-file-list {
  margin: 0;
  padding-left: 1.1rem;
  font-size: 0.78rem;
  color: var(--d-muted);
}

.composer-attach-hint {
  margin: 0;
  font-size: 0.74rem;
  color: var(--d-faint);
}

.composer-banner {
  margin: 0;
  padding: 0.55rem 0.75rem;
  border-radius: var(--d-r-sm);
  font-size: 0.8rem;
}

.composer-banner.error {
  background: #fee2e2;
  color: #991b1b;
}

.composer-banner.success {
  background: var(--d-green-tint);
  color: var(--d-green-text);
}

/* Quiet on purpose. Someone who just wrote a hard post does not need a red
   alarm box; they need a number they can read without feeling caught. */
.support-note {
  margin-bottom: 1.25rem;
  padding: 1rem 1.15rem;
  border: 1px solid var(--d-line);
  border-left: 3px solid var(--d-green);
  border-radius: var(--d-r-md);
  background: var(--d-card);
}

.support-lede {
  margin: 0 0 0.6rem;
  font-size: 0.92rem;
  color: var(--d-ink);
}

.support-note ul {
  margin: 0;
  padding-left: 1.1rem;
  display: grid;
  gap: 0.3rem;
  font-size: 0.86rem;
  color: var(--d-muted);
}

.composer-modal-submit {
  padding: 0.7rem 1rem;
  border: 0;
  border-radius: var(--d-r-md);
  background: var(--d-green);
  font: inherit;
  font-size: 0.88rem;
  font-weight: 700;
  color: var(--d-green-ink);
  cursor: pointer;
  transition: background 0.15s ease;
}

.composer-modal-submit:hover:not(:disabled) {
  background: var(--d-green-hover);
}

.composer-modal-submit:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.composer-terms {
  margin: 0;
  font-size: 0.74rem;
  line-height: 1.5;
  text-align: center;
  color: var(--d-muted);
}

.composer-terms :deep(a) {
  font-weight: 650;
  color: var(--d-green-text);
}

/* --- Motion --------------------------------------------------------------- */

.rise {
  animation: rise 0.5s var(--b-ease) backwards;
  animation-delay: calc(var(--i, 0) * 60ms);
}

@keyframes rise {
  from {
    opacity: 0;
    transform: translateY(10px);
  }
}

/* --- Responsive ----------------------------------------------------------- */

@container wall (max-width: 720px) {
  .hero h1 {
    font-size: 2rem;
  }
}

@container wall (max-width: 560px) {
  .hero h1 {
    font-size: 1.7rem;
  }

  /* On a phone the tile and the vote box beside the text left the post a
     narrow column, and a long one ran for screens. The tile moves up into a
     header beside the tag and the time, the post gets the card's full width,
     and the vote and Read post share a footer row. display: contents lets the
     text's own lines take grid cells of their own. */
  .spotlight-body {
    display: grid;
    grid-template-columns: auto 1fr auto;
    grid-template-areas:
      'tile meta meta'
      'tile sub  sub'
      'body body body'
      'vote vote read';
    align-items: center;
    column-gap: 0.7rem;
    row-gap: 0;
  }

  .spotlight-body > .tile {
    grid-area: tile;
  }

  .spotlight-text {
    display: contents;
  }

  .spotlight-text .meta-line {
    grid-area: meta;
    align-self: end;
  }

  .spotlight-sub {
    grid-area: sub;
    align-self: start;
  }

  .spotlight-text h2 {
    grid-area: body;
    margin: 0.8rem 0 0.9rem;
  }

  /* Back to the plain row pill, the shape it has in a post's action bar. */
  .spotlight-body .spotlight-vote.stacked {
    grid-area: vote;
    justify-self: start;
    flex-direction: row;
    gap: 0.15rem;
    min-width: 0;
    padding: 0.15rem 0.3rem;
    border-radius: var(--d-r-pill);
  }

  .spotlight-read {
    grid-area: read;
  }

  .board-head {
    align-items: flex-start;
    flex-direction: column;
  }

  .board-sub,
  .board-text .meta-line i,
  .board-text .meta-line span {
    display: none;
  }

  .feed-head {
    flex-direction: column;
    align-items: flex-start;
    gap: 0.5rem;
  }

  /* Share and Save keep their icons; the words go so the bar fits one line. */
  .pill-label {
    display: none;
  }
}

@media (prefers-reduced-motion: reduce) {
  .rise,
  .composer-modal {
    animation: none;
  }
}
</style>
