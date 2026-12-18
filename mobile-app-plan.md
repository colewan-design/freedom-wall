# BSU Freedom Wall: mobile app plan (Android, Kotlin, direct APK)

How the Freedom Wall becomes a native Android app, distributed as an APK from
the website rather than through the Play Store. Also what has to change in this
Laravel repo to support it, and the order to build it in.

Status: **not started.** Written 2026-12-09 against `main` at `5489c17`.

---

## The short version

- **Native Android in Kotlin + Jetpack Compose**, on the same stack as BSU Campus
  Navigator (`bsu-hub-kotlin`): Kotlin 2.2, Compose + Material 3, OkHttp +
  kotlinx.serialization, DataStore, Coil, ViewModels and repositories, no DI
  framework.
- **Distributed from the website**, not the Play Store. A download page at
  `/app` serves the APK, and the app updates itself with Navigator's
  update-manifest and `ApkInstaller` flow, fed by a releases endpoint in this
  repo.
- **A JSON API at `/api/v1`** sits beside the Inertia routes. Both call the same
  action classes, so a post sent from the app goes through the same profanity
  filter, risk assessor and pending queue as one sent from the website.
  Moderation doesn't change.
- **Turnstile still guards the app.** It runs once per install, when the device
  registers. Play Integrity, the usual replacement, only vouches for installs
  from Play.
- **Register as a verified Android developer before 2027.** Google now requires
  it for installing apps outside Play on certified phones. It's live in four
  countries since 30 September 2026 and goes worldwide in 2027 (§10).
- **The MVP is the anonymous wall:** browse, vote, submit, comment, report.
  Moderator mode and push come next, then threads and chat, then public release.
  Signed-in social features come after that.
- **Estimate:** about 8.5–9.5 weeks of part-time work to public release.

---

## 1. Decisions

| # | Decision | Recommendation | Why |
| --- | --- | --- | --- |
| 1 | Stack | **Kotlin + Jetpack Compose, copied from Campus Navigator's version catalog** | A known toolchain with a working release-signing setup. One way of writing Android across your apps. |
| 2 | Distribution | **Direct APK from `/app` on the website. Decided: no Play Store.** | — |
| 3 | Where the app's code lives | **A separate repo, `freedom-wall-android`** | The VPS deploy is a `git pull` of this repo, and this working tree carries other people's in-progress work. |
| 4 | Name, branding, app id | **Get written permission for "BSU" and the seal, or use a neutral name plus a "not affiliated" line. Use an app id under a domain you control, e.g. `com.salidumay.freedomwall`.** | The app id gets registered to you under developer verification (§10). It can never change without every student reinstalling. Campus Navigator's `ph.edu.bsu.*` id implies the university's domain. |
| 5 | Who can sign in (Phase 5) | **BSU Google Workspace accounts only, if BSU issues them** | Today `GoogleAuthController` accepts any Google account. A domain check (the `hd` claim) makes "BSU community" true. |
| 6 | iOS | **The website, for now** | iPhones can't install apps from a website (outside the EU). Any iOS app means the App Store. Options in §9, Phase 6. |
| 7 | Minimum age | **18+ in the terms of use**, unless senior-high students are meant to be users | No store asks any more, but anonymous user-generated content (UGC) with minors still raises the bar under the Data Privacy Act. |

---

## 2. Scope

| Area | In the app? | Phase | Notes |
| --- | --- | --- | --- |
| Wall: browse, hashtag filter, top/new, featured post, stats | yes | 2 | |
| Submit to the wall: text, hashtag, up to 4 media, at most 1 video ≤ 60 s | yes | 2 | Same limits as `MediaAttachment` |
| Wall post page: comments, votes, reports | yes | 2 | |
| Report a wall post, hide a post, mute a commenter | yes, **new** | 2 | §6 |
| Self-update, download page, beta channel | yes, **new** | 2 | §4.9 |
| Moderator queue and report panels | yes | 3 | Approve/reject with reasons, risk badges, hide/restore |
| Push notifications | yes | 3 | Moderators first, then "your post is live" |
| Threads (forum) | yes | 4 | |
| Global chat | yes | 4 | Polls every 4 s like the web, only while on screen |
| Student sign-in, feed, profile, friends, DMs, saved | yes | 5 | |
| JobRadar, ID Check, Journal, Tools, Support | **link out** to the site in a Custom Tab | — | Low mobile value per hour of work. Revisit after launch. |
| Job sources, visit stats, approve-all | **web only** | — | Desk work. |

---

## 3. Architecture

