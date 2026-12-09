<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, provide, ref, watch } from 'vue';
import DirectoryLayout from '../Layouts/DirectoryLayout.vue';
import WallCommentNode from '../Components/WallCommentNode.vue';
import WallMedia from '../Components/WallMedia.vue';
import WallVote from '../Components/WallVote.vue';
import { formatDateTime, timeAgo } from '../lib/date';
import { findReply, insertReply, sortReplies } from '../lib/threads';
import {
  cameFromFeed,
  excerpt,
  markFeedStale,
  markOpenedFromFeed,
  plural,
  postBody,
  postCategory,
  postUrl,
  shareLink,
  tagInitial,
  useWallVotes,
} from '../lib/wall';

const props = defineProps({
  post: { type: Object, required: true },
  comments: { type: Array, default: () => [] },
  morePosts: { type: Array, default: () => [] },
  reportReasons: { type: Array, default: () => [] },
  maxCommentLength: { type: Number, default: 2000 },
});

const SORTS = [
  ['top', 'Top'],
  ['newest', 'New'],
  ['oldest', 'Old'],
];

const REASON_LABELS = {
  harassment: 'Harassment or bullying',
  'personal-info': 'Shares personal info',
  spam: 'Spam or advertising',
  hate: 'Hate speech',
  other: 'Something else',
};

const category = computed(() => postCategory(props.post));
const body = computed(() => postBody(props.post));
const pageTitle = computed(() => excerpt(body.value, 60) || `#${category.value}`);

// Read once: whether a feed sits behind this page in history, so Back can
// return to it — scroll position and all — instead of loading it fresh.
const backToFeed = cameFromFeed();

function goBack() {
  if (backToFeed && window.history.length > 1) {
    window.history.back();
  } else {
    router.visit(route('wall'));
  }
}

// --- Post votes and saves --------------------------------------------------

const { seed, voteFor, castVote, voteTally, voteError } = useWallVotes();
seed(props.post);

const savedPosts = ref([]);

onMounted(() => {
  try {
    const stored = JSON.parse(localStorage.getItem('wall-saved') ?? '[]');
    savedPosts.value = Array.isArray(stored) ? stored : [];
  } catch {
    savedPosts.value = [];
  }
});

const isSaved = computed(() => savedPosts.value.includes(props.post.id));

function toggleSave() {
  savedPosts.value = isSaved.value
    ? savedPosts.value.filter((id) => id !== props.post.id)
    : [...savedPosts.value, props.post.id];

  try {
    localStorage.setItem('wall-saved', JSON.stringify(savedPosts.value));
  } catch {
    // Storage blocked: the in-page state still flips.
  }
}

async function sharePost() {
  if (await shareLink(postUrl(props.post), body.value)) flash('Link copied.');
}

// --- Conversation ----------------------------------------------------------

const comments = ref(props.comments);
const commentCount = ref(Number(props.post.comment_count ?? 0));
const sort = ref('top');
const topLevel = computed(() => sortReplies(comments.value, sort.value));

const rootBox = ref(null);
const rootOpen = ref(false);
const rootDraft = ref('');
const rootError = ref('');
const replyingTo = ref(null);
const replyDraft = ref('');
const replyError = ref('');
const posting = ref(false);
const reportedComments = ref([]);
const highlighted = ref(null);
const support = ref(null);

const rootRemaining = computed(() => props.maxCommentLength - rootDraft.value.length);

// Inertia keeps this component alive when one post links to another, so all
// of the page's own state is rebuilt whenever a different post comes in.
watch(
  () => props.post.id,
  () => {
    seed(props.post);
    comments.value = props.comments;
    commentCount.value = Number(props.post.comment_count ?? 0);
    rootOpen.value = false;
    rootDraft.value = '';
    rootError.value = '';
    replyingTo.value = null;
    replyDraft.value = '';
    replyError.value = '';
    reportedComments.value = [];
    highlighted.value = null;
    support.value = null;
  },
);

