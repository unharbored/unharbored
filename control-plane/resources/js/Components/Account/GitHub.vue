<script setup>
import { router, usePage } from '@inertiajs/vue3';
import Btn from '../ui/Btn.vue';
import Chip from '../ui/Chip.vue';
import FormError from '../ui/FormError.vue';
import Panel from '../ui/Panel.vue';
import { confirm } from '../../composables/useConsole';

defineProps({ github: Object });
const page = usePage();

async function disconnect() {
    if (await confirm({ title: 'Disconnect GitHub?', message: 'Applications already deployed keep working: their deploy keys and webhooks stay on the repositories. New applications cannot pick from GitHub until you connect again.', ok: 'Disconnect', tone: 'danger' })) {
        router.delete('/account/github', { preserveScroll: true });
    }
}
</script>

<template>
  <Panel id="github-accounts" title="GitHub" note="Connect your GitHub account to pick repositories for new applications. Unharbored adds a read-only deploy key and a push webhook to each repository you deploy.">
      <FormError :message="page.props.errors?.github" />
      <template v-if="github.login">
        <p class="flex flex-wrap items-center justify-between gap-3">
          <span>Connected as <b class="font-semibold text-ink-strong">{{ github.login }}</b> <Chip>connected</Chip></span>
          <Btn small danger @click="disconnect">Disconnect</Btn>
        </p>
        <span class="text-[13px] text-faint">Repositories in an organisation show up once that organisation lets this app see them (GitHub, your organisation's settings, Third-party access). Adding the deploy key and webhook needs admin access to the repository; without it you are shown the key to add yourself.</span>
      </template>
      <template v-else-if="github.configured">
        <p><Btn small primary href="/account/github/connect">Connect GitHub</Btn></p>
        <span class="text-[13px] text-faint">GitHub asks you to allow access to your repositories, including private ones. Servers never get that access: they clone with the deploy key.</span>
      </template>
      <p v-else class="text-faint">GitHub sign-in is not set up on this instance yet. Whoever runs it creates an OAuth app on GitHub and sets GITHUB_CLIENT_ID and GITHUB_CLIENT_SECRET (see the self-hosting guide). Public repositories work without it.</p>
  </Panel>
</template>