```
 ┌─────────────────────────────┐          ┌──────────────────────────────┐
 │ Android app (sideloaded)    │          │ Website (unchanged for users)│
 │ Kotlin · Compose · OkHttp   │          │ Inertia · Vue 3 · /app page  │
 └──────────────┬──────────────┘          └───────────────┬──────────────┘
   HTTPS JSON   │ X-FW-Device + X-FW-Device-Key            │ session + fw_voter cookie
                │ Bearer token (signed in / moderator)     │ Turnstile per post
                ▼                                          ▼
        routes/api.php  /api/v1/*                  routes/web.php
        Api\*Controller (thin)                     *Controller (thin)
                └──────────────┬───────────────────────────┘
                               ▼
                  app/Actions/*   ← one place that posts, votes, comments, reports
                               │
     ContentFilterService · ContentRiskService · MediaAttachment · IpHasher · TurnstileService
                               │
  MariaDB · storage/app/public/uploads · storage/app/releases (APKs) · queue → FCM push
```

The rule underneath all of it: **the API never re-implements a rule.** If the
app could post through a path that skipped the filter or the risk assessor, the
app would become the way around moderation.

---

## 4. Backend work in this repo

Ordered. Each step keeps the existing web tests green, against the baseline of
17 Breeze scaffolding tests that already fail on a clean tree.

### 4.1 Extract actions out of the controllers (first, before any API code)

`SubmissionController::store` currently does Turnstile, the content filter, risk
scoring, media storage and the insert in one method. `WallPostController`,
`ThreadController` and `ChatController` do the same for their own writes. Move
each write into an action class and make both controllers call it:

| Action | Pulled from |
| --- | --- |
| `Wall\SubmitPost` | `SubmissionController::store` (Turnstile stays in the web controller; the API checks the device instead, §4.3) |
| `Wall\VoteOnPost`, `Wall\CommentOnPost`, `Wall\VoteOnComment`, `Wall\ReportComment` | `SubmissionController::vote`, `WallPostController::*` |
| `Threads\StartThread`, `Threads\Reply`, `Threads\Vote`, `Threads\Report` | `ThreadController::*` |
| `Chat\SendMessage`, `Chat\SetNickname` | `ChatController::*` |
| `Auth\FindOrCreateGoogleUser` | `GoogleAuthController::callback` (Phase 5) |

The web controllers keep returning Inertia responses and redirects. The API
controllers return JSON. Nothing a user sees on the website changes.

### 4.2 Turn on the API

- Create `routes/api.php` and add `api:` to `withRouting` in
  `bootstrap/app.php`.
- Publish Sanctum's migration (`personal_access_tokens` doesn't exist yet).
  Sanctum is already in `composer.json`. Check that `vendor/laravel/sanctum`
  exists on the VPS **before** relying on it. Prefer `vendor:publish` over
  `install:api`, which calls `composer require`. Production's `composer.lock`
  is ahead of the repo's, and a `composer install` there can silently downgrade
  Laravel.
- No CORS configuration is needed. OkHttp isn't a browser.

### 4.3 Device registration, with Turnstile

On the web, Turnstile guards every submission. The app can't show it natively,
and Play Integrity, the usual replacement, doesn't vouch for sideloaded installs.
So the app runs Turnstile **once per install**, and the server hands back a
device credential that's worth something:

1. On first launch, the app opens a WebView on `/app/challenge`. That's a bare
   page holding the Turnstile widget with the existing site key.
2. When the widget succeeds, the page passes the token to the app through a
   `@JavascriptInterface`, which the app enables only for that URL.
3. The app calls `POST /api/v1/devices {turnstile_token}`. The server verifies
   the token with the existing `TurnstileService`, creates a **`mobile_devices`**
   row, and returns a random `device_id` and a `device_key`. Only a hash of the
   key is stored.
4. Every later request sends `X-FW-Device` and `X-FW-Device-Key`. Write
   endpoints reject unregistered or unknown devices with 401, and the app
   re-runs the challenge.

What this buys: a new identity now costs a Turnstile solve. That makes the
per-device rate limits (§4.4) and mutes (§4.6) mean something. The server can
also demand a fresh challenge from a device that trips limits repeatedly.

- `mobile_devices` holds: `device_id`, `key_hash`, `app_version_code`,
  `push_token` (nullable), `chat_nickname`, notification preferences,
  `last_seen_at`.
- `WallVisitor::token()`, `ThreadController`'s visitor key and
  `ChatController`'s nickname read the device on `api/*` requests, and the
  session and cookie otherwise.
- When `TURNSTILE_*` is blank (local dev), registration skips the check, the
  same way the web does.
- **Test Turnstile inside a WebView early,** on a low-end phone and on a Huawei
  phone without Google services, during Phase 1. Cloudflare documents caveats
  for WebViews. If it's unreliable, a fallback is a Custom Tab on the same page
  that returns to the app through an App Link.