function openComposer() {
  rootOpen.value = true;
  nextTick(() => {
    document.getElementById('comments')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    rootBox.value?.focus({ preventScroll: true });
  });
}

function cancelRoot() {
  rootDraft.value = '';
  rootError.value = '';
  rootOpen.value = false;
}

function toggleReply(id) {
  replyError.value = '';
  replyingTo.value = replyingTo.value === id ? null : id;
  if (replyingTo.value === null) replyDraft.value = '';
}

async function postComment(parentId, text, errorRef) {
  const trimmed = text.trim();

  if (!trimmed) {
    errorRef.value = 'Write a comment before posting.';
    return false;
  }

  posting.value = true;
  errorRef.value = '';

  try {
    const { data } = await window.axios.post(route('wall.comments.store', props.post.id), {
      body: trimmed,
      parent_id: parentId,
    });

    // The server decides where the comment actually landed — past the indent
    // cap it becomes a sibling — so the tree grows from what came back.
    if (!insertReply(comments.value, data.item)) {
      comments.value.push(data.item);
    }

    commentCount.value = Number(data.commentCount ?? commentCount.value);
    markFeedStale();

    if (data.support) support.value = data.support;
    if (data.held) {
      flash('Your comment is waiting for a quick review before others can see it.');
    }

    return true;
  } catch (error) {
    if (error.response?.status === 422) {
      errorRef.value = error.response.data?.errors?.body?.[0] ?? 'Your comment could not be posted.';
    } else if (error.response?.status === 429) {
      errorRef.value = 'You are commenting too fast. Give it a moment.';
    } else {
      errorRef.value = 'Something went wrong while posting. Try again.';
    }
    return false;
  } finally {
    posting.value = false;
  }
}

async function submitRoot() {
  if (await postComment(null, rootDraft.value, rootError)) {
    rootDraft.value = '';
    rootOpen.value = false;
  }
}

async function submitReply(parentId) {
  if (await postComment(parentId, replyDraft.value, replyError)) {
    replyDraft.value = '';
    replyingTo.value = null;
  }
}

const votingComments = new Set();

async function vote(commentId, value) {
  const node = findReply(comments.value, commentId);
  if (!node || votingComments.has(commentId)) return;

  const before = { score: node.score, your_vote: node.your_vote };
  const next = node.your_vote === value ? 0 : value;
  node.score += next - node.your_vote;
  node.your_vote = next;
  votingComments.add(commentId);

  try {
    const { data } = await window.axios.post(route('wall.comments.vote', commentId), { value });
    node.score = Number(data.score);
    node.your_vote = Number(data.your_vote);
  } catch (error) {
    Object.assign(node, before);
    flash(error.response?.status === 429
      ? 'You are voting too fast. Give it a moment.'
      : 'Your vote did not go through. Try again.');
  } finally {
    votingComments.delete(commentId);
  }
}

async function reportComment(commentId, reason) {
  try {
    await window.axios.post(route('wall.comments.report', commentId), { reason });
    reportedComments.value = [...reportedComments.value, commentId];
    flash('Reported. A moderator will take a look.');
  } catch {
    flash('That report did not go through. Try again.');
  }
}

async function shareComment(commentId) {
  if (await shareLink(`${postUrl(props.post)}#comment-${commentId}`)) flash('Link copied.');
}

provide('wallComments', {
  replyingTo,
  replyDraft,
  replyError,
  posting,
  reportedComments,
  highlighted,
  reportReasons: props.reportReasons,
  maxLength: props.maxCommentLength,
  toggleReply,
  submitReply,
  vote,
  share: shareComment,
  reportComment,
  reasonLabel: (reason) => REASON_LABELS[reason] ?? reason,
});

