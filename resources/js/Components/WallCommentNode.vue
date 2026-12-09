<script setup>
import { computed, inject, nextTick, ref } from 'vue';
import { formatDateTime, timeAgo } from '../lib/date';
import { countReplies, sortReplies } from '../lib/threads';

const props = defineProps({
  comment: { type: Object, required: true },
  sort: { type: String, default: 'top' },
});

// The tree renders itself, so the page hands its actions down once through
// provide instead of re-emitting every event up through each level.
const wall = inject('wallComments');

const collapsed = ref(false);
const menuOpen = ref(false);
const replyBox = ref(null);

const children = computed(() => sortReplies(props.comment.children, props.sort));
const hiddenCount = computed(() => countReplies(props.comment.children));
const isReplying = computed(() => wall.replyingTo.value === props.comment.id);
const reported = computed(() => wall.reportedComments.value.includes(props.comment.id));
const canAct = computed(() => !props.comment.removed && !props.comment.held);

function toggleReply() {
  wall.toggleReply(props.comment.id);
  if (isReplying.value) nextTick(() => replyBox.value?.focus());
}

function report(reason) {
  menuOpen.value = false;
  wall.reportComment(props.comment.id, reason);
}

// The menu closes when focus leaves it, so it never lingers open after a tab
// or a click somewhere else on the page.
function onMenuFocusOut(event) {
  if (!event.currentTarget.contains(event.relatedTarget)) menuOpen.value = false;
}
</script>