- The app never uses `ANDROID_ID` or the advertising ID. Reinstalling the app
  produces a new device. That's the same trade the `WallVisitor` docblock
  already accepts for clearing cookies.
- **Later hardening, if abuse appears:** Android Key Attestation. The phone's
  hardware Keystore signs a server challenge, and the certificate chain names
  your package and signing certificate. It proves a real phone running your
  signed APK, and needs no Play. The cost is parsing the attestation extension
  in PHP, so build it only if it's needed.

### 4.4 Rate limiters

Every limiter in `AppServiceProvider` that keys on
`$request->session()->getId()` would throw on an API route, because API routes
have no session. Add a `ClientKey::for($request)` helper that returns the
session id on web requests and the device id on API requests, and use it
everywhere.

The per-IP-only limiters (`submission` 3 per 5 min, `thread`, `thread-report`)
are a campus problem: hundreds of students share one IP on campus Wi-Fi. For API
requests, return **two** limits: a tight one per device, plus a looser backstop
per IP, for example 3 per 5 min per device and 30 per 5 min per IP. Device
registration gets its own per-IP limit, so nobody farms identities from one
network.

### 4.5 New: report a wall post, mute a commenter

- **`submission_reports`**: wall posts are pre-moderated, so there's no report
  path today, and moderators make mistakes. Add a "Reported wall posts" panel
  next to `wall-comment-reports` in the admin dashboard.
- **`author_mutes`** (`device_id`, `author_token`): `submission_comments` and
  `thread_replies` already store an `author_token`. Muting by comment id
  (`POST /wall-comments/{id}/mute-author`) lets the server look up the token and
  filter that author's comments and replies out of this device's responses. The
  client never sees a token, and nobody's identity is revealed.

### 4.6 New: submission receipts and idempotency

- On submit, the API returns a random **receipt**. Only its hash is stored, in
  `submissions.receipt_hash`. The app keeps receipts locally and asks
  `GET /submissions/receipts` for pending, live or not-posted status. This avoids
  storing a device id on submissions, which keeps today's position that a
  submission carries nothing but an `ip_hash`.
- `Idempotency-Key` header on every POST that creates something. The response is
  cached for 24 h in the existing cache table. The app retries uploads in the
  background (§8), and a retry must never post twice.

### 4.7 `GET /api/v1/config`

One call at launch, so the app never hard-codes a server rule:
`Submission::CATEGORIES`, the `MediaAttachment` limits, the rules text,
`config('moderation.support')` helplines, `min_version_code` (below it, the app
shows a blocking "update to continue" screen), feature flags, and any paused
notice.

### 4.8 Push (Phase 3)

- FCM HTTP v1. FCM works for sideloaded apps; what it needs is **Google Play
  services on the phone**, not an install from Play. The OAuth token for the
  service account is a JWT signed with `openssl_sign`, so no new composer
  package is needed. The service-account JSON lives outside the web root, and
  its path goes in `.env`.
- **Phones without Google services** (Huawei since 2019) can install a direct
  APK but get no FCM. The app checks `GET /notifications/unread` when it comes
  to the foreground instead. Moderators should carry a phone with Google
  services.
- **Built 2026-12-18, with topics instead of tokens.** The phone subscribes
  itself to FCM topics and the server sends to topics, so the server stores no
  push token at all and `PUT /devices/me` and `submission_push_subscriptions`
  aren't needed for these three:
  - `post-{sha256(receipt)}`: "your post is live". The phone joins it while
    "Tell me when it's live" is on; the server sends to the `receipt_hash` it
    already stores, after the approve response (`SendPostLivePushes`).
  - `wall`: "new posts on the wall", on by default with a switch in More.
    Approve and approve-all send one push for whatever was approved since
    the last, straight after the response (`AnnounceNewPosts`);
    `push:wall-digest` runs every minute from the scheduler as the fallback
    (`wall_push_digests` remembers where the last one ended, and a cache
    lock keeps the two from announcing the same posts). No 15-minute
    throttle and no quiet hours, both by the owner's choice. Wall and release pushes go at high
    priority, or idle phones get them up to an hour late.
  - `updates-stable` / `updates-beta`: sent by `app:publish-release` and
    `push:release`.
  No queue worker was needed: `QUEUE_CONNECTION` stays `sync`. Messages are
  data-only; the app keeps its polling underneath for phones without Google
  services. Moderator push will need tokens (a moderator is a known account),
  so it can still use `/devices/me`. Contract: `docs/api-v1.md#push` in the app
  repo. Setup: `FCM_CREDENTIALS` in `.env`, then `php artisan push:check`.

### 4.9 New: app releases and the download page

The website is the store now, so this repo serves the APK and the update
manifest.