// A link to #comments opens on the conversation; a link to one comment opens
// on that comment and flashes it so it can be found in a long thread.
onMounted(() => {
  const hash = window.location.hash;
  const match = hash.match(/^#comment-(\d+)$/);

  nextTick(() => {
    if (match) {
      highlighted.value = Number(match[1]);
      document.getElementById(`comment-${match[1]}`)?.scrollIntoView({ block: 'center' });
    } else if (hash === '#comments') {
      document.getElementById('comments')?.scrollIntoView({ block: 'start' });
    }
  });
});

// --- Notices ---------------------------------------------------------------

const notice = ref('');
let noticeTimer = null;

function flash(message) {
  notice.value = message;
  window.clearTimeout(noticeTimer);
  noticeTimer = window.setTimeout(() => { notice.value = ''; }, 4000);
}
</script>

<template>
  <Head :title="pageTitle" />

  <DirectoryLayout hide-search>
    <div class="wp">
      <article class="wp-post">
        <div class="wp-head">
          <button type="button" class="wp-back" aria-label="Back to the wall" @click="goBack">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true">
              <path d="M19 12H5m6-6-6 6 6 6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
          </button>

          <span class="tile" aria-hidden="true">{{ tagInitial(category) }}</span>

          <div class="wp-head-text">
            <p class="wp-meta">
              <b>#{{ category }}</b>
              <i aria-hidden="true">•</i>
              <time :datetime="post.reviewed_at" :title="formatDateTime(post.reviewed_at)">
                {{ timeAgo(post.reviewed_at) }}
              </time>
            </p>
            <p class="wp-author">Anonymous</p>
          </div>
        </div>

        <p class="wp-body">{{ body }}</p>

        <div v-if="post.image_urls?.length" class="wp-media">
          <WallMedia :urls="post.image_urls" tall />
        </div>

        <div class="wp-actions">
          <WallVote
            class="pill-vote"
            :up="voteTally(post).up"
            :down="voteTally(post).down"
            :yours="voteFor(post).yours"
            @vote="(value) => castVote(post, value)"
          />

          <button type="button" class="pill" @click="openComposer">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
              <path d="M20 12a8 8 0 0 1-11.6 7.1L4 20l1-4.1A8 8 0 1 1 20 12Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" />
            </svg>
            <span>{{ commentCount }}</span>
            <span class="sr-only">{{ commentCount === 1 ? 'comment' : 'comments' }}</span>
          </button>

          <button type="button" class="pill" @click="sharePost">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
              <path d="M12 4v11M7.5 8.5 12 4l4.5 4.5M5 14v4.5A1.5 1.5 0 0 0 6.5 20h11a1.5 1.5 0 0 0 1.5-1.5V14" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
            <span>Share</span>
          </button>

          <button type="button" class="pill" :class="{ active: isSaved }" :aria-pressed="isSaved" @click="toggleSave">
            <svg width="16" height="16" viewBox="0 0 24 24" :fill="isSaved ? 'currentColor' : 'none'" aria-hidden="true">
              <path d="M6 4h12v16l-6-4-6 4V4Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" />
            </svg>
            <span>{{ isSaved ? 'Saved' : 'Save' }}</span>
          </button>
        </div>

        <p v-if="voteError" class="wp-error" role="status">{{ voteError }}</p>
      </article>

      <!-- Shown when a comment read as someone in trouble. Quiet on purpose:
           they need a number they can read without feeling caught. -->
      <aside v-if="support" class="support-note" role="status">
        <p class="support-lede">{{ support.message }}</p>
        <ul>
          <li v-for="line in support.lines" :key="line">{{ line }}</li>
        </ul>
      </aside>

      <section id="comments" class="wp-comments" aria-label="Comments">
        <form class="wp-composer" :class="{ open: rootOpen }" @submit.prevent="submitRoot">
          <textarea
            ref="rootBox"
            v-model="rootDraft"
            :rows="rootOpen ? 4 : 1"
            :maxlength="maxCommentLength"
            placeholder="Join the conversation"
            aria-label="Write a comment"
            @focus="rootOpen = true"
            @keydown.esc="cancelRoot"
            @keydown.ctrl.enter="submitRoot"
            @keydown.meta.enter="submitRoot"
          ></textarea>

          <div v-if="rootOpen" class="wp-composer-bar">
            <span class="wp-composer-hint">
              <template v-if="rootRemaining < 200">{{ rootRemaining }} characters left</template>
              <template v-else>Posts as Anonymous and goes live right away.</template>
            </span>
            <button type="button" class="ghost" @click="cancelRoot">Cancel</button>
            <button type="submit" :disabled="posting || !rootDraft.trim()">
              {{ posting ? 'Posting…' : 'Comment' }}
            </button>
          </div>
        </form>
        <p v-if="rootError" class="wp-error">{{ rootError }}</p>

        <div class="wp-sort">
          <label>
            <span>Sort by:</span>
            <select v-model="sort">
              <option v-for="[value, label] in SORTS" :key="value" :value="value">{{ label }}</option>
            </select>
          </label>
          <span class="wp-count">{{ plural(commentCount, 'comment', 'comments') }}</span>
        </div>

        <ul v-if="topLevel.length" class="wp-tree">
          <WallCommentNode v-for="comment in topLevel" :key="comment.id" :comment="comment" :sort="sort" />
        </ul>

        <div v-else class="wp-empty">
          <svg width="34" height="34" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <path d="M20 12a8 8 0 0 1-11.6 7.1L4 20l1-4.1A8 8 0 1 1 20 12Z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round" />
            <path d="M8.5 11h7M8.5 14h4" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" />
          </svg>
          <p class="wp-empty-title">Be the first to comment</p>
          <p>Nobody has said anything here yet. Start the conversation.</p>
        </div>
      </section>
    </div>

    <template #rail>
      <section class="rail-card">
        <div class="rail-about">
          <span class="tile tile-sm" aria-hidden="true">{{ tagInitial(category) }}</span>
          <div>
            <h2>#{{ category }}</h2>
            <p>An anonymous post on the BSU Freedom Wall</p>
          </div>
        </div>
        <ul class="rail-stats">
          <li><span>Upvotes</span><strong>{{ voteTally(post).up }}</strong></li>
          <li><span>Downvotes</span><strong>{{ voteTally(post).down }}</strong></li>
          <li><span>Comments</span><strong>{{ commentCount }}</strong></li>
          <li><span>Posted</span><strong>{{ timeAgo(post.reviewed_at) }}</strong></li>
        </ul>
        <Link :href="route('wall')" class="btn-block">Back to the wall</Link>
      </section>

      <section v-if="morePosts.length" class="rail-card">
        <div class="rail-head">
          <h2>More from the wall</h2>
        </div>
        <ul class="rail-more">
          <li v-for="item in morePosts" :key="item.id">
            <Link :href="route('wall.show', item.id)" @click="markOpenedFromFeed">
              <span class="rail-more-meta">
                <b>#{{ postCategory(item) }}</b>
                <i aria-hidden="true">•</i>
                {{ timeAgo(item.reviewed_at) }}
              </span>
              <span class="rail-more-text">{{ excerpt(postBody(item), 90) }}</span>
              <span class="rail-more-sub">
                {{ plural(item.score, 'point', 'points') }} · {{ plural(item.comment_count, 'comment', 'comments') }}
              </span>
            </Link>
          </li>
        </ul>
      </section>

      <section class="rail-card">
        <div class="rail-head">
          <h2>Before you comment</h2>
        </div>
        <ol class="rail-rules">
          <li><b>Be kind.</b> Disagree with the post, not the person behind it.</li>
          <li><b>Keep names out of it.</b> Comments that name or contact someone are held for review.</li>
          <li><b>Report, don't pile on.</b> Use the ··· menu and a moderator will look.</li>
        </ol>
      </section>
    </template>
  </DirectoryLayout>

  <Teleport to="body">
    <p v-if="notice" class="wp-toast" role="status">{{ notice }}</p>
  </Teleport>
</template>

<style scoped>
/* A post on its own page, laid out the way a link aggregator lays one out:
   the post, its action bar, a composer, then the threaded conversation. Reads
   the --d-* tokens so dark mode is a palette swap. */

.wp {
  display: flex;
  flex-direction: column;
  gap: 1.1rem;
  padding-top: 0.5rem;
}

.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
  white-space: nowrap;
}

