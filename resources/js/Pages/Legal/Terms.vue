<script setup>
import { Head, Link } from '@inertiajs/vue3';
import LegalPage from '../../Components/LegalPage.vue';

// The rules and helplines come from config (mobile.rules, moderation.support),
// the same lists the wall's rail, the app's composer and the post-submit
// screen show, so the terms can't drift from what people actually see.
defineProps({
  rules: { type: Array, default: () => [] },
  helplines: { type: Array, default: () => [] },
});
</script>

<template>
  <Head title="Terms of use" />

  <LegalPage
    badge="Terms of use"
    title="The deal, in plain words"
    updated="18 December 2026"
    lede="Using BSU Freedom Wall, the website or the Android app, means you agree to these terms. They're short on purpose."
  >
    <section id="about">
      <h2>Who runs it</h2>
      <p>
        BSU Freedom Wall is run by the Freedom Wall team, an independent student-run project. It is not run by,
        approved by or affiliated with BSU, and nothing posted here speaks for the university.
      </p>
    </section>

    <section id="age">
      <h2>You must be 18 or older</h2>
      <p>
        Freedom Wall is for people 18 and up. If you're younger, please don't post, comment, chat or create an account.
      </p>
    </section>

    <section id="rules">
      <h2>The rules</h2>
      <ol v-if="rules.length">
        <li v-for="rule in rules" :key="rule.title">
          <b>{{ rule.title }}</b> {{ rule.body }}
        </li>
      </ol>
      <p>Never allowed, anywhere on the wall:</p>
      <ul>
        <li>Bullying, harassment, threats, or posts meant to shame someone.</li>
        <li>Naming or identifying people, or sharing anyone's personal details, photos or private messages.</li>
        <li>Hate against anyone for who they are.</li>
        <li>Sexual content, and anything sexual involving a minor, ever.</li>
        <li>Anything illegal, including encouraging violence or self-harm.</li>
        <li>Spam, ads, scams, and pretending to be someone else.</li>
        <li>Getting around moderation or limits: bots, extra devices or accounts used to dodge a block, or flooding.</li>
      </ul>
    </section>

    <section id="moderation">
      <h2>How moderation works</h2>
      <ul>
        <li>A person reads every post before it goes up. We don't have to publish anything.</li>
        <li>
          A moderator may trim a post before approving it, for example to take out a name or a phone number.
        </li>
        <li>Comments, threads and chat go up straight away and come down when they break the rules.</li>
        <li>
          We can remove anything, and limit or block posting from a device or an account, when the rules are broken.
        </li>
      </ul>
    </section>

    <section id="content">
      <h2>What you post</h2>
      <p>
        You're responsible for what you post, and it stays yours. By posting, you let us store it, show it on the website
        and in the app, and share it on Freedom Wall's own pages elsewhere, such as our Facebook Page. Only post what
        you have the right to share.
      </p>
    </section>

    <section id="anonymity">
      <h2>How anonymous it is</h2>
      <p>
        Other people never see who posted. But anonymous isn't untraceable: to stop abuse we keep a hashed IP address
        and a device or browser token with what you send (the <Link href="/privacy">privacy notice</Link> has the
        details). We hand information over only when the law requires it, or when someone's life is at serious risk.
        And if a post describes you or your situation in detail, people may recognise you from it.
      </p>
    </section>

    <section id="help">
      <h2>If you're struggling</h2>
      <p>
        Freedom Wall isn't an emergency or counselling service. If you or someone else is in danger right now, call
        911.
      </p>
      <ul v-if="helplines.length">
        <li v-for="line in helplines" :key="line">{{ line }}</li>
      </ul>
    </section>

    <section id="app">
      <h2>The Android app</h2>
      <p>
        Get the app only from <Link href="/app">the download page</Link>. It updates itself and asks before
        installing. Don't modify, repackage or redistribute it, or use it (or the website) through scripts or bots.
      </p>
    </section>

    <section id="warranty">
      <h2>No guarantees</h2>
      <p>
        We run Freedom Wall as is, as well as we can. We may change or stop any part of it, and it may sometimes be
        down. Posts are the views of the people who wrote them, not ours. As far as the law allows, we aren't liable for
        what other people post or for losses from using the site or the app; we act on reports as fast as we can.
      </p>
    </section>

    <section id="changes">
      <h2>Changes and the law</h2>
      <p>
        When these terms change, the date at the top changes too, and significant changes are announced on the wall.
        Using Freedom Wall after a change means you accept it. These terms are governed by the laws of the
        Philippines.
      </p>
      <p>Questions: <a href="mailto:support@omaykan.com">support@omaykan.com</a>.</p>
    </section>

    <template #related>
      <Link href="/privacy">Privacy notice</Link>
      <Link href="/wall">Back to the wall</Link>
    </template>
  </LegalPage>
</template>