- **`app_releases`** table: `version_code`, `version_name`, `channel`
  (`stable`/`beta`), `path`, `sha256`, `size_bytes`, `notes`, `published_at`,
  `download_count`.
- **`php artisan app:publish-release {apk} --channel=beta --notes="…"`** copies
  the APK into `storage/app/releases/`, computes its SHA-256 and inserts the
  row. That folder is outside `public/` and outside git, so a `git pull` never
  touches it.
- **`GET /api/v1/app/latest?channel=stable`** returns the newest release for that
  channel: `version_code`, `version_name`, `apk_url`, `sha256`, `size_bytes`,
  `notes`, `min_version_code`. The app compares `version_code` integers, not
  version names.
- **`GET /app/download/{version_code}`**: a controller in the style of
  `PublicMediaController`. It streams the file with
  `Content-Type: application/vnd.android.package-archive`, sets
  `Content-Disposition: attachment`, and increments `download_count`. It needs
  no nginx change on the shared VPS.
- **`/app` page** (Directory skin):
  - a download button with the version and size
  - **the SHA-256 fingerprint of the signing certificate**
  - an illustrated install guide: allow your browser to "install unknown apps",
    and what the Play Protect prompt looks like
  - a line saying the website is the same wall, for anyone who'd rather not
    install anything
- Upload the APK with `scp` from the machine that holds the keystore. Never
  build on the server; the signing key doesn't go there.

### 4.10 Tokens for moderators (Phase 3) and students (Phase 5)

- **Moderators:** a Sanctum token with the `moderate` ability, issued only when
  `role === 'admin'` (the same check as `EnsureUserIsAdmin`), expiring after
  12 h.
- **Students: sign in through the browser, reusing the existing Socialite
  flow.**
  1. The app opens `/auth/google/redirect?app=1&challenge=<PKCE>` in a Custom
     Tab. Google blocks OAuth inside WebViews but allows Custom Tabs.
  2. After `GoogleAuthController::callback` signs the student in (plus the `hd`
     check if decision 5 is yes), it redirects to
     `https://freedom-wall.salidumay.com/app/signed-in?code=<one-time>`.
  3. That URL opens the app through an App Link, with a `freedomwall://` scheme
     fallback for phones where App Links don't verify.
  4. The app exchanges the code and its PKCE verifier at `POST /auth/exchange`
     for a Sanctum token.

  This works on phones without Google services, and needs no Android OAuth
  client or SHA-1 registration. Email and password login returns a token too.
- **`DELETE /api/v1/me`** deletes the account, plus a deletion-request page on
  the website. No store demands it now, but the Data Privacy Act gives students
  the right to erasure.

### 4.11 Deep links

Serve `public/.well-known/assetlinks.json` with the package name and the SHA-256
of **your** release signing certificate (plus the debug one while testing).
Check that the freedom-wall nginx block doesn't deny dotfile paths, which a
common `location ~ /\.` rule does. Then a shared
`https://freedom-wall.salidumay.com/wall/{id}` link opens the post in the app
when it's installed.

### 4.12 Migrations

MariaDB caps index names at 64 characters, and the SQLite tests don't. Generated
names on the new tables blow past that
(`submission_push_subscriptions_submission_id_mobile_device_id_unique`), so pass
explicit index names on every composite index. Take a `mysqldump` before
`migrate --force`, as in the existing deploy steps.

---

## 5. API v1 surface

Conventions: `{ data, meta: { next_cursor } }` with cursor pagination (the wall
returns a fixed `WALL_POST_LIMIT` slice today, which won't work for an infinite
list). Validation errors use Laravel's standard 422 `{ message, errors }` shape.
Timestamps are ISO-8601 UTC, and the app renders them in Asia/Manila, where the
board's day starts at Manila midnight. JSON field names are `snake_case`, mapped
with `@SerialName` on the Kotlin side.

**Open (no device needed)**

| Method | Path | Notes |
| --- | --- | --- |
| GET | `/config` | §4.7 |
| GET | `/app/latest?channel=` | §4.9 |
| POST | `/devices` | Turnstile token in, device id and key out (§4.3) |

**Registered device (`X-FW-Device` + `X-FW-Device-Key`)**

