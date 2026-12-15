<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 left-0 right-0 lg:left-64 bg-white shadow-sm z-40 border-b border-sky-100">
      <div class="flex items-center justify-between gap-2 px-4 py-3">
        <div class="flex items-center gap-2 min-w-0">
          <button type="button" class="p-1 -ml-1 text-gray-600" title="Retour" @click="goBack">
            <i class="ri-arrow-left-line ri-lg"></i>
          </button>
          <h1 class="text-lg font-semibold text-gray-900 truncate">
            Tout est prêt · #{{ nid }}<span v-if="liv?.livreur_nom" class="text-gray-400"> · {{ liv.livreur_nom }}</span>
          </h1>
        </div>
        <button type="button" class="p-2 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-50" :disabled="loading" title="Actualiser" @click="load">
          <i :class="['ri-refresh-line text-lg', loading ? 'animate-spin' : '']"></i>
        </button>
      </div>
    </nav>

    <main class="pt-20 pb-28 px-4 lg:ml-64 max-w-3xl">
      <div v-if="loading && !liv" class="py-12 text-center text-gray-400"><i class="ri-loader-4-line animate-spin text-3xl"></i></div>
      <div v-if="error" class="mt-3 bg-red-50 border border-red-200 text-red-700 rounded-lg p-2 text-xs whitespace-pre-line">{{ error }}</div>

      <div v-if="liv" class="py-4 space-y-4">
        <div class="bg-sky-50/60 border border-sky-100 rounded-xl p-3 text-sm flex flex-wrap gap-x-6 gap-y-1">
          <span><b>Livreur :</b> {{ liv.livreur_nom || '—' }}<template v-if="liv.livreur_telephone"> · {{ liv.livreur_telephone }}</template></span>
          <span v-if="liv.date_livraison"><b>Livraison :</b> {{ ymdToFr(liv.date_livraison) }}</span>
          <span><b>Colis :</b> {{ labels.length }}</span>
          <span><b>À encaisser :</b> <span class="font-black text-sky-700">{{ formatPrice(grandTotal) }} Ar</span></span>
        </div>

        <p v-if="!labels.length" class="text-sm text-gray-400 py-6 text-center">Aucune commande dans cette livraison.</p>

        <div class="grid sm:grid-cols-2 gap-3">
          <div v-for="e in labels" :key="e.nid" class="bg-white rounded-xl shadow-sm p-3 space-y-2">
            <div class="flex items-center justify-between gap-2">
              <p class="text-xs text-gray-500 truncate">
                <span :class="['px-1.5 py-0.5 rounded text-[9px] font-bold uppercase mr-1', e.space === 'boutique' ? 'bg-emerald-50 text-emerald-700' : 'bg-indigo-50 text-indigo-700']">
                  {{ e.space === 'boutique' ? 'Boutique' : 'Sur commande' }}
                </span>
                #{{ e.nid }} · {{ orderClientLabel(e) }}
              </p>
              <button v-if="!e.error" type="button" class="shrink-0 px-2 py-1 rounded-lg text-xs font-bold bg-fuchsia-50 text-fuchsia-800 hover:bg-fuchsia-100" @click="editNid = e.nid">
                <i class="ri-edit-line"></i> Modifier
              </button>
            </div>

            <p v-if="e.error" class="text-xs text-red-600">{{ e.error }}</p>
            <template v-else>
              <div class="border-2 border-fuchsia-700 rounded-lg overflow-hidden text-sm">
                <div v-for="r in rowsFor(e)" :key="r.k" class="grid grid-cols-[6.5rem_1fr] border-b last:border-b-0 border-fuchsia-200">
                  <div class="bg-fuchsia-50 px-2 py-1.5 font-bold text-gray-800">{{ r.k }}</div>
                  <div :class="['px-2 py-1.5 font-bold break-words', r.total ? 'text-fuchsia-700 text-base' : 'text-gray-900', !r.v ? 'text-amber-600 font-normal italic' : '']">
                    {{ r.v || 'à compléter' }}
                  </div>
                </div>
              </div>
              <p v-if="e.lines?.length" class="text-[11px] text-gray-500 break-words">
                {{ e.lines.map((l) => l.title.trim() + (l.qty ? ' ×' + formatQty(l.qty) : '') + (l.created ? ' (' + lineDateLabel(l) + ')' : '')).join(' · ') }}
              </p>
            </template>
          </div>
        </div>
      </div>
    </main>

    <div v-if="labels.length" class="fixed bottom-0 left-0 right-0 lg:left-64 bg-white border-t px-4 py-3 z-40">
      <div class="max-w-3xl flex items-center gap-3">
        <p v-if="missing" class="flex-1 text-xs text-amber-700">{{ missing }} étiquette(s) incomplète(s).</p>
        <p v-else class="flex-1 text-xs text-emerald-700"><i class="ri-checkbox-circle-line"></i> Toutes les étiquettes sont complètes.</p>
        <button type="button" class="px-5 py-2.5 rounded-lg bg-fuchsia-700 text-white text-sm font-semibold hover:bg-fuchsia-800" @click="printAll">
          <i class="ri-printer-line"></i> Imprimer tout ({{ printable.length }})
        </button>
      </div>
    </div>

    <EtiquetteModal v-if="editNid" :order-nid="editNid" :livraison="liv" @close="editNid = null" @saved="onSaved" />
  </div>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { getLivraisonDetail, getEtiquette } from '../../services/api';
