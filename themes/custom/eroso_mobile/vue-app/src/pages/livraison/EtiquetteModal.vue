<template>
  <div class="fixed inset-0 z-[60] bg-black/40 flex items-end sm:items-center justify-center" @click.self="emit('close')">
    <div class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl shadow-xl max-h-[92vh] overflow-y-auto">
      <div class="sticky top-0 bg-white border-b px-5 py-3 flex items-center justify-between z-10">
        <h2 class="text-base font-bold text-gray-900"><i class="ri-price-tag-3-line text-sky-600"></i> Colis prêt · #{{ orderNid }}</h2>
        <button type="button" class="p-1 text-gray-400 hover:text-gray-600" @click="emit('close')"><i class="ri-close-line text-xl"></i></button>
      </div>

      <div v-if="loading" class="py-12 text-center text-gray-400"><i class="ri-loader-4-line animate-spin text-3xl"></i></div>

      <div v-else-if="data" class="p-5 space-y-4">
        <!-- Étiquette -->
        <div class="border-2 border-fuchsia-700 rounded-xl overflow-hidden text-sm">
          <div v-for="row in rows" :key="row.key" class="grid grid-cols-[7.5rem_1fr] border-b last:border-b-0 border-fuchsia-200">
            <div class="bg-fuchsia-50 px-3 py-2 font-bold text-gray-800">{{ row.label }}</div>
            <div class="px-3 py-1.5">
              <input
                v-if="row.edit"
                v-model="label[row.key]"
                :type="row.type || 'text'"
                :min="row.type === 'number' ? 0 : undefined"
                class="w-full border-0 border-b border-dashed border-gray-300 focus:border-sky-500 focus:ring-0 px-0 py-0.5 text-base sm:text-sm font-semibold text-gray-900"
              />
              <span v-else class="font-black" :class="row.key === 'total' ? 'text-fuchsia-700 text-base' : 'text-gray-900'">{{ row.value }}</span>
            </div>
          </div>
        </div>

        <div>
          <p class="text-xs font-bold text-gray-500 uppercase tracking-wide mb-1">Articles</p>
          <ul class="text-sm space-y-1">
            <li v-for="(l, i) in data.lines" :key="i" class="flex justify-between gap-2">
              <span class="truncate">
                {{ l.title }} <span v-if="l.qty" class="text-gray-500">×{{ formatQty(l.qty) }}</span>
                <span v-if="l.created" class="text-xs text-gray-500"> · {{ formatDay(l.created) }}</span>
              </span>
              <span v-if="l.total" class="tabular-nums text-gray-600 shrink-0">{{ formatPrice(l.total) }} Ar</span>
            </li>
            <li v-if="!data.lines.length" class="text-gray-400 text-xs">—</li>
          </ul>
        </div>

        <div class="bg-sky-50 rounded-xl px-3 py-2 text-sm">
          <span class="text-xs font-bold text-gray-500 uppercase">Livreur</span>
          <p class="font-semibold text-gray-900">
            {{ livreur.nom || 'Pas encore confié à un livreur' }}<span v-if="livreur.tel" class="font-normal text-gray-600"> · {{ livreur.tel }}</span>
          </p>
          <p v-if="livreur.date" class="text-xs text-gray-700 mt-0.5"><i class="ri-calendar-line text-sky-600"></i> Livraison : <b>{{ ymdToFr(livreur.date) }}</b></p>
        </div>

        <p v-if="!data.fields_ready" class="text-xs text-amber-700">
          Les champs de l'étiquette n'existent pas encore : lancez update.php (mises à jour 10017 et 10018) puis videz les caches pour pouvoir enregistrer.
        </p>
      </div>

      <div class="px-5">
        <p v-if="error" class="text-xs text-red-600 mb-2">{{ error }}</p>
        <p v-if="saved" class="text-xs text-emerald-700 mb-2">Infos enregistrées.</p>
      </div>

      <div v-if="data" class="px-5 pb-5 flex gap-2">
        <button
          v-if="canEdit"
          type="button"
          class="flex-1 px-4 py-2.5 rounded-lg border border-fuchsia-200 text-fuchsia-800 text-sm font-semibold hover:bg-fuchsia-50 disabled:opacity-50"
          :disabled="saving || !changed || !data.fields_ready"
          @click="save"
        >
          <i v-if="saving" class="ri-loader-4-line animate-spin mr-1"></i>
          <i v-else class="ri-save-line"></i> Enregistrer
        </button>
        <button type="button" class="flex-1 px-4 py-2.5 rounded-lg bg-fuchsia-700 text-white text-sm font-semibold hover:bg-fuchsia-800" @click="printLabel">
          <i class="ri-printer-line"></i> Imprimer
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { getEtiquette, saveEtiquette } from '../../services/api';
import { getUserRoles, etiquetteValues, remainingAmount, ymdToFr } from './livraisonShared';