| Method | Path | Mirrors | Notes |
| --- | --- | --- | --- |
| GET | `/wall?cursor&hashtag&sort=new\|top` | `GET /wall` | Includes `your_vote` per post |
| GET | `/wall/stats` | `wallStats()` | |
| GET | `/wall/{id}` | `GET /wall/{submission}` | Post plus the first page of comments |
| GET | `/wall/{id}/comments?cursor` | — | |
| POST | `/submissions` | `POST /submissions` | Multipart. Returns `receipt`, and `support` when flagged self-harm |
| GET | `/submissions/receipts?r[]=` | **new** | Status per receipt |
| POST | `/submissions/{id}/vote` | same | |
| POST | `/submissions/{id}/report` | **new** | |
| POST | `/wall/{id}/comments` | same | |
| POST | `/wall-comments/{id}/vote` · `/report` · `/mute-author` | same, plus **new** mute | |
| GET, POST | `/threads`, `/threads/{id}`, `/threads/{id}/replies` | same | Phase 4 |
| POST | `/threads/{id}/report`, `/thread-replies/{id}/vote` · `/report` · `/mute-author` | same, plus **new** mute | Phase 4 |
| GET | `/chat/messages?after=` | `GET /chat/messages` | Phase 4 |
| POST, PUT | `/chat/messages`, `/chat/nickname` | same | Phase 4 |
| PUT | `/devices/me` | **new** | Push token, version code, notification preferences |
| GET | `/notifications/unread` | **new** | Fallback for phones without FCM |

**Moderator (`moderate` token, Phase 3):** `GET /admin/queue` (risk-sorted
pending, with flags and evidence), `POST /admin/submissions/{id}/approve`,
`POST /admin/submissions/{id}/reject {reason}`, `GET /admin/reports` (wall
posts, wall comments, threads), plus hide and restore for each.

**Student (token, Phase 5):** `/auth/exchange`, `/auth/login`, `/auth/logout`,
`GET|PATCH|DELETE /me`, `/feed`, `/posts/*`, `/friends/*`,
`/conversations/*`, `/saved`, `/notifications`.

---

## 6. Moderation and safety features

The model doesn't change. Wall posts are pre-moderated: the filter rejects
outright, the risk assessor reorders the queue, and a human decides. Comments,
threads and chat go live and are moderated after reports.

Without a store, no reviewer checks the app. Build these anyway. They're what
make an anonymous campus wall defensible to the university, to the Facebook
Page, and to the people on the other end of a call-out post:

- accept the terms before posting for the first time
- report on every post, comment, thread, reply and chat message
- mute for abusive commenters, and hide for any post
- contact details inside the app
- a named person who acts on reports, with a response time (question 4)

**Self-harm:** the web shows the helpline from `config('moderation.support')` on
the wall page after a flagged post, because the composer has already closed. In
the app it goes on the **post-submit confirmation screen**, from the `support`
field in the response. Same principle: it isn't inside the composer.

**Moderator push, the new capability:** `moderator.md` says a self-harm flag
exists to "get the post read within minutes". Today that only holds while
someone has the dashboard open. A high-importance push to every moderator's
phone the moment a `self_harm` or `high`-band submission arrives makes it hold
at 2 a.m. too.

**What the app must not add:** auto-rejection, or any "posts from this device"
view for moderators. Device ids are for votes, mutes and rate limits only.

---

## 7. Anonymity on a phone

A phone knows more about its user than a browser does. The privacy policy has
to say this plainly, as a privacy notice under the Data Privacy Act of 2012
(RA 10173). Link it from `/app` and from inside the app.

| What the server holds | Linked to submissions? |
| --- | --- |
| Device id and key hash (the cookie equivalent) | No. It's on votes, comment and reply `author_token`, and mutes, as on the web. |
| `ip_hash` | Yes, as today |
| Push token | Never sent to the server. "Your post is live" uses a topic named after the receipt's hash (opt-in, left once the post leaves review), so Google holds the token-to-topic link and the server holds only the hash it already had |
| Receipt | Only as a hash on the submission. The receipt itself lives only on the phone. |

No analytics or advertising SDKs, and no hardware identifiers. Firebase is used
for Messaging and Crashlytics only, with Analytics off.

---

## 8. The app itself

### Stack

Start from Campus Navigator's `gradle/libs.versions.toml` and `app/build.gradle.kts`:
Kotlin 2.2.20, AGP 8.13.1, compile/target SDK 36, Compose BOM, JVM 17, and the
release keystore kept outside the repo. Min SDK is **26**, not Navigator's 24:
`java.time` and adaptive icons then work without desugaring or a raster icon set. Drop Mapbox and ZXing. Ship one
**universal APK** while it stays under about 20 MB. Without Mapbox this app has
no heavy native libraries. If one creeps in, copy Navigator's ABI splits, which
exist for exactly this reason.

