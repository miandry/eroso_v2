<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 left-0 right-0 lg:left-64 bg-white shadow-sm z-40 border-b border-sky-100">
      <div class="flex items-center justify-between gap-2 px-4 py-3">
        <div class="flex items-center gap-2 min-w-0">
          <button type="button" class="p-1 -ml-1 text-gray-600" title="Retour" @click="router.push('/livraison/livreurs')">
            <i class="ri-arrow-left-line ri-lg"></i>
          </button>
          <h1 class="text-lg font-semibold text-gray-900 truncate">{{ livreur?.nom || 'Livreur' }}</h1>
        </div>
        <div class="flex items-center gap-2">
          <button type="button" class="p-2 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-50" :disabled="loading" @click="loadAll">
            <i :class="['ri-refresh-line text-lg', loading ? 'animate-spin' : '']"></i>
          </button>
          <button v-if="canEdit && livreur" type="button" class="p-2 rounded-lg text-gray-500 hover:bg-gray-100" title="Modifier" @click="formOpen = true">
            <i class="ri-edit-line text-lg"></i>
          </button>
        </div>
      </div>
    </nav>

    <main class="pt-20 pb-24 px-4 lg:ml-64 max-w-3xl">
      <div v-if="error" class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-3 text-sm mb-3">{{ error }}</div>
      <div v-if="loading && !livreur" class="py-12 text-center text-gray-400"><i class="ri-loader-4-line animate-spin text-3xl"></i></div>

      <template v-if="livreur">
        <div class="bg-gradient-to-br from-sky-500 to-cyan-700 rounded-3xl p-5 text-white shadow-lg mb-4">
          <div class="flex items-center gap-3">
            <div class="w-12 h-12 rounded-full bg-white/20 flex items-center justify-center text-xl font-bold">{{ livreur.nom.charAt(0).toUpperCase() }}</div>
            <div class="min-w-0">
              <p class="text-lg font-bold truncate">{{ livreur.nom }}</p>
              <a v-if="livreur.telephone" :href="`tel:${livreur.telephone}`" class="text-sm text-sky-50 hover:underline">
                <i class="ri-phone-line"></i> {{ livreur.telephone }}
              </a>
            </div>
          </div>
          <p v-if="livreur.notes" class="text-xs text-sky-50 mt-3 whitespace-pre-line">{{ livreur.notes }}</p>
          <div class="grid grid-cols-3 gap-2 mt-4 text-center">
            <div class="bg-white/15 rounded-xl py-2">
              <p class="text-xl font-black tabular-nums">{{ livreur.en_cours_commandes }}</p>
              <p class="text-[10px] text-sky-50">commande(s) chez lui</p>
            </div>
            <div class="bg-white/15 rounded-xl py-2">
              <p class="text-base font-black tabular-nums pt-1">{{ formatPrice(livreur.en_cours_montant) }}</p>
              <p class="text-[10px] text-sky-50">Ar à encaisser</p>
            </div>
            <div class="bg-white/15 rounded-xl py-2">
              <p class="text-xl font-black tabular-nums">{{ livreur.colis_total }}</p>
              <p class="text-[10px] text-sky-50">colis · {{ livreur.livraisons }} livraison(s)</p>
            </div>
          </div>
        </div>

        <div class="relative mb-3">
          <i class="ri-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
          <input
            v-model="search"
            type="search"
            placeholder="Client, produit, montant, téléphone, notes…"
            aria-label="Rechercher dans les commandes de ce livreur"
            class="w-full pl-9 pr-9 py-2.5 border border-gray-200 rounded-xl text-base sm:text-sm bg-white focus:outline-none focus:ring-2 focus:ring-sky-200"
          />
          <button
            v-if="search"
            type="button"
            aria-label="Effacer la recherche"
            class="absolute right-2 top-1/2 -translate-y-1/2 w-7 h-7 rounded-full text-gray-400 hover:bg-gray-100 hover:text-gray-700"
            @click="search = ''"
          >
            <i class="ri-close-line"></i>
          </button>
        </div>

        <div class="flex gap-2 mb-3">
          <button
            v-for="t in [
              { id: 'en_cours', label: searching ? `Colis en cours (${filteredEnCours.length} / ${enCours.length})` : `Colis en cours (${enCours.length})` },
              { id: 'historique', label: searching ? `Livraisons (${filteredHistory.length} / ${history.length} chargées)` : `Livraisons (${histTotal})` },
            ]"
            :key="t.id"
            type="button"
            :class="['px-3 py-1.5 rounded-full text-xs font-bold', tab === t.id ? 'bg-sky-600 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200']"
            @click="tab = t.id"
          >
            {{ t.label }}
          </button>
        </div>

        <!-- Commandes encore chez le livreur -->
        <div v-if="tab === 'en_cours'" class="space-y-3">
          <p v-if="!enCours.length" class="py-10 text-center text-sm text-gray-400">Aucune commande en cours chez ce livreur.</p>
          <p v-else-if="!filteredEnCours.length" class="py-10 text-center text-sm text-gray-400">Aucune commande en cours ne correspond à « {{ search.trim() }} ».</p>
          <article v-for="o in filteredEnCours" :key="o.space + o.nid" class="bg-white border border-sky-100 rounded-2xl shadow-sm p-4">
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <span :class="['px-2 py-0.5 rounded-full text-[10px] font-bold uppercase', o.space === 'boutique' ? 'bg-emerald-50 text-emerald-700' : 'bg-indigo-50 text-indigo-700']">
                  {{ o.space === 'boutique' ? 'Boutique' : 'Sur commande' }}
                </span>
                <p class="text-sm font-bold text-gray-900 mt-1 break-words">#{{ o.nid }} · {{ orderClientLabel(o) }}</p>
                <p v-if="orderDateLabel(o)" class="text-[11px] text-gray-500">{{ orderDateLabel(o) }}</p>
              </div>
              <p class="text-lg font-black text-sky-700 shrink-0">{{ formatPrice(o.total) }} Ar</p>
            </div>
            <p v-if="o.client_name || o.colis_nom" class="text-xs text-gray-700 mt-1 flex items-center gap-1">
              <i class="ri-user-line text-gray-400"></i>
              <span class="break-words">{{ o.client_name || o.colis_nom }}</span>
              <span v-if="o.colis_contact || o.client_contact" class="text-gray-500">· {{ o.colis_contact || o.client_contact }}</span>
            </p>
            <p class="text-xs mt-1 flex items-start gap-1">
              <i class="ri-map-pin-line text-sky-600 mt-px"></i>
              <span v-if="orderAddress(o)" class="break-words text-gray-800 font-medium">{{ orderAddress(o) }}</span>
              <span v-else class="text-gray-400 italic">Adresse non renseignée</span>
            </p>
            <p v-if="o.lines && o.lines.length" class="text-xs text-gray-600 mt-1 break-words">
              {{ o.lines.map((l) => `${l.title.trim()} ×${l.qty}`).join(' ; ') }}
            </p>
            <p v-if="o.notes" class="text-xs text-gray-500 mt-1 line-clamp-2 whitespace-pre-line">{{ o.notes }}</p>
            <p class="text-[11px] text-gray-400 mt-1">Remise au livreur le {{ formatDateTime(o.livraison_created) }} · livraison #{{ o.livraison_nid }}</p>
            <div class="flex flex-wrap gap-2 mt-3">
              <button type="button" class="px-3 py-2 rounded-xl text-xs font-bold bg-fuchsia-50 text-fuchsia-700 hover:bg-fuchsia-100" @click="labelNid = o.nid">
                <i class="ri-price-tag-3-line"></i> Prêt
              </button>
              <router-link :to="`/livraison/voir/${o.space}/${o.nid}`" class="px-3 py-2 rounded-xl text-xs font-bold bg-sky-50 text-sky-700 hover:bg-sky-100">
                <i class="ri-eye-line"></i> Voir
              </router-link>
            </div>
            <div v-if="canEdit" class="flex flex-wrap gap-2 mt-2">
              <template v-if="o.space === 'boutique'">
                <button type="button" class="flex-1 min-w-[6rem] px-3 py-2 rounded-xl text-xs font-bold bg-green-600 text-white hover:bg-green-700 disabled:opacity-50" :disabled="savingKey === key(o)" @click="setStatus(o, 'livre_p')">Livré P</button>
                <button type="button" class="flex-1 min-w-[6rem] px-3 py-2 rounded-xl text-xs font-bold bg-amber-500 text-white hover:bg-amber-600 disabled:opacity-50" :disabled="savingKey === key(o)" @click="setStatus(o, 'livre_np')">Livré NP</button>
                <button type="button" class="px-3 py-2 rounded-xl text-xs font-bold bg-blue-50 text-blue-700 hover:bg-blue-100 disabled:opacity-50" :disabled="savingKey === key(o)" @click="setStatus(o, 'sortie')">Retour sortie</button>
              </template>
              <template v-else>
                <button v-if="isAdmin" type="button" class="flex-1 min-w-[6rem] px-3 py-2 rounded-xl text-xs font-bold bg-emerald-600 text-white hover:bg-emerald-700 disabled:opacity-50" :disabled="savingKey === key(o)" @click="setStatus(o, 'payer_recue')">Payé reçu</button>
                <button type="button" class="px-3 py-2 rounded-xl text-xs font-bold bg-blue-50 text-blue-700 hover:bg-blue-100 disabled:opacity-50" :disabled="savingKey === key(o)" @click="setStatus(o, 'recue_a_mada')">Retour reçue à Mada</button>
                <router-link :to="`/livraison/commande/${o.nid}`" class="px-3 py-2 rounded-xl text-xs font-bold bg-indigo-50 text-indigo-700 hover:bg-indigo-100">Détail</router-link>
              </template>
            </div>
          </article>
        </div>

        <!-- Historique des livraisons de ce livreur -->
        <div v-else class="space-y-3">
          <p v-if="!history.length" class="py-10 text-center text-sm text-gray-400">Aucune livraison.</p>
          <p v-else-if="!filteredHistory.length" class="py-10 text-center text-sm text-gray-400">Aucune livraison chargée ne contient « {{ search.trim() }} ».</p>
          <article v-for="l in filteredHistory" :key="l.nid" class="bg-white border border-gray-100 rounded-2xl shadow-sm p-4 cursor-pointer hover:border-sky-300" @click="router.push(`/livraison/livraisons/${l.nid}`)">
            <div class="flex items-start justify-between gap-2">
              <div>
                <p class="text-sm font-bold text-gray-900"><i class="ri-calendar-line text-sky-600"></i> Livraison {{ ymdToFr(l.date_livraison) || formatDateTime(l.created) }}</p>
                <p class="text-[11px] text-gray-400">Créée le {{ formatDateTime(l.created) }}</p>
              </div>
              <div class="text-right shrink-0">
                <p class="text-sm font-black text-sky-700">{{ formatPrice(l.orders_total) }} Ar</p>
                <p class="text-[11px] text-gray-500">{{ l.nombre_colis }} colis · {{ l.orders_count }} commande(s)</p>
              </div>
            </div>
            <p v-if="l.notes" class="text-xs text-gray-600 mt-2 bg-gray-50 rounded-lg p-2 whitespace-pre-line">{{ l.notes }}</p>
            <ul class="mt-2 space-y-1">
              <li
                v-for="o in l.orders"
                :key="o.space + o.nid"
                :class="['text-[11px] flex items-center gap-2 rounded px-1 -mx-1', searching && matchedNids.has(o.space + o.nid) ? 'bg-sky-50 text-gray-900 font-semibold' : 'text-gray-700']"
              >
                <span :class="['px-1.5 py-0.5 rounded text-[9px] font-bold', o.space === 'boutique' ? 'bg-emerald-50 text-emerald-700' : 'bg-indigo-50 text-indigo-700']">{{ o.space === 'boutique' ? 'B' : 'C' }}</span>
                <span class="truncate flex-1">
                  #{{ o.nid }} · {{ orderClientLabel(o) }}
                  <span v-if="orderAddress(o)" class="text-gray-500"><i class="ri-map-pin-line"></i> {{ orderAddress(o) }}</span>
                  <span class="text-gray-400">{{ orderDateLabel(o) }}</span>
                </span>
                <span class="shrink-0 text-gray-500">{{ statusLabel(o) }}</span>
                <span class="tabular-nums text-gray-500 shrink-0">{{ formatPrice(o.total) }}</span>
              </li>
            </ul>
            <p class="text-[10px] text-gray-400 mt-2">#{{ l.nid }}<template v-if="l.author"> · par {{ l.author }}</template>
              <span class="float-right text-sky-700 font-semibold">Voir / modifier <i class="ri-arrow-right-s-line"></i></span></p>
          </article>
          <p v-if="searching && history.length < histTotal" class="text-center text-[11px] text-gray-400">
            Recherche faite sur les {{ history.length }} livraisons chargées sur {{ histTotal }} : « Charger plus » pour chercher plus loin.
          </p>
          <div v-if="history.length < histTotal" class="text-center">
            <button type="button" class="px-4 py-2 rounded-lg text-sm font-semibold text-sky-700 hover:bg-sky-50 disabled:opacity-50" :disabled="loadingMore" @click="loadHistory(true)">
              <i v-if="loadingMore" class="ri-loader-4-line animate-spin mr-1"></i>
              Charger plus
            </button>
          </div>
        </div>
      </template>
    </main>

    <EtiquetteModal v-if="labelNid" :order-nid="labelNid" @close="labelNid = null" />
    <LivreurFormModal v-if="formOpen" :livreur="livreur" @close="formOpen = false" @saved="formOpen = false; loadAll()" />
  </div>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { getLivreurDetail, getLivraisonList, updateOrderLocalStatus, saveItem } from '../../services/api';
