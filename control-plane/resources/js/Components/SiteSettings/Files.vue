<script setup>
import Badge from '../ui/Badge.vue';
import Btn from '../ui/Btn.vue';
import Field from '../ui/Field.vue';
import FormError from '../ui/FormError.vue';
import Notice from '../ui/Notice.vue';
import Panel from '../ui/Panel.vue';
import Toggle from '../ui/Toggle.vue';
import { ref } from 'vue';
import { useSiteSettings } from '../../composables/useSiteSettings';

const props = defineProps({ site: Object, data: Object });
const { send, ask, error } = useSiteSettings(() => props.site.id);

const label = ref('');
const deploy = ref(true);
const pasted = ref([{ path: 'index.html', content: '' }]);
const files = ref([]);
const paths = ref([]);

const mb = (bytes) => (bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1)} MB`);

/** Files chosen one by one, or a whole folder (its own name is dropped from each path). */
function choose(event) {
    const list = Array.from(event.target.files ?? []);
    files.value = list;
    paths.value = list.map((f) => (f.webkitRelativePath ? f.webkitRelativePath.split('/').slice(1).join('/') : f.name));
}

const hasInput = () => files.value.length > 0 || pasted.value.some((p) => p.path.trim() !== '' && p.content !== '');

function save() {
    send('files', {
        label: label.value,
        deploy: deploy.value,
        pasted: pasted.value.filter((p) => p.path.trim() !== ''),
        files: files.value,
        paths: paths.value,
    }, { forceFormData: true, onSuccess: () => { pasted.value = [{ path: 'index.html', content: '' }]; files.value = []; paths.value = []; label.value = ''; } });
}

async function deployVersion(v) {
    const message = v.live ? `Deploy version ${v.number} again?` : `Put version ${v.number} live? ${props.site.domain} shows it from now on.`;
    if (await ask({ title: v.live ? 'Deploy again?' : 'Put this version live?', message, ok: 'Deploy' })) send('files/deploy', { version: v.number }, { preserveState: false });
}

async function remove(v) {
    if (await ask({ title: `Delete version ${v.number}?`, message: `Version ${v.number} is deleted from the saved list and from the server. The live site is not changed.`, ok: 'Delete', tone: 'danger' })) {
        send('files/delete', { version: v.number });
    }
}
</script>

<template>
  <Panel id="versions" title="Versions" :note="`The last ${data.keep} saves are kept`">
    <p v-if="data.versions.length === 0" class="m-0 text-[13px] text-faint">Nothing saved yet. Add the first files below.</p>
    <div v-for="v in data.versions" :key="v.number" class="flex flex-wrap items-center justify-between gap-3 border-b border-line-soft py-2 last:border-b-0">
      <span>
        <b>Version {{ v.number }}</b> <Badge v-if="v.live" status="live">Live</Badge>
        <span v-if="v.label"> · {{ v.label }}</span>
        <span class="text-[13px] text-faint"> · {{ v.files }} file{{ v.files === 1 ? '' : 's' }} · {{ mb(v.size) }} · {{ v.ago }}<template v-if="v.savedBy"> · {{ v.savedBy }}</template> · kept {{ v.storage === 'bucket' ? 'in your bucket' : 'on the server' }}</span>
      </span>
      <span class="flex flex-wrap gap-2">
        <Btn small @click="deployVersion(v)">{{ v.live ? 'Deploy again' : 'Deploy this version' }}</Btn>
        <Btn small danger :disabled="v.live" @click="remove(v)">Delete</Btn>
      </span>
    </div>
    <Notice v-if="!data.hasBucket && data.versions.length > 0" tone="plain">Versions are kept on this application's server only. If the server is lost, they are lost with it. Attach a bucket under Database &amp; backups to keep them elsewhere.</Notice>
    <FormError :message="error('files')" />
  </Panel>

  <Panel id="add" title="Add a version" note="Paste files, choose files or a folder, or upload a zip">
    <p class="m-0 text-[13px] text-muted">Everything you save is public: anyone with the address can read it. Do not put keys, passwords or private data in these files. Up to {{ data.limits.megabytes }} MB and {{ data.limits.files }} files. PHP and hidden files are refused.</p>

    <div v-for="(p, i) in pasted" :key="i" class="flex flex-col gap-2 border-b border-line-soft pb-3">
      <Field :label="i === 0 ? 'File name' : `File ${i + 1} name`" v-slot="{ id }"><input :id="id" v-model="p.path" placeholder="index.html" autocomplete="off" spellcheck="false"></Field>
      <Field label="Contents" v-slot="{ id }"><textarea :id="id" v-model="p.content" rows="8" spellcheck="false" class="font-mono"></textarea></Field>
    </div>
    <div class="flex flex-wrap gap-2"><Btn small @click="pasted.push({ path: '', content: '' })">Paste another file</Btn></div>

    <div class="flex flex-wrap items-end gap-3">
      <Field label="Or choose files, a folder or a zip" v-slot="{ id }"><input :id="id" type="file" multiple @change="choose"></Field>
      <Field label="Or a whole folder" v-slot="{ id }"><input :id="id" type="file" webkitdirectory @change="choose"></Field>
    </div>
    <span v-if="files.length > 0" class="text-[13px] text-faint">{{ files.length }} file{{ files.length === 1 ? '' : 's' }} chosen.</span>

    <Field label="Note (optional)" v-slot="{ id }"><input :id="id" v-model="label" maxlength="120" placeholder="New pricing page" autocomplete="off"></Field>
    <Toggle v-model="deploy">Put it live as soon as it is saved</Toggle>
    <FormError :message="error('files')" />
    <div class="flex flex-wrap gap-2"><Btn primary :disabled="!hasInput()" @click="save">{{ deploy ? 'Save and deploy' : 'Save version' }}</Btn></div>
  </Panel>
</template>