| Concern | Choice | Notes |
| --- | --- | --- |
| UI | Jetpack Compose + Material 3, Navigation Compose, single activity | Bottom `NavigationBar`, `PullToRefreshBox`, `ModalBottomSheet` for the `⋯` menus and composer |
| Structure | `ViewModel` + `StateFlow` per screen, repositories, an `AppContainer` built in `Application` | Navigator's shape, no Hilt. Keep `data/remote` and `data/model` free of Android imports, in case iOS ever happens through Kotlin Multiplatform. |
| Networking | OkHttp 5 + kotlinx.serialization, as in Navigator | Interceptors add the device headers, `Authorization`, `Idempotency-Key`, and a `User-Agent` with the version code. A 401 on the device sends the user through the challenge again. |
| Device challenge | A WebView on `/app/challenge` with a single `@JavascriptInterface` | §4.3. JavaScript bridge only on that origin. |
| Lists | Cursor pagination in the ViewModel (`next_cursor`, load more near the end) | Paging 3 only if a list outgrows that |
| Offline | Cache wall page 1 as JSON in app storage, so the app opens instantly without signal | Room only if real offline reading becomes a goal |
| Local state | DataStore: receipts, hidden posts, terms accepted, update channel | The device key and the Sanctum token are encrypted with an Android Keystore key (`androidx.security:security-crypto` is deprecated) |
| Picking media | Photo Picker (`PickMultipleVisualMedia(4)`) plus `TakePicture` | No storage permission. On phones without the picker it falls back to the system file chooser by itself. |
| Preparing media | Downscale and re-encode photos to fit 5 MB. Read video length with `MediaMetadataRetriever` and refuse > 60 s before uploading. Transcode video to 720p with Media3 Transformer. | A 60 s 1080p phone video can be close to the 100 MB cap; 720p is a fraction of that on campus data. The server still checks with `MediaDurationProbe`. |
| Uploading | WorkManager job with a progress notification, retry with backoff, and the same `Idempotency-Key` on every attempt | The post survives the student leaving the app. Navigator's `PendingQueue` outbox pattern is enough for text-only writes (votes, comments). |
| Images / video | Coil for images. Media3 ExoPlayer for video, one player shared across the list, play on tap (no autoplay, to save data). | `PublicMediaController` already answers Range requests, so seeking works |
| Push | Firebase Cloud Messaging, with the `/notifications/unread` fallback | Channels: Moderation (high importance), My posts, Replies, Messages, Updates. Ask for `POST_NOTIFICATIONS` (Android 13+) the first time it's useful, not at launch. |
| Self-update | Port Navigator's `AppUpdateRepository` + `ApkInstaller`, pointed at `/api/v1/app/latest` | Download, **verify the SHA-256** from the manifest, install through `FileProvider`, and ask once for "install unknown apps" for Freedom Wall (`REQUEST_INSTALL_PACKAGES`). Below `min_version_code`, block until updated. A hidden toggle in More switches testers to the `beta` channel. |
| Sign-in | Browser sign-in in a Custom Tab, returning through an App Link | §4.10, Phase 5 |
| Links | App Links intent filters for `/wall/{id}`, `/threads/{id}` and `/app/signed-in`, plus the `freedomwall://` scheme. Custom Tabs for JobRadar, ID Check, Tools and Support. | §4.11 |
| Crashes | Firebase Crashlytics | Works without Play |
| Look | The Directory skin tokens from `UI-STYLE.md` (surface, ink, the one green, radius) as a custom Material 3 `ColorScheme`, light and dark | So the app reads as the same product as the site |

**What carries over:** no code comes over from the web app as-is. Port the logic
in `resources/js/lib/` (`hashtag`, `date`, `media`, `wall`, `threads`) to Kotlin,
the way Navigator ports its own `src/lib/*.js` files. From Navigator: the
version catalog, the signing config, the update manifest, `ApkInstaller`,
`Prefs`/DataStore handling, `core/Time.kt` for Manila time, and the
`PendingQueue` design.

### Screens

Bottom bar: **Wall · Threads · Chat · More** (Threads and Chat appear in Phase 4).

- **First launch:** a one-screen intro, the Turnstile challenge (usually
  invisible), then the wall. The terms gate waits until the first post, not the
  first launch.
- **Wall:** hashtag chips from `/config`, new/top toggle, the featured post
  pinned at the top, cards with a media pager, vote box, comment count, share,
  and a `⋯` sheet (report, hide). Pull to refresh, infinite scroll. A compose
  FAB.
- **Post:** the full post, a zoomable media viewer, comments with votes, a reply
  bar, and report/mute on each comment.
- **Compose** (full-screen sheet): text, hashtag picker (or a custom tag, as the
  web allows), up to 4 attachments, a terms gate the first time. On submit:
  *"A human reads every submission before it goes up"*, the receipt saved, an
  opt-in "tell me when it's live" toggle, and the helpline card if `support`
  came back.
- **My submissions:** local receipts with their status.
- **Threads:** list, topics, a thread with replies nested 3 deep
  (`ThreadReply::MAX_DEPTH`), compose, vote, report, mute.