import { foldText, orderMatches, searchTerms } from '../../utils/orderSearch';
import { STATUS_LABELS as COMMANDE_STATUS_LABELS, canApplyStatusTransition } from '../eroso_commande/orderCommandeShared';
import { etiquetteValues, getUserRoles, orderClientLabel, orderDateLabel, ymdToFr } from './livraisonShared';
import LivreurFormModal from './LivreurFormModal.vue';
import EtiquetteModal from './EtiquetteModal.vue';

const route = useRoute();
const router = useRouter();
const roles = getUserRoles();
const isAdmin = roles.includes('administrator');
const canEdit = isAdmin || roles.includes('content_editor');

const BOUTIQUE_STATUS_LABELS = { sortie: 'Sortie', envoi_livreur: 'Envoi livreur', livre_np: 'Livré NP', livre_p: 'Livré P', annuler: 'Annulé' };

const nid = computed(() => Number(route.params.nid));
const livreur = ref(null);
const enCours = ref([]);
const history = ref([]);
const histTotal = ref(0);
const histPage = ref(0);
const tab = ref('en_cours');
const loading = ref(false);
const loadingMore = ref(false);
const error = ref('');
const savingKey = ref('');
const formOpen = ref(false);
const labelNid = ref(null);

const key = (o) => `${o.space}-${o.nid}`;
// Adresse de livraison : étiquette, sinon adresse du client, sinon notes (comme l'étiquette).
const orderAddress = (o) => etiquetteValues(o).adresse || '';