import { etiquetteValues, lineDateLabel, orderClientLabel, remainingAmount, ymdToFr } from './livraisonShared';
import EtiquetteModal from './EtiquetteModal.vue';

const route = useRoute();
const router = useRouter();
const nid = computed(() => Number(route.params.nid));

const liv = ref(null);
const labels = ref([]);
const loading = ref(false);
const error = ref('');
const editNid = ref(null);

function toLabel(d) {
  const v = etiquetteValues(d);
  const prix = Number(d.total) || 0;
  return { ...d, ...v, prix, montant: remainingAmount(d, v.frais) };
}

async function loadLabel(o) {
  try {
    const res = await getEtiquette(o.nid);
    if (!res.data?.etiquette) throw new Error(res.data?.message);
    return toLabel({ space: o.space, ...res.data.etiquette });
  } catch (e) {
    return { nid: o.nid, space: o.space, title: o.title, error: e?.response?.data?.message || e?.message || 'Impossible de charger.' };
  }
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const d = await getLivraisonDetail(nid.value);
    liv.value = d.data.livraison;
    labels.value = await Promise.all((liv.value.orders || []).map(loadLabel));
  } catch (e) {
    error.value = e?.response?.data?.message || e?.message || 'Impossible de charger la livraison.';
  } finally {
    loading.value = false;
  }
}

async function onSaved(d) {
  const i = labels.value.findIndex((x) => x.nid === d.nid);
  if (i >= 0) labels.value[i] = await loadLabel(labels.value[i]);
}

const printable = computed(() => labels.value.filter((e) => !e.error));
const grandTotal = computed(() => printable.value.reduce((s, e) => s + e.montant, 0));
const missing = computed(() => printable.value.filter((e) => !e.nom || !e.contact || !e.adresse).length);

function rowsFor(e) {
  return [
    { k: 'Nom', v: e.nom },
    { k: 'Contact', v: e.contact },
    { k: 'Adresse', v: e.adresse },
    { k: 'Prix du colis', v: `${formatPrice(e.prix)} Ar` },
    { k: 'Avance payée', v: `${formatPrice(e.avance)} Ar` },
    { k: 'Livraison', v: `${formatPrice(e.frais)} Ar` },
    { k: 'Reste à payer', v: `${formatPrice(e.montant)} Ar`, total: true },
  ];
}

function esc(v) {
  return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function printAll() {
  const w = window.open('', '_blank', 'width=800,height=900');
  if (!w) {
    error.value = 'Autorisez les fenêtres pop-up pour imprimer.';
    return;
  }
  const l = liv.value || {};
  const livreur = `${esc(l.livreur_nom || '—')}${l.livreur_telephone ? ` · ${esc(l.livreur_telephone)}` : ''}`;
  const cards = printable.value
    .map((e) => {
      const rows = rowsFor(e)
        .map((r) => `<tr><th>${r.k}</th><td class="${r.total ? 'total' : ''}">${esc(r.v)}</td></tr>`)
        .join('');
      const items = (e.lines || []).map((x) => `${esc(x.title)}${x.qty ? ` ×${esc(formatQty(x.qty))}` : ''}${x.created ? ` (${esc(lineDateLabel(x))})` : ''}`).join(' · ');
      return `<div class="label"><table>${rows}</table>
<div class="meta">${items ? `<div><b>Articles :</b> ${items}</div>` : ''}<div><b>Livreur :</b> ${livreur}</div>${l.date_livraison ? `<div><b>Livraison :</b> ${esc(ymdToFr(l.date_livraison))}</div>` : ''}
<div class="ref">Commande #${esc(e.nid)} · Livraison #${esc(l.nid || nid.value)}</div></div></div>`;
    })
    .join('');
  w.document.write(`<!DOCTYPE html><html><head><meta charset="utf-8"><title>Livraison #${esc(l.nid || nid.value)} · étiquettes</title>
<style>
  body{font-family:Arial,Helvetica,sans-serif;margin:12px;color:#111}
  .grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
  .label{break-inside:avoid;page-break-inside:avoid;border:1px dashed #999;padding:8px}
  table{width:100%;border-collapse:collapse;border:3px solid #6b21a8}
  th,td{border:1px solid #6b21a8;padding:6px 8px;font-size:14px;text-align:left;vertical-align:top}
  th{width:38%;background:#fdf4ff;white-space:nowrap}
  td{font-weight:bold}
  .total{font-size:17px}
  .meta{margin-top:6px;font-size:12px;line-height:1.4}
  .ref{color:#555}
  @media print{body{margin:0}.label{border-color:#ccc}}
</style></head><body><div class="grid">${cards}</div>
<script>window.onload=function(){window.print();}<\/script></body></html>`);
  w.document.close();
}

function goBack() {
  if (window.history.length > 1) router.back();
  else router.push(`/livraison/livraisons/${nid.value}`);
}

function formatPrice(v) {
  return Math.round(Number(v) || 0).toLocaleString('fr-FR');
}
function formatQty(q) {
  const n = Number(q) || 0;
  return Number.isInteger(n) ? String(n) : String(n).replace('.', ',');
}

watch(nid, load);
onMounted(load);
</script>