<template>
  <li :id="`comment-${comment.id}`" class="cm" :class="{ collapsed, highlighted: wall.highlighted.value === comment.id }">
    <div class="cm-gutter">
      <button
        v-if="collapsed"
        type="button"
        class="cm-expand"
        :aria-label="`Expand comment and ${hiddenCount} ${hiddenCount === 1 ? 'reply' : 'replies'}`"
        @click="collapsed = false"
      >
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" />
        </svg>
      </button>
      <span v-else class="cm-avatar" :class="{ muted: comment.removed }" aria-hidden="true">
        <img v-if="!comment.removed" src="/images/branding/bsufw-mark-64.png" alt="" />
      </span>

      <!-- The thread line. The whole strip is the hit area, so collapsing a
           branch does not take a steady hand on a 1px line. -->
      <button
        v-if="!collapsed"
        type="button"
        class="cm-line"
        aria-label="Collapse this comment"
        @click="collapsed = true"
      ></button>
    </div>

    <div class="cm-main">
      <p class="cm-head">
        <strong v-if="comment.removed" class="cm-removed-name">[removed]</strong>
        <strong v-else>Anonymous</strong>
        <span v-if="comment.is_yours" class="cm-you">you</span>
        <i aria-hidden="true">·</i>
        <time :datetime="comment.created_at" :title="formatDateTime(comment.created_at)">
          {{ timeAgo(comment.created_at) }}
        </time>
        <span v-if="collapsed && hiddenCount" class="cm-folded">
          {{ hiddenCount }} {{ hiddenCount === 1 ? 'reply' : 'replies' }} hidden
        </span>
      </p>

      <template v-if="!collapsed">
        <p v-if="comment.removed" class="cm-text cm-removed">This comment was removed by a moderator.</p>
        <template v-else>
          <p v-if="comment.held" class="cm-held">
            Waiting for a quick review. Only you can see this until a moderator lets it through.
          </p>
          <p class="cm-text">{{ comment.body }}</p>
        </template>

        <div v-if="canAct" class="cm-actions">
          <span class="cm-votes">
            <button
              type="button"
              class="cm-vote up"
              :class="{ on: comment.your_vote === 1 }"
              :aria-pressed="comment.your_vote === 1"
              aria-label="Upvote this comment"
              @click="wall.vote(comment.id, 1)"
            >
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="m6 14 6-6 6 6" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" />
              </svg>
            </button>
            <b :class="{ up: comment.score > 0, down: comment.score < 0 }">{{ comment.score }}</b>
            <button
              type="button"
              class="cm-vote down"
              :class="{ on: comment.your_vote === -1 }"
              :aria-pressed="comment.your_vote === -1"
              aria-label="Downvote this comment"
              @click="wall.vote(comment.id, -1)"
            >
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="m6 10 6 6 6-6" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" />
              </svg>
            </button>
          </span>

          <button type="button" class="cm-action" :aria-expanded="isReplying" @click="toggleReply">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">
              <path d="M20 12a8 8 0 0 1-11.6 7.1L4 20l1-4.1A8 8 0 1 1 20 12Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" />
            </svg>
            Reply
          </button>

          <button type="button" class="cm-action" @click="wall.share(comment.id)">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">
              <path d="M12 4v11M7.5 8.5 12 4l4.5 4.5M5 14v4.5A1.5 1.5 0 0 0 6.5 20h11a1.5 1.5 0 0 0 1.5-1.5V14" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
            <span class="cm-label">Share</span>
          </button>

          <span class="cm-menu-wrap" @focusout="onMenuFocusOut">
            <button
              type="button"
              class="cm-action cm-more"
              :aria-expanded="menuOpen"
              aria-label="More actions"
              @click="menuOpen = !menuOpen"
            >
              <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                <circle cx="5" cy="12" r="1.8" /><circle cx="12" cy="12" r="1.8" /><circle cx="19" cy="12" r="1.8" />
              </svg>
            </button>

            <div v-if="menuOpen" class="cm-menu">
              <p class="cm-menu-title">Report this comment</p>
              <button v-for="reason in wall.reportReasons" :key="reason" type="button" @click="report(reason)">
                {{ wall.reasonLabel(reason) }}
              </button>
            </div>
          </span>

          <span v-if="reported" class="cm-reported">Reported — thanks.</span>
        </div>

        <form v-if="isReplying" class="cm-reply" @submit.prevent="wall.submitReply(comment.id)">
          <textarea
            ref="replyBox"
            v-model="wall.replyDraft.value"
            rows="3"
            :maxlength="wall.maxLength"
            placeholder="Reply anonymously…"
            aria-label="Your reply"
            @keydown.esc="wall.toggleReply(comment.id)"
            @keydown.ctrl.enter="wall.submitReply(comment.id)"
            @keydown.meta.enter="wall.submitReply(comment.id)"
          ></textarea>
          <p v-if="wall.replyError.value" class="cm-error">{{ wall.replyError.value }}</p>
          <div class="cm-reply-actions">
            <button type="button" class="ghost" @click="wall.toggleReply(comment.id)">Cancel</button>
            <button type="submit" :disabled="wall.posting.value || !wall.replyDraft.value.trim()">
              {{ wall.posting.value ? 'Posting…' : 'Reply' }}
            </button>
          </div>
        </form>

        <ul v-if="children.length" class="cm-children">
          <WallCommentNode v-for="child in children" :key="child.id" :comment="child" :sort="sort" />
        </ul>
      </template>
    </div>
  </li>
</template>

<style scoped>
/* Thread layout: a narrow gutter holding the avatar and, under it, the line
   that runs the full height of this comment's branch. Replies render inside
   .cm-main, so each level's gutter sits just right of its parent's line. */

.cm {
  display: grid;
  grid-template-columns: 2rem minmax(0, 1fr);
  column-gap: 0.55rem;
  list-style: none;
  scroll-margin-top: 6rem;
}

.cm-gutter {
  display: flex;
  flex-direction: column;
  align-items: center;
}

.cm-avatar,
.cm-expand {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
  width: 2rem;
  height: 2rem;
  border-radius: 50%;
}

.cm-avatar {
  background: var(--d-soft);
  border: 1px solid var(--d-line);
}

.cm-avatar img {
  width: 1.2rem;
  height: 1.2rem;
  object-fit: contain;
}

