// Shared by the wall feed and a post's own page, so a post reads, votes and
// shares the same way wherever it is shown.

import { reactive, ref } from 'vue';

/** The trailing hashtag a post was filed under — the wall's "community". */
export function postCategory(post) {
  return post.content?.match(/#([\w-]+)\s*$/i)?.[1] ?? 'community';
}

/** The post without its trailing hashtag, which the header already shows. */
export function postBody(post) {
  return post.content?.replace(/\s*#[\w-]+\s*$/i, '').trim() ?? '';
}

export function tagInitial(tag) {
  return (tag ?? '?').charAt(0).toUpperCase();
}

export function formatCount(value) {
  return Number(value ?? 0).toLocaleString();
}

export function excerpt(text, length = 80) {
  const clean = (text ?? '').replace(/\s+/g, ' ').trim();
  return clean.length > length ? `${clean.slice(0, length).trim()}…` : clean;
}

export function plural(count, one, many) {
  return `${formatCount(count)} ${Number(count) === 1 ? one : many}`;
}

export function postUrl(post) {
  return `${window.location.origin}${route('wall.show', post.id, false)}`;
}

/**
 * The native share sheet where there is one, the clipboard otherwise.
 * Resolves to true once the link is on the clipboard, so the caller can say so.
 */
export async function shareLink(url, text = '') {
  if (navigator.share) {
    try {
      await navigator.share({ title: 'BSU Freedom Wall', text, url });
      return false;
    } catch {
      // Cancelled or unsupported for this payload; fall through.
    }
  }

  try {
    await navigator.clipboard.writeText(url);
    return true;
  } catch {
    return false;
  }
}

// --- Feed <-> post page ------------------------------------------------------
// Module state survives Inertia navigations (it is one page load), so the post
// page can tell whether a feed sits behind it in history — and the feed can
// tell that what it cached there is out of date.

const trail = { fromFeed: false, feedStale: false };

export function markOpenedFromFeed() {
  trail.fromFeed = true;
}

/** True once, on the first ask after a post was opened from the feed. */
export function cameFromFeed() {
  const value = trail.fromFeed;
  trail.fromFeed = false;
  return value;
}

export function markFeedStale() {
  trail.feedStale = true;
}

export function takeFeedStale() {
  const value = trail.feedStale;
  trail.feedStale = false;
  return value;
}

// --- Votes -------------------------------------------------------------------

/**
 * Post votes. The server owns the score: each post starts from what the page
 * was given and is corrected by whatever the vote endpoint returns, so two tabs
 * cannot drift apart for longer than one click.
 */
export function useWallVotes() {
  const votes = reactive({});
  const voting = reactive({});
  const voteError = ref('');
  let errorTimer = null;

  function seed(post) {
    votes[post.id] = { score: Number(post.score ?? 0), yours: Number(post.your_vote ?? 0) };
  }

  function voteFor(post) {
    if (!votes[post.id]) seed(post);
    return votes[post.id];
  }

  async function castVote(post, value) {
    if (voting[post.id]) return;

    const vote = voteFor(post);
    const before = { ...vote };

    // Pressing the lit arrow takes the vote back; the other one flips it.
    const next = vote.yours === value ? 0 : value;
    vote.score += next - vote.yours;
    vote.yours = next;
    voting[post.id] = true;

    try {
      const { data } = await window.axios.post(route('submissions.vote', post.id), { value });
      vote.score = Number(data.score);
      vote.yours = Number(data.your_vote);
    } catch (error) {
      Object.assign(vote, before);
      voteError.value = error.response?.status === 429
        ? 'You are voting too fast. Give it a moment.'
        : 'That vote did not go through. Try again.';
      window.clearTimeout(errorTimer);
      errorTimer = window.setTimeout(() => { voteError.value = ''; }, 4000);
    } finally {
      voting[post.id] = false;
    }
  }

  // Up and down counted separately: a net score shows "0" on a post five people
  // liked and five didn't, which reads as nobody voting. The server counted
  // with this browser's vote as it stood on page load; swap that out for the
  // live one so pressing an arrow moves the count at once.
  function voteTally(post) {
    const was = Number(post.your_vote ?? 0);
    const now = voteFor(post).yours;
    return {
      up: Number(post.upvotes ?? 0) - (was === 1 ? 1 : 0) + (now === 1 ? 1 : 0),
      down: Number(post.downvotes ?? 0) - (was === -1 ? 1 : 0) + (now === -1 ? 1 : 0),
    };
  }

  return { seed, voteFor, castVote, voteTally, voteError };
}