// Recherche : client, produits, montant exact, téléphone, notes (utils/orderSearch.js).
// « Colis en cours » : commandes filtrées. Historique : livraisons chargées
// contenant au moins une commande trouvée (commandes trouvées surlignées).
const search = ref('');
const terms = computed(() => searchTerms(search.value));
const searching = computed(() => terms.value.length > 0);
const filteredEnCours = computed(() => (searching.value ? enCours.value.filter((o) => orderMatches(o, terms.value)) : enCours.value));
const matchedNids = computed(() => {
  const set = new Set();
  if (!searching.value) return set;
  history.value.forEach((l) => (l.orders || []).forEach((o) => {
    if (orderMatches(o, terms.value)) set.add(o.space + o.nid);
  }));
  return set;
});
const filteredHistory = computed(() => {
  if (!searching.value) return history.value;
  const words = terms.value.map(foldText);
  return history.value.filter((l) => (l.orders || []).some((o) => matchedNids.value.has(o.space + o.nid))
    || words.every((w) => foldText(`${l.notes || ''} ${ymdToFr(l.date_livraison)}`).includes(w)));
});

async function loadDetail() {
  const res = await getLivreurDetail(nid.value);
  livreur.value = res.data?.livreur || null;
  enCours.value = Array.isArray(res.data?.en_cours) ? res.data.en_cours : [];
  enCours.value.sort((a, b) => b.livraison_created - a.livraison_created);
}