- **Chat:** transcript, editable nickname, presence count. Polls every 4 s
  inside `repeatOnLifecycle(STARTED)`, so it stops the moment the screen isn't
  visible.
- **More:** rules, about, terms, privacy, contact, notification settings, hidden
  and muted items, links out (JobRadar, ID Check, Tools, Support), moderator
  sign-in, "check for updates", app version (tap 7 times for the beta channel).
- **Update:** a banner when an update is available. A full-screen block below
  `min_version_code`.
- **Moderator (Phase 3):** queue cards with band, categories and the exact
  matched evidence (as the dashboard shows them), approve, reject with reason,
  and report panels.
- **Phase 5:** Feed, Profile, Friends, Messages, Saved, Notifications.

---

## 9. Phases

Part-time, one developer. There's no store review or testing period to wait
for, so each phase ships as soon as it's done.

| Phase | Deliverable | Done when | Estimate |
| --- | --- | --- | --- |
| **0. Setup** | Decisions in §1. Generate the release keystore and back it up (§10). Start developer verification (§10). Firebase project (FCM, Crashlytics). `/privacy` and `/terms` pages on the site. | Every row in §1 has an answer, and the key is backed up in two places | 2–3 days |
| **1. API foundation** | §4.1–4.7 and §4.9: actions extracted, `/api/v1` with Sanctum, device registration with Turnstile, limiters, config, wall/submit/vote/comment/report/mute, receipts, idempotency, releases table, the publish command, the download route | API feature tests pass, the web suite is still at its 17-failure baseline, the same post sent via web and via API produces identical rows, and Turnstile passes inside a WebView on a real low-end phone | 2–2.5 weeks |
| **2. Wall MVP + distribution** | Project from Navigator's template, theme, navigation, device challenge, every wall screen, compose with media and WorkManager upload, receipts, report/hide/mute, terms gate, More, page-1 cache, self-updater, `/app` page | About 12 testers (moderators plus student volunteers) install from `/app` on the **beta** channel, and beta 1 updates to beta 2 through the in-app updater with no reinstall | 3–4 weeks |
| **3. Push, moderator mode, deep links** | `/devices/me`, FCM sender, scheduler-driven queue worker, notification channels, the no-FCM fallback, moderator screens, high-risk push, "your post is live", App Links | A self-harm-flagged test post reaches a moderator's phone in under a minute | 1.5 weeks |
| **4. Threads, chat → public release** | Forum and chat screens. Promote the build to the **stable** channel, and announce it on the wall and the Page. | Public download live at `/app` | 1 week |
| **5. Student accounts** | Browser sign-in with code exchange, token auth, feed, profile, friends, DMs (4 s polling like the web), saved, notifications, account deletion | Feature parity with the signed-in web, and the deletion flow is live | 3 weeks |
| **6. iOS (decide after launch)** | **(a) Website only:** add a web app manifest so iPhone users can pin it to the home screen. Days of work. **(b) Kotlin Multiplatform + Compose Multiplatform** or **(c) a SwiftUI app.** Either means the App Store: an Apple Developer Program fee, a macOS build runner, and App Store review of an anonymous UGC app. | — | (a) days · (b) 4–6 weeks · (c) longer |

---

## 10. Direct-distribution checklist

- [ ] **Android developer verification.** Google now requires apps installed
      from outside Play on certified Android phones to come from a verified
      developer. It has been live in Brazil, Indonesia, Singapore and Thailand
      since 30 September 2026, and Google says it expands worldwide during 2027.
      Without verification, students would have to use Android's "advanced
      flow" for unverified apps: a settings change and a 24-hour wait before
      installing. Hardly anyone will do that.
      - Register yourself, the package name and the signing certificate in the
        Android Developer Console during Phase 0. Verification involves identity
        documents and can take time.
      - Check Google's developer verification page for the Philippine date and
        any fee.
- [ ] **The signing key is the app's identity.** Lose it and no update will ever
      install over the existing app: every student has to uninstall, which
      throws away their device, receipts and mutes. Make it a long-validity key
      (25+ years) and keep two offline backups, as with Navigator's keystore.
      The same key is registered for verification and in `assetlinks.json`.
- [ ] **Version codes only go up.** Android refuses an "update" with a lower
      `versionCode`, and the updater compares integers.
- [ ] **The APK is only as safe as the server.** Serve it over HTTPS only, and
      check the SHA-256 in the app before installing.
      - Android itself refuses an update signed by a different key, so a
        tampered APK can't replace an installed app. A first install is the
        exposed case. That's why `/app` publishes the signing-certificate
        fingerprint.
- [ ] **Install guide on `/app`**, with screenshots from a common phone brand on
      campus: allow the browser to install unknown apps, the Play Protect
      prompt, then allow Freedom Wall to install its own updates.