.cm-avatar.muted {
  border-style: dashed;
}

.cm-expand {
  width: 1.5rem;
  height: 1.5rem;
  margin-top: 0.1rem;
  padding: 0;
  border: 1px solid var(--d-line-strong);
  background: var(--d-card);
  color: var(--d-muted);
  cursor: pointer;
}

.cm-expand:hover {
  color: var(--d-ink);
  border-color: var(--d-green);
}

.cm-line {
  position: relative;
  flex: 1;
  width: 1rem;
  margin-top: 0.3rem;
  padding: 0;
  border: 0;
  background: none;
  cursor: pointer;
}

.cm-line::before {
  content: '';
  position: absolute;
  top: 0;
  bottom: 0;
  left: 50%;
  width: 1px;
  background: var(--d-line);
  transform: translateX(-50%);
  transition: background 0.15s ease, width 0.15s ease;
}

.cm-line:hover::before,
.cm-line:focus-visible::before {
  width: 2px;
  background: var(--d-green);
}

.cm-line:focus-visible {
  outline: none;
}

.cm-main {
  min-width: 0;
  padding-bottom: 0.35rem;
}

.cm-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.35rem;
  min-height: 2rem;
  margin: 0;
  font-size: 0.78rem;
  color: var(--d-muted);
}

.cm-head strong {
  font-weight: 700;
  color: var(--d-ink);
}

.cm-head .cm-removed-name {
  color: var(--d-faint);
}

.cm-head i {
  font-style: normal;
  color: var(--d-faint);
}

.cm-you {
  padding: 0.05rem 0.4rem;
  border-radius: var(--d-r-pill);
  background: var(--d-green);
  color: var(--d-green-ink);
  font-size: 0.6rem;
  font-weight: 750;
  letter-spacing: 0.05em;
  text-transform: uppercase;
}

.cm-folded {
  color: var(--d-faint);
  font-style: italic;
}

.cm-text {
  margin: 0 0 0.15rem;
  font-size: 0.9rem;
  line-height: 1.55;
  color: var(--d-ink-2);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.cm-removed {
  color: var(--d-faint);
  font-style: italic;
}

.cm-held {
  margin: 0 0 0.35rem;
  padding: 0.4rem 0.6rem;
  border: 1px dashed var(--d-line-strong);
  border-radius: var(--d-r-sm);
  font-size: 0.76rem;
  color: var(--d-muted);
}

.cm-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.15rem;
  margin-left: -0.35rem;
}

.cm-votes {
  display: inline-flex;
  align-items: center;
  gap: 0.1rem;
}

.cm-vote {
  display: inline-flex;
  padding: 0.3rem;
  border: 0;
  border-radius: 50%;
  background: none;
  color: var(--d-muted);
  cursor: pointer;
  transition: color 0.15s ease, background 0.15s ease;
}

.cm-vote:hover {
  background: var(--d-soft);
  color: var(--d-ink);
}

.cm-vote.up.on {
  color: var(--d-green-text);
}

.cm-vote.down.on {
  color: #e05252;
}

.cm-votes b {
  min-width: 1rem;
  font-size: 0.78rem;
  font-weight: 700;
  color: var(--d-ink);
  text-align: center;
  font-variant-numeric: tabular-nums;
}

.cm-votes b.up {
  color: var(--d-green-text);
}

.cm-votes b.down {
  color: #f87171;
}

.cm-action {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  padding: 0.35rem 0.55rem;
  border: 0;
  border-radius: var(--d-r-pill);
  background: none;
  font: inherit;
  font-size: 0.76rem;
  font-weight: 650;
  color: var(--d-muted);
  cursor: pointer;
  transition: background 0.15s ease, color 0.15s ease;
}

.cm-action:hover {
  background: var(--d-soft);
  color: var(--d-ink);
}

.cm-more {
  padding: 0.35rem 0.45rem;
}

.cm-menu-wrap {
  position: relative;
  display: inline-flex;
}