.tile {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2.3rem;
  height: 2.3rem;
  flex-shrink: 0;
  border-radius: 50%;
  background: var(--d-green);
  color: var(--d-green-ink);
  font-size: 0.95rem;
  font-weight: 800;
  line-height: 1;
}

.tile-sm {
  width: 2rem;
  height: 2rem;
  font-size: 0.82rem;
}

/* --- The post ------------------------------------------------------------ */

.wp-post {
  display: flex;
  flex-direction: column;
  gap: 0.85rem;
}

.wp-head {
  display: flex;
  align-items: center;
  gap: 0.6rem;
}

.wp-back {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2.2rem;
  height: 2.2rem;
  flex-shrink: 0;
  padding: 0;
  border: 0;
  border-radius: 50%;
  background: var(--d-soft);
  color: var(--d-ink);
  cursor: pointer;
  transition: background 0.15s ease;
}

.wp-back:hover {
  background: var(--d-line);
}

.wp-head-text {
  min-width: 0;
}

.wp-meta {
  display: flex;
  align-items: center;
  gap: 0.35rem;
  margin: 0;
  font-size: 0.8rem;
  color: var(--d-muted);
}

.wp-meta b {
  font-weight: 700;
  color: var(--d-ink);
}

.wp-meta i {
  font-style: normal;
  color: var(--d-faint);
}