- [ ] **Beta and stable channels** through `app_releases`. Every build goes to
      beta first.
- [ ] **Privacy notice and terms** live on the site and linked in the app
      (RA 10173).
- [ ] **Account deletion** page on the website (Phase 5).
- [ ] Target SDK 36. No store forces it now, but keep it current with Navigator:
      newer Android versions apply stricter behaviour to apps that target old
      SDKs.

---

## 11. Server and operations

- **Shared VPS** (about 25 other sites): every change stays inside
  freedom-wall's PHP pool and nginx server block, and `nginx -t` runs after any
  nginx change. The download route goes through Laravel, so it needs no nginx
  change.
- **Uploads:** the PHP pool is already sized for one 100 MB video plus three
  images. Transcoding on the phone (§8) means most videos arrive far smaller.
- **APK bandwidth:** a release of about 15 MB downloaded by a few thousand
  students is tens of GB. That's fine for the VPS, but avoid shipping updates
  daily.
- **Hot path:** once the app exists, `GET /wall` page 1 gets requested on every
  launch. Cache the post list for about 15 s and merge each device's
  `your_vote` in afterwards, so the cache stays shared.
- **Releases:**
  1. API changes deploy before the app build that needs them.
  2. Build and sign on your machine.
  3. `scp` the APK to the server.
  4. Run `php artisan app:publish-release` on the beta channel.
  5. After testers confirm, promote to stable.

  `/api/v1` only ever grows: a breaking change becomes `/api/v2`, because some
  students never update. Raise `min_version_code` only when an old build would
  actually break.

---

## 12. Testing

- **Backend:** a feature test per API endpoint, the web/API parity test from
  Phase 1, and tests for device registration (bad Turnstile token, reused key,
  unregistered device). Compare against the 17-failure baseline before blaming
  a change.
- **Contract:** the Laravel API tests write their JSON responses to fixture
  files. The Android unit tests decode those same files with the real
  `@Serializable` models. A renamed field fails a test instead of crashing the
  app on a student's phone.
- **App:** JUnit + `kotlinx-coroutines-test` for ViewModels and repositories,
  as in Navigator. OkHttp `MockWebServer` for the API client. Compose UI tests
  for the composer and the report/mute sheet. Maestro flows on an emulator for
  submit, vote, comment, report and mute.
- **Install and update paths, on real phones:**
  - a fresh install from `/app`
  - an update through the in-app updater
  - a forced update below `min_version_code`
  - all three on at least one Huawei phone without Google services, an
    Android 8–9 phone, and a current Android phone
- **Real network:** a manual pass on a low-end phone (2–3 GB RAM) over throttled
  3G, since that's what many students will use.

---

## 13. Risks

| Risk | Mitigation |
| --- | --- |
| The 2027 verification rollout blocks sideloaded installs | Register in Phase 0, well before the Philippine date (§10) |
| Lost signing key | Two offline backups. Treat the key like the production database. |
| Installing an "unknown app" puts students off | A clear `/app` guide, the published fingerprint, and the website remains a complete alternative |
| A tampered APK on the server | HTTPS, SHA-256 checked in the app, signature enforcement on updates, a published fingerprint, no keystore on the server |
| The API becomes the way around Turnstile | Turnstile at device registration, per-device and per-IP limits, Key Attestation held in reserve (§4.3) |
| Huawei phones: no FCM | Install works. In-app unread check on resume. Moderators use phones with Google services. |
| Campus Wi-Fi shares one IP | Device-keyed limits with a looser IP backstop (§4.4) |
| Students stop believing it's anonymous | §7 written into the privacy policy, random ids only, and no device-to-post link is ever built |
| Using the BSU name or `ph.edu.bsu` id without permission | Decision 4, before the app id is registered |
| One developer maintaining two clients | Shared actions, `/config`, contract fixtures, a min-version gate. JobRadar and ID Check stay on the web. |
| iPhone users are left out | The website stays a first-class client. Phase 6 decides the rest. |
| Production `composer.lock` is ahead of the repo | No new PHP packages: FCM signing uses `openssl`, and Turnstile reuses `TurnstileService` |

---

## 14. Open questions

1. Is this an official BSU app, and can we get written permission for the name
   and seal?
2. Does BSU issue Google Workspace accounts to students? (Decides decision 5.)
3. Are senior-high students part of the audience? (Decides decision 7.)
4. Who moderates, how fast can reports be answered, and who gets the out-of-hours
   self-harm pushes?
5. The app name and app id. Both get registered under developer verification.
6. Does iOS matter enough to fund an App Store app (Phase 6 b or c), or is the
   website enough for iPhone users?
7. Facebook cross-posting stays manual and out of scope here. Confirm.