.cm-menu {
  position: absolute;
  z-index: 5;
  top: calc(100% + 4px);
  left: 0;
  display: flex;
  flex-direction: column;
  min-width: 11.5rem;
  padding: 0.4rem;
  background: var(--d-card);
  border: 1px solid var(--d-line);
  border-radius: var(--d-r-md);
  box-shadow: var(--d-shadow-lift);
}

.cm-menu-title {
  margin: 0;
  padding: 0.25rem 0.4rem 0.35rem;
  font-size: 0.66rem;
  font-weight: 700;
  letter-spacing: 0.07em;
  text-transform: uppercase;
  color: var(--d-faint);
}

.cm-menu button {
  padding: 0.45rem 0.4rem;
  border: 0;
  border-radius: var(--d-r-sm);
  background: none;
  font: inherit;
  font-size: 0.82rem;
  color: var(--d-ink-2);
  text-align: left;
  cursor: pointer;
}

.cm-menu button:hover,
.cm-menu button:focus-visible {
  background: var(--d-soft);
  color: var(--d-ink);
  outline: none;
}

.cm-reported {
  margin-left: 0.3rem;
  font-size: 0.74rem;
  font-weight: 650;
  color: var(--d-green-text);
}

.cm-reply {
  margin: 0.4rem 0 0.6rem;
  padding: 0.5rem;
  border: 1px solid var(--d-line-strong);
  border-radius: var(--d-r-lg);
  background: var(--d-card);
}

.cm-reply:focus-within {
  border-color: var(--d-green);
}

.cm-reply textarea {
  display: block;
  width: 100%;
  padding: 0.3rem 0.4rem;
  border: 0;
  background: none;
  font: inherit;
  font-size: 0.88rem;
  line-height: 1.5;
  color: var(--d-ink);
  resize: vertical;
}

.cm-reply textarea:focus {
  outline: none;
}

.cm-reply textarea::placeholder {
  color: var(--d-faint);
}

.cm-error {
  margin: 0.2rem 0.4rem;
  font-size: 0.78rem;
  color: #dc2626;
}

.cm-reply-actions {
  display: flex;
  justify-content: flex-end;
  gap: 0.4rem;
  margin-top: 0.3rem;
}

.cm-reply-actions button {
  padding: 0.45rem 0.95rem;
  border: 0;
  border-radius: var(--d-r-pill);
  background: var(--d-green);
  font: inherit;
  font-size: 0.78rem;
  font-weight: 700;
  color: var(--d-green-ink);
  cursor: pointer;
}

.cm-reply-actions button:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.cm-reply-actions .ghost {
  background: var(--d-soft);
  color: var(--d-ink);
}

.cm-children {
  display: flex;
  flex-direction: column;
  margin: 0.35rem 0 0;
  padding: 0;
}

/* On a phone every level of indent is a column of text lost, so the gutter
   narrows and Share keeps only its icon — enough to keep the action row on
   one line four levels down. */
@media (max-width: 560px) {
  .cm {
    grid-template-columns: 1.5rem minmax(0, 1fr);
    column-gap: 0.4rem;
  }

  .cm-avatar {
    width: 1.5rem;
    height: 1.5rem;
  }

  .cm-avatar img {
    width: 0.95rem;
    height: 0.95rem;
  }

  .cm-head {
    min-height: 1.5rem;
  }

  .cm-label {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip: rect(0 0 0 0);
    white-space: nowrap;
  }
}

/* A comment opened from a shared link. */
.cm.highlighted > .cm-main > .cm-text,
.cm.highlighted > .cm-main > .cm-head {
  animation: cm-flash 2.4s ease-out;
}

@keyframes cm-flash {
  from {
    background: var(--d-green-tint);
  }
}

@media (prefers-reduced-motion: reduce) {
  .cm.highlighted > .cm-main > .cm-text,
  .cm.highlighted > .cm-main > .cm-head {
    animation: none;
  }
}
</style>
