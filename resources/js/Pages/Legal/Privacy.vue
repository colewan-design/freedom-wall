<script setup>
import { Head, Link } from '@inertiajs/vue3';
import LegalPage from '../../Components/LegalPage.vue';

// The privacy notice the Data Privacy Act of 2012 (RA 10173) asks for. Every
// line here describes what the code actually stores; when a feature starts
// keeping something new, this page changes with it.
</script>

<template>
  <Head title="Privacy notice" />

  <LegalPage
    badge="Privacy notice"
    title="What we keep, and why"
    updated="18 December 2026"
    lede="BSU Freedom Wall is built so you can say things without a name. This page explains what the website and the Android app still have to keep to run the wall and keep people safe, who else handles it, and what you can ask us to do with it."
  >
    <section id="summary">
      <h2>The short version</h2>
      <ul>
        <li>You can read, post, comment and chat without an account. Other people never see who you are.</li>
        <li>We keep the least we can: random tokens instead of names, and a scrambled (hashed) form of your IP address instead of the address itself.</li>
        <li>No ads, no analytics trackers, and we never sell or rent anything about you.</li>
        <li>You can ask us what we hold about you, and ask us to correct or delete it.</li>
      </ul>
    </section>

    <section id="who">
      <h2>Who runs this</h2>
      <p>
        BSU Freedom Wall (this website and the Freedom Wall Android app) is run by the Freedom Wall team, an independent
        student-run project. It is not run by, approved by or affiliated with BSU.
      </p>
      <p>
        We are the personal information controller for what you share here. For anything about your data, write to
        <a href="mailto:support@omaykan.com">support@omaykan.com</a>.
      </p>
    </section>

    <section id="collect">
      <h2>What we collect</h2>

      <h3>Anonymous posts</h3>
      <p>
        The text, hashtag and any photos or video you attach. With each post we keep a hashed form of your IP address,
        so we can stop spam and repeat abuse, and the result of an automatic check that flags things like bullying,
        personal details or signs of self-harm, so moderators read those first. We also keep the moderator's decision
        (and the reason, if a post is turned down). Posts sent from the app also carry a hash of a receipt that only
        your phone holds.
      </p>
      <p class="legal-note">
        Photos sent from the app have their location and camera details removed before upload. Photos sent from the
        website are stored as uploaded, which can include the location where they were taken. Turn off location
        tagging in your camera, or post photos from the app.
      </p>

      <h3>Comments, votes, threads, chat, reports and mutes</h3>
      <p>
        What you write, and the nickname you pick for chat. To show "your comment", count one vote per person and make
        mutes work, each is tied to a random token: a cookie on the website, or the app's device ID. Comments, threads,
        chat messages and reports also keep a hashed IP address.
      </p>

      <h3>Visitor counts</h3>
      <p>
        To count unique visitors we store a hash of a random cookie, once per day and section of the site. No IP
        address is kept for this.
      </p>

      <h3>Accounts (optional)</h3>
      <p>
        If you create an account: your name, email address, password (stored only as a one-way hash) or your Google
        sign-in ID, and whatever you add to your profile (bio, photo). Also what you do with the account: posts,
        friends, private messages, saved posts and journal entries (visible only to you). In JobRadar, the jobs you save
        and your job alerts, which we send to your email address.
      </p>

      <h3>Technical records</h3>
      <p>
        Like any website, our server logs each request with its IP address and browser details. We keep these logs for
        14 days, for security. Your browser session (which keeps you logged in, and remembers the wall's settings) is
        stored on the server with the same details while it lasts.
      </p>
    </section>

    <section id="app">
      <h2>The Android app</h2>
      <ul>
        <li>
          <b>A device ID.</b> On first launch the app passes a one-time check that it's a person, not a bot (Cloudflare
          Turnstile), and gets a random ID and key for this install. The server keeps the ID, a hash of the key, the app
          version, when it was last seen and a hashed IP address. It plays the part a cookie plays on the website.
        </li>
        <li>
          <b>On your phone only:</b> your post receipts, hidden and saved posts, and your settings. The device key is
          encrypted with a key that never leaves the phone.
        </li>
        <li>
          <b>Push notifications</b> come through Google's Firebase Cloud Messaging. Our server never receives your
          phone's push token. Your phone joins "topics" instead: new posts, app updates and, if you turn on "Tell me when
          it's live", a topic named after your post's receipt hash, which it leaves once the post is reviewed. Google
          sees which topics a phone has joined. You can turn off new-post alerts in the app's menu, or any notification
          in your phone's settings.
        </li>
        <li>
          <b>Crash reports</b> go to Firebase Crashlytics: phone model, Android version, app version, what went wrong
          and a random installation ID. They never include what you wrote.
        </li>
        <li>The app has no analytics or advertising code and reads no contacts, location or phone identifiers.</li>
      </ul>
    </section>

    <section id="why">
      <h2>Why we use it</h2>
      <ul>
        <li>To run what you asked for: publishing your post, your account, alerts you switched on.</li>
        <li>To moderate the wall and keep people safe, which is in everyone's legitimate interest.</li>
        <li>To stop spam, bots and people dodging a ban, and to fix the app when it crashes.</li>
        <li>To meet our legal obligations.</li>
      </ul>
    </section>

    <section id="share">
      <h2>Who else sees it</h2>
      <ul>
        <li><b>Everyone</b> sees what you post publicly, without your name.</li>
        <li>
          <b>Moderators</b> see submissions with their automatic flags, and the reports people send. They don't see who
          sent either.
        </li>
        <li>
          <b>Services we rely on:</b> our server host, Cloudflare (the bot check), Google (Sign in with Google, push
          notifications, crash reports) and Hostinger (sending email). Each handles only what its job needs.
        </li>
        <li>
          <b>Authorities</b>, only when the law requires it, or when someone's life or safety is at serious risk.
        </li>
      </ul>
    </section>

    <section id="keep">
      <h2>How long we keep it</h2>
      <ul>
        <li>Published posts stay up until a moderator removes them, or you show us one is yours and ask.</li>
        <li>
          Rejected submissions, reports and hashed IP addresses stay in our moderation records, so repeat abuse can be
          spotted.
        </li>
        <li>An account and what's in it stays until you ask us to delete it.</li>
        <li>Server logs are deleted after 14 days.</li>
      </ul>
    </section>

    <section id="rights">
      <h2>Your rights</h2>
      <p>
        Under the Data Privacy Act you have the right to be informed, to see what we hold about you, to object, to have
        it corrected, deleted or blocked, to get a copy, and to be compensated for harm caused by misuse. Write to
        <a href="mailto:support@omaykan.com">support@omaykan.com</a>.
      </p>
      <p>
        Posts are anonymous, so we can't tell which ones are yours unless you show us. The app keeps a receipt for each
        post it sends, which is enough. If you're not happy with our answer, you can complain to the
        <a href="https://privacy.gov.ph" rel="noopener" target="_blank">National Privacy Commission</a>.
      </p>
    </section>

    <section id="safety">
      <h2>Keeping it safe</h2>
      <p>
        Everything travels over HTTPS. Passwords, app keys and receipts are stored only as one-way hashes, and so are the
        IP addresses kept with posts, comments, chat and reports. Only the team can see moderation records. No system is perfectly secure; if we learn of a breach that
        affects you, we'll tell you and the National Privacy Commission as the law requires.
      </p>
    </section>

    <section id="age">
      <h2>Age</h2>
      <p>
        Freedom Wall is for people 18 and older (see the <Link href="/terms">terms of use</Link>). If you think someone
        younger has shared personal information here, tell us and we'll remove it.
      </p>
    </section>

    <section id="changes">
      <h2>Changes</h2>
      <p>
        When this notice changes, the date at the top changes too. If the change is significant, we'll say so on the
        wall.
      </p>
    </section>

    <template #related>
      <Link href="/terms">Terms of use</Link>
      <Link href="/app">The Android app</Link>
    </template>
  </LegalPage>
</template>