.wp-author {
  margin: 0.05rem 0 0;
  font-size: 0.76rem;
  color: var(--d-muted);
}

.wp-body {
  margin: 0;
  font-size: 1.02rem;
  line-height: 1.65;
  color: var(--d-ink);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.wp-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.5rem;
}

/* Every control in the bar is the same soft pill, the vote pill included —
   two classes deep so it outranks the vote component's own border. */
.wp-actions .pill,
.wp-actions .pill-vote {
  height: 2.1rem;
  border: 0;
  border-radius: var(--d-r-pill);
  background: var(--d-soft);
}

.pill {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0 0.85rem;
  font: inherit;
  font-size: 0.8rem;
  font-weight: 650;
  color: var(--d-ink);
  text-decoration: none;
  cursor: pointer;
  transition: background 0.15s ease, color 0.15s ease;
}

.pill:hover {
  background: var(--d-line);
}

.pill.active {
  color: var(--d-green-text);
}

.wp-error {
  margin: 0;
  padding: 0.55rem 0.8rem;
  border-radius: var(--d-r-md);
  background: #fee2e2;
  font-size: 0.82rem;
  color: #991b1b;
}

.support-note {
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
  display: grid;
  gap: 0.3rem;
  margin: 0;
  padding-left: 1.1rem;
  font-size: 0.86rem;
  color: var(--d-muted);
}

/* --- Conversation -------------------------------------------------------- */

.wp-comments {
  display: flex;
  flex-direction: column;
  gap: 0.9rem;
  scroll-margin-top: 6rem;
}

.wp-composer {
  border: 1px solid var(--d-line-strong);
  border-radius: 1.3rem;
  background: var(--d-card);
  transition: border-color 0.15s ease, border-radius 0.15s ease;
}

.wp-composer:hover {
  border-color: var(--d-muted);
}

.wp-composer.open {
  border-radius: var(--d-r-lg);
  border-color: var(--d-green);
}

.wp-composer textarea {
  display: block;
  width: 100%;
  padding: 0.6rem 1rem;
  border: 0;
  background: none;
  font: inherit;
  font-size: 0.9rem;
  line-height: 1.5;
  color: var(--d-ink);
  resize: none;
}

.wp-composer.open textarea {
  resize: vertical;
}

.wp-composer textarea:focus {
  outline: none;
}

.wp-composer textarea::placeholder {
  color: var(--d-muted);
}

.wp-composer-bar {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  padding: 0 0.5rem 0.5rem 1rem;
}

.wp-composer-hint {
  flex: 1;
  min-width: 0;
  font-size: 0.74rem;
  color: var(--d-faint);
}

