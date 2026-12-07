<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 w-full bg-white shadow-sm z-50 lg:pl-64">
      <div class="flex items-center justify-between gap-2 px-4 py-3">
        <div class="flex items-center gap-2 min-w-0">
          <button type="button" @click="goBack" class="p-1 -ml-1 text-gray-600 cursor-pointer" title="Retour">
            <i class="ri-arrow-left-line ri-lg"></i>
          </button>
          <h1 class="text-lg font-semibold text-gray-900 truncate leading-tight">
            Commandes <span class="text-gray-400">({{ total }})</span>
          </h1>
        </div>
        <button
          type="button"
          @click="fetchRows(false)"
          :disabled="loading"
          class="p-2 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-50 shrink-0"
          title="Actualiser"
        >
          <i :class="['ri-refresh-line text-lg', loading ? 'animate-spin' : '']"></i>
        </button>
      </div>
    </nav>

    <main class="pt-20 pb-24 px-4 lg:ml-64 max-w-3xl">
      <div class="relative mb-3">
        <i class="ri-user-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
        <input
          v-model="searchQuery"
          type="search"
          placeholder="Rechercher un client (boutique et sur commande)…"
          class="w-full pl-9 pr-9 py-2.5 border border-gray-200 rounded-xl text-base sm:text-sm text-gray-800 bg-white focus:outline-none focus:ring-2 focus:ring-amber-200"
          @keyup.enter="searchNow"
        />
        <button
          v-if="searchQuery"
          type="button"
          @click="clearSearch"
          class="absolute right-2 top-1/2 -translate-y-1/2 p-1 text-gray-400 hover:text-gray-600"
          title="Effacer"
        >
          <i class="ri-close-line"></i>
        </button>
      </div>

      <div class="inline-flex rounded-xl bg-gray-100 p-1 mb-3">
        <button
          v-for="t in tabs"
          :key="t.id"
          type="button"
          @click="setTab(t.id)"
          :class="[
            'px-3 py-1.5 rounded-lg text-sm font-semibold transition-colors',
            tab === t.id ? 'bg-white shadow-sm ' + t.activeText : 'text-gray-500 hover:text-gray-700',
          ]"
        >
          {{ t.label }}
          <span class="text-xs font-normal text-gray-400">{{ counts[t.id] ?? '' }}</span>
        </button>
      </div>

      <p v-if="activeClient" class="text-xs text-amber-700 mb-3">
        <i class="ri-filter-3-line"></i>
        Client « {{ activeClient }} » · boutique : notes · sur commande : client ou notes
      </p>

      <div class="space-y-3">
        <div v-if="error" class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-3 text-sm">{{ error }}</div>

        <div v-if="loading" class="py-12 text-center text-gray-400">
          <i class="ri-loader-4-line animate-spin text-3xl"></i>
        </div>

        <p v-else-if="!rows.length && !error" class="py-12 text-center text-sm text-gray-400">
          {{ activeClient ? 'Aucune commande pour ce client.' : 'Aucune commande.' }}
        </p>

        <article
          v-for="row in rows"
          :key="row.space + '-' + row.nid"
          class="bg-white border border-gray-100 rounded-2xl shadow-sm p-4 cursor-pointer hover:border-amber-200"
          @click="openRow(row)"
        >
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0 flex-1">
              <span
                :class="[
                  'inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wide',
                  row.space === 'boutique' ? 'bg-emerald-50 text-emerald-700' : 'bg-indigo-50 text-indigo-700',
                ]"
              >
                {{ row.space === 'boutique' ? 'Boutique' : 'Sur commande' }}
              </span>
              <p class="text-sm font-bold text-gray-900 leading-snug break-words mt-1">
                {{ row.title || (row.space === 'boutique' ? `Vente #${row.nid}` : `Commande #${row.nid}`) }}
              </p>
            </div>
            <span class="shrink-0 text-[10px] text-gray-400 pt-0.5">#{{ row.nid }}</span>
          </div>
          <div class="flex items-center justify-between gap-2 mt-1">
            <p class="text-lg font-black text-amber-700">{{ formatPrice(row.total) }} Ar</p>
            <span :class="['text-xs font-semibold px-2 py-0.5 rounded-lg', statusClass(row)]">{{ statusLabel(row) }}</span>
          </div>
          <p v-if="row.client_name" class="text-xs text-gray-600 flex items-center gap-1 mt-1">
            <i class="ri-user-line text-gray-400"></i><span class="break-words">{{ row.client_name }}</span>
          </p>
          <p v-if="row.notes" class="text-xs text-gray-500 mt-0.5 line-clamp-3 break-words whitespace-pre-line">{{ row.notes }}</p>
          <p class="text-[11px] text-gray-400 mt-1">{{ formatDateTime(row.created) }}</p>
        </article>

        <div v-if="hasMore && !loading" class="text-center">
          <button
            type="button"
            class="px-4 py-2 rounded-lg text-sm font-semibold text-amber-700 hover:bg-amber-50 disabled:opacity-50"
            :disabled="loadingMore"
            @click="fetchRows(true)"
          >
            <i v-if="loadingMore" class="ri-loader-4-line animate-spin mr-1"></i>
            Charger plus
          </button>
        </div>
      </div>
    </main>
  </div>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { getFinanceOrders } from '../../services/api';