async function loadHistory(append = false) {
  if (append) loadingMore.value = true;
  const next = append ? histPage.value + 1 : 0;
  try {
    const res = await getLivraisonList({ livreur: nid.value, page: next, limit: 20 });
    const list = Array.isArray(res.data?.rows) ? res.data.rows : [];
    history.value = append ? [...history.value, ...list] : list;
    histTotal.value = res.data?.total ?? history.value.length;
    histPage.value = next;
  } finally {
    loadingMore.value = false;
  }
}

async function loadAll() {
  loading.value = true;
  error.value = '';
  try {
    await Promise.all([loadDetail(), loadHistory(false)]);
  } catch (e) {
    error.value = e?.response?.data?.message || 'Impossible de charger ce livreur.';
  } finally {
    loading.value = false;
  }
}

async function setStatus(o, next) {
  if (savingKey.value) return;
  savingKey.value = key(o);
  try {
    if (o.space === 'boutique') {
      const res = await updateOrderLocalStatus({ nid: o.nid, status: next, token: localStorage.getItem('token') || '' });
      if (!res?.data?.status) throw new Error(res?.data?.message || 'Erreur mise à jour.');
    } else {
      if (!canApplyStatusTransition(o.status, next, isAdmin)) throw new Error('Cette transition n’est pas autorisée.');
      const res = await saveItem({ entity_type: 'node', bundle: 'order_commande', nid: o.nid, field_status_commande: next });
      if (res.data?.status !== true) throw new Error(res.data?.message || 'Échec de la mise à jour.');
    }
    await loadDetail();
  } catch (e) {
    alert(e?.response?.data?.message || e?.message || 'Erreur lors de la mise à jour.');
  } finally {
    savingKey.value = '';
  }
}

function statusLabel(o) {
  const labels = o.space === 'boutique' ? BOUTIQUE_STATUS_LABELS : COMMANDE_STATUS_LABELS;
  return labels[o.status] || o.status || '';
}

function formatPrice(v) {
  return Math.round(Number(v) || 0).toLocaleString('fr-FR');
}

function formatDateTime(ts) {
  if (!ts) return '';
  return new Date(Number(ts) * 1000).toLocaleString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

watch(nid, (v) => { if (v) loadAll(); });
onMounted(loadAll);
</script>