const props = defineProps({
  orderNid: { type: Number, required: true },
  // Optionnel : fiche livraison affichée (sinon la dernière livraison de la commande).
  livraison: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved']);

const roles = getUserRoles();
const canEdit = roles.includes('administrator') || roles.includes('content_editor');

const data = ref(null);
const loading = ref(false);
const saving = ref(false);
const saved = ref(false);
const error = ref('');
const label = reactive({ nom: '', contact: '', adresse: '', frais: 0 });
const savedLabel = ref({ nom: '', contact: '', adresse: '', frais: 0 });

function fill(d) {
  data.value = d;
  Object.assign(label, etiquetteValues(d));
  // « Enregistré » = ce qui est réellement stocké sur la commande.
  savedLabel.value = {
    nom: d.colis_nom || '',
    contact: d.colis_contact || '',
    adresse: d.colis_adresse || '',
    frais: Number(d.frais_livraison) || 0,
  };
}

const livreur = computed(() => {
  const l = props.livraison || data.value?.livraison || {};
  return { nom: l.livreur_nom || '', tel: l.livreur_telephone || '', date: l.date_livraison || '' };
});
const prix = computed(() => Number(data.value?.total) || 0);
const avance = computed(() => Number(data.value?.avance) || 0);
const reste = computed(() => remainingAmount(data.value || {}, label.frais));
const changed = computed(
  () =>
    label.nom.trim() !== savedLabel.value.nom ||
    label.contact.trim() !== savedLabel.value.contact ||
    label.adresse.trim() !== savedLabel.value.adresse ||
    (Number(label.frais) || 0) !== savedLabel.value.frais,
);

const rows = computed(() => [
  { key: 'nom', label: 'Nom', edit: true },
  { key: 'contact', label: 'Contact', edit: true, type: 'tel' },
  { key: 'adresse', label: 'Adresse', edit: true },
  { key: 'prix', label: 'Prix du colis', value: `${formatPrice(prix.value)} Ar` },
  { key: 'avance', label: 'Avance payée', value: `${formatPrice(avance.value)} Ar` },
  { key: 'frais', label: 'Livraison', edit: canEdit, type: 'number', value: `${formatPrice(label.frais)} Ar` },
  { key: 'total', label: 'Reste à payer', value: `${formatPrice(reste.value)} Ar` },
]);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const res = await getEtiquette(props.orderNid);
    if (!res.data?.etiquette) throw new Error(res.data?.message);
    fill(res.data.etiquette);
  } catch (e) {
    error.value = e?.response?.data?.message || e?.message || 'Impossible de charger la commande.';
  } finally {
    loading.value = false;
  }
}