import { STATUS_LABELS as COMMANDE_STATUS_LABELS } from '../eroso_commande/orderCommandeShared';

// Route : /dashboard/commandes?client=texte&space=total|boutique|commande
const route = useRoute();
const router = useRouter();

const PAGE_SIZE = 30;
const tabs = [
  { id: 'total', label: 'Tout', activeText: 'text-amber-700' },
  { id: 'boutique', label: 'Boutique', activeText: 'text-emerald-700' },
  { id: 'commande', label: 'Sur commande', activeText: 'text-indigo-700' },
];
const BOUTIQUE_STATUS_LABELS = {
  sortie: 'Sortie',
  envoi_livreur: 'Envoi livreur',
  livre_np: 'Livré non payé',
  livre_p: 'Livré payé',
  annuler: 'Annulé',
};
const PAID = { boutique: ['livre_p'], commande: ['payer_recue'] };
const PENDING = { boutique: ['sortie'], commande: ['en_livraison'] };

const initialTab = typeof route.query.space === 'string' && tabs.some((t) => t.id === route.query.space) ? route.query.space : 'total';
const tab = ref(initialTab);
const searchQuery = ref(typeof route.query.client === 'string' ? route.query.client : '');
const activeClient = ref('');
const rows = ref([]);
const total = ref(0);
const counts = ref({});
const page = ref(0);
const loading = ref(false);
const loadingMore = ref(false);
const error = ref('');
let searchTimer = null;
let requestId = 0;

const hasMore = computed(() => rows.value.length < total.value);

function clientParam() {
  const q = searchQuery.value.trim();
  return q.length >= 2 ? q : '';
}

function syncUrl() {
  const query = {};
  const client = clientParam();
  if (client) query.client = client;
  if (tab.value !== 'total') query.space = tab.value;
  router.replace({ path: route.path, query });
}

async function fetchRows(append = false) {
  const id = ++requestId;
  if (append) {
    loadingMore.value = true;
  } else {
    loading.value = true;
    syncUrl();
  }
  error.value = '';
  const nextPage = append ? page.value + 1 : 0;
  try {
    const params = { space: tab.value, page: nextPage, limit: PAGE_SIZE };
    const client = clientParam();
    if (client) params.client = client;
    const res = await getFinanceOrders(params);
    if (id !== requestId) return;
    const list = Array.isArray(res.data?.rows) ? res.data.rows : [];
    rows.value = append ? [...rows.value, ...list] : list;
    total.value = res.data?.total ?? rows.value.length;
    counts.value = res.data?.counts || {};
    activeClient.value = res.data?.client || '';
    page.value = nextPage;
    if (append && !list.length) total.value = rows.value.length;
  } catch (e) {
    if (id !== requestId) return;
    error.value = e?.response?.data?.message || 'Impossible de charger les commandes.';
    if (!append) rows.value = [];
  } finally {
    if (id === requestId) {
      loading.value = false;
      loadingMore.value = false;
    }
  }
}

function setTab(id) {
  if (tab.value === id) return;
  tab.value = id;
  fetchRows(false);
}

function searchNow() {
  if (searchTimer) clearTimeout(searchTimer);
  fetchRows(false);
}

function clearSearch() {
  searchQuery.value = '';
  searchNow();
}

function openRow(row) {
  router.push(`/dashboard/commande/${row.space}/${row.nid}`);
}

function goBack() {
  if (window.history.length > 1) router.back();
  else router.push('/dashboard');
}

function statusLabel(row) {
  const labels = row.space === 'boutique' ? BOUTIQUE_STATUS_LABELS : COMMANDE_STATUS_LABELS;
  return labels[row.status] || row.status || 'Sans statut';
}

function statusClass(row) {
  if (row.status === 'annuler') return 'bg-red-50 text-red-600';
  if (PAID[row.space]?.includes(row.status)) return 'bg-emerald-50 text-emerald-700';
  if (PENDING[row.space]?.includes(row.status)) return 'bg-orange-50 text-orange-700';
  return 'bg-gray-100 text-gray-600';
}

function formatPrice(value) {
  return Math.round(Number(value) || 0).toLocaleString('fr-FR');
}

function formatDateTime(ts) {
  if (!ts) return '';
  return new Date(Number(ts) * 1000).toLocaleString('fr-FR', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

watch(searchQuery, (q, prev) => {
  if (searchTimer) clearTimeout(searchTimer);
  const now = q.trim();
  const before = (prev || '').trim();
  // Recharger seulement si le filtre effectif change (≥ 2 car. ou effacé).
  if (now.length < 2 && before.length < 2) return;
  searchTimer = setTimeout(() => fetchRows(false), 400);
});

onMounted(() => fetchRows(false));
onUnmounted(() => {
  if (searchTimer) clearTimeout(searchTimer);
});
</script>