.wp-composer-bar button {
  padding: 0.45rem 1rem;
  border: 0;
  border-radius: var(--d-r-pill);
  background: var(--d-green);
  font: inherit;
  font-size: 0.8rem;
  font-weight: 700;
  color: var(--d-green-ink);
  cursor: pointer;
  white-space: nowrap;
}

.wp-composer-bar button:hover:not(:disabled) {
  background: var(--d-green-hover);
}

.wp-composer-bar button:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.wp-composer-bar .ghost {
  background: var(--d-soft);
  color: var(--d-ink);
}

.wp-composer-bar .ghost:hover:not(:disabled) {
  background: var(--d-line);
}

.wp-sort {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  font-size: 0.78rem;
  color: var(--d-muted);
}

.wp-sort label {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
}

.wp-sort select {
  padding: 0.3rem 1.8rem 0.3rem 0.65rem;
  border: 0;
  border-radius: var(--d-r-pill);
  background-color: var(--d-soft);
  font: inherit;
  font-size: 0.78rem;
  font-weight: 650;
  color: var(--d-ink);
  cursor: pointer;
}

.wp-count {
  font-weight: 600;
}

.wp-tree {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  margin: 0;
  padding: 0;
}

.wp-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 2.2rem 1rem;
  text-align: center;
  color: var(--d-faint);
}

.wp-empty p {
  margin: 0.25rem 0 0;
  font-size: 0.84rem;
  color: var(--d-muted);
}

.wp-empty .wp-empty-title {
  margin-top: 0.7rem;
  font-size: 0.98rem;
  font-weight: 700;
  color: var(--d-ink);
}

.wp-toast {
  position: fixed;
  z-index: 70;
  left: 50%;
  bottom: 1.4rem;
  max-width: calc(100vw - 2rem);
  margin: 0;
  padding: 0.6rem 1rem;
  border-radius: var(--d-r-pill);
  background: var(--d-ink);
  box-shadow: var(--d-shadow-lift);
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--d-canvas);
  transform: translateX(-50%);
  overflow-wrap: anywhere;
}

/* --- Rail ---------------------------------------------------------------- */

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

.rail-head h2,
.rail-about h2 {
  margin: 0;
  font-size: 0.92rem;
  font-weight: 750;
  letter-spacing: -0.015em;
  color: var(--d-ink);
}

.rail-about {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  margin-bottom: 0.7rem;
}

.rail-about p {
  margin: 0.1rem 0 0;
  font-size: 0.74rem;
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

.btn-block {
  display: flex;
  justify-content: center;
  margin-top: 0.8rem;
  padding: 0.55rem 1rem;
  border-radius: var(--d-r-pill);
  background: var(--d-soft);
  font-size: 0.82rem;
  font-weight: 650;
  color: var(--d-ink);
  text-decoration: none;
  transition: background 0.15s ease;
}

.btn-block:hover {
  background: var(--d-line);
}

.rail-more {
  margin: 0 -0.4rem;
  padding: 0;
  list-style: none;
}

.rail-more li + li {
  border-top: 1px solid var(--d-line);
}

.rail-more a {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  padding: 0.6rem 0.4rem;
  border-radius: var(--d-r-sm);
  text-decoration: none;
  transition: background 0.15s ease;
}

.rail-more a:hover {
  background: var(--d-soft);
}

.rail-more-meta {
  display: flex;
  align-items: center;
  gap: 0.3rem;
  font-size: 0.7rem;
  color: var(--d-muted);
}

.rail-more-meta b {
  font-weight: 700;
  color: var(--d-ink);
}

.rail-more-meta i {
  font-style: normal;
  color: var(--d-faint);
}

.rail-more-text {
  font-size: 0.84rem;
  font-weight: 650;
  line-height: 1.35;
  color: var(--d-ink);
}

.rail-more a:hover .rail-more-text {
  color: var(--d-green-text);
}

.rail-more-sub {
  font-size: 0.7rem;
  color: var(--d-faint);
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
  font-weight: 650;
  color: var(--d-ink);
}
</style>