async function save() {
  if (saving.value) return false;
  saving.value = true;
  error.value = '';
  saved.value = false;
  try {
    const res = await saveEtiquette({
      order_nid: props.orderNid,
      nom: label.nom.trim(),
      contact: label.contact.trim(),
      adresse: label.adresse.trim(),
      frais: Number(label.frais) || 0,
    });
    if (!res.data?.status) throw new Error(res.data?.message);
    const d = res.data.etiquette;
    savedLabel.value = { nom: d.colis_nom || '', contact: d.colis_contact || '', adresse: d.colis_adresse || '', frais: Number(d.frais_livraison) || 0 };
    data.value = { ...data.value, ...d };
    saved.value = true;
    emit('saved', d);
    return true;
  } catch (e) {
    error.value = e?.response?.data?.message || e?.message || "Erreur lors de l'enregistrement.";
    return false;
  } finally {
    saving.value = false;
  }
}

function esc(v) {
  return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

async function printLabel() {
  // Ouvrir la fenêtre tout de suite (sinon bloquée comme pop-up), enregistrer ensuite.
  const w = window.open('', '_blank', 'width=480,height=640');
  if (canEdit && data.value?.fields_ready && changed.value) await save();
  if (!w) {
    error.value = 'Autorisez les fenêtres pop-up pour imprimer.';
    return;
  }
  const items = (data.value?.lines || [])
    .map((l) => `<li>${esc(l.title)}${l.qty ? ` ×${esc(formatQty(l.qty))}` : ''}${l.created ? ` · ${esc(formatDay(l.created))}` : ''}</li>`)
    .join('');
  const tr = (k, v, cls = '') => `<tr><th>${k}</th><td class="${cls}">${v}</td></tr>`;
  const liv = props.livraison || data.value?.livraison;
  w.document.write(`<!DOCTYPE html><html><head><meta charset="utf-8"><title>Colis #${esc(props.orderNid)}</title>
<style>
  body{font-family:Arial,Helvetica,sans-serif;margin:16px;color:#111}
  table{width:100%;border-collapse:collapse;border:3px solid #6b21a8}
  th,td{border:1px solid #6b21a8;padding:8px 10px;font-size:16px;text-align:left;vertical-align:top}
  th{width:38%;background:#fdf4ff;white-space:nowrap}
  td{font-weight:bold}
  .total{font-size:20px}
  .meta{margin-top:12px;font-size:13px}
  .meta ul{margin:4px 0 0 18px;padding:0}
  @media print{body{margin:0}}
</style></head><body>
<table>
${tr('Nom', esc(label.nom))}
${tr('Contact', esc(label.contact))}
${tr('Adresse', esc(label.adresse))}
${tr('Prix du colis', `${esc(formatPrice(prix.value))} Ar`)}
${tr('Avance payée', `${esc(formatPrice(avance.value))} Ar`)}
${tr('Livraison', `${esc(formatPrice(label.frais))} Ar`)}
${tr('Reste à payer', `${esc(formatPrice(reste.value))} Ar`, 'total')}
</table>
<div class="meta">
  <div><b>Articles :</b><ul>${items || '<li>—</li>'}</ul></div>
  <div style="margin-top:6px"><b>Livreur :</b> ${esc(livreur.value.nom || '—')}${livreur.value.tel ? ` · ${esc(livreur.value.tel)}` : ''}</div>${livreur.value.date ? `
  <div><b>Livraison :</b> ${esc(ymdToFr(livreur.value.date))}</div>` : ''}
  <div style="margin-top:6px;color:#555">Commande #${esc(props.orderNid)}${liv?.nid ? ` · Livraison #${esc(liv.nid)}` : ''}</div>
</div>
<script>window.onload=function(){window.print();}<\/script>
</body></html>`);
  w.document.close();
}

function formatPrice(v) {
  return Math.round(Number(v) || 0).toLocaleString('fr-FR');
}
// Date d'ajout d'une ligne d'article (jj/mm/aaaa).
function formatDay(ts) {
  return ts ? new Date(ts * 1000).toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric' }) : '';
}

function formatQty(q) {
  const n = Number(q) || 0;
  return Number.isInteger(n) ? String(n) : String(n).replace('.', ',');
}

onMounted(load);
</script>
