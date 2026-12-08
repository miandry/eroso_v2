<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav :class="['fixed top-0 left-0 right-0 lg:left-64 bg-white shadow-sm z-40 border-b', isBoutique ? 'border-sky-100' : 'border-orange-100']">
      <div class="flex items-center justify-between px-4 py-3">
        <div class="flex items-center space-x-3 min-w-0">
          <button type="button" class="p-1 -ml-1 text-gray-600 cursor-pointer lg:hidden" @click="uiStore.toggleSidebar">
            <i class="ri-menu-2-line ri-lg"></i>
          </button>
          <div class="min-w-0">
            <h1 class="text-lg font-semibold text-gray-900 truncate">Livraison · {{ typeDef.label }}</h1>
            <p :class="['text-[10px] font-medium', accentText]">{{ typeDef.subtitle }}</p>
          </div>
        </div>
        <div class="flex items-center gap-2">
          <span :class="['hidden sm:inline-flex items-center px-2.5 py-1 rounded-full text-xs font-bold', accentPill]">
            {{ orders.length }} / {{ totalOrders }}
          </span>
          <button
            type="button"
            :class="['w-8 h-8 flex items-center justify-center rounded-lg', accentText, isBoutique ? 'bg-sky-50' : 'bg-orange-50']"
            :disabled="loading"
            @click="fetchOrders(false)"
          >
            <i class="ri-refresh-line" :class="loading ? 'animate-spin' : ''"></i>
          </button>
        </div>
      </div>
      <div class="flex gap-2 px-4 pb-3 overflow-x-auto">
        <button
          v-for="s in typeDef.stages"
          :key="s.id"
          type="button"
          :class="[
            'shrink-0 px-3 py-1.5 rounded-full text-xs font-bold transition-colors',
            s.id === stage.id
              ? (isBoutique ? 'bg-sky-600 text-white' : 'bg-orange-600 text-white')
              : 'bg-gray-100 text-gray-600 hover:bg-gray-200',
          ]"
          @click="selectStage(s.id)"
        >
          {{ s.label }}
        </button>
      </div>
    </nav>

    <main class="pt-28 pb-24 px-4 lg:ml-64 max-w-3xl">
      <div class="mb-4 bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
        <div class="relative">
          <i class="ri-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
          <input
            v-model="searchQuery"
            type="text"
            placeholder="Titre, notes, client, produit… (2 car. min.)"
            :class="['w-full pl-10 pr-4 py-2.5 text-sm border border-gray-200 rounded-xl focus:outline-none focus:ring-2', isBoutique ? 'focus:ring-sky-500' : 'focus:ring-orange-500']"
          >
        </div>
        <p class="text-[11px] text-gray-500 mt-2">{{ stage.hint }}</p>
      </div>

      <div v-if="listError" class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
        Impossible de charger la liste.
      </div>

      <div v-if="loading && orders.length === 0" class="flex flex-col items-center justify-center py-20 space-y-4">
        <div :class="['w-12 h-12 border-4 border-t-transparent rounded-full animate-spin', isBoutique ? 'border-sky-600' : 'border-orange-600']"></div>
        <p class="text-sm text-gray-500 font-medium">Chargement…</p>
      </div>

      <div v-else-if="orders.length === 0" class="bg-white rounded-2xl border border-gray-100 p-10 text-center">
        <i class="ri-truck-line text-5xl text-gray-300 mb-3"></i>
        <p class="text-sm font-medium text-gray-700">Aucune commande « {{ stage.label }} »</p>
      </div>

      <div v-else class="space-y-3">
        <article
          v-for="order in orders"
          :key="order.nid"
          :class="['bg-white rounded-2xl border shadow-sm overflow-hidden', isBoutique ? 'border-sky-100' : 'border-orange-100']"
        >
          <div
            :class="['p-4 cursor-pointer', isBoutique ? 'bg-sky-50/50' : 'bg-orange-50/40']"
            role="button"
            tabindex="0"
            @click="openOrder(order)"
            @keydown.enter.prevent="openOrder(order)"
          >
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-2 mb-1">
                  <span class="text-sm font-bold text-gray-900 truncate">{{ order.title }}</span>
                  <span :class="['px-2 py-0.5 rounded-full text-[10px] font-bold uppercase', accentPill]">{{ stage.label }}</span>
                </div>
                <p v-if="order.client" class="text-xs text-gray-600 flex items-center gap-1">
                  <i class="ri-user-line text-gray-400"></i>
                  {{ order.client }}
                </p>
                <p v-if="order.notes" class="text-xs text-gray-500 mt-1 line-clamp-2">
                  <i :class="['ri-map-pin-line', isBoutique ? 'text-sky-500' : 'text-orange-500']"></i>
                  {{ order.notes }}
                </p>
                <p class="text-[10px] text-gray-400 mt-1">
                  {{ order.date }} · <span class="font-mono text-gray-500">#{{ order.nid }}</span>
                </p>
                <ul v-if="order.lines.length" class="mt-2 space-y-1">
                  <li
                    v-for="(line, idx) in order.lines.slice(0, 4)"
                    :key="idx"
                    class="text-[11px] text-gray-700 flex items-center gap-2"
                  >
                    <span class="truncate flex-1">{{ line.title }}</span>
                    <span v-if="line.qty != null && line.qty !== ''" class="tabular-nums text-gray-500 shrink-0">×{{ line.qty }}</span>
                  </li>
                  <li v-if="order.lines.length > 4" class="text-[10px] text-gray-400">
                    + {{ order.lines.length - 4 }} autre(s) ligne(s)
                  </li>
                </ul>
              </div>
              <div class="text-right shrink-0">
                <p :class="['text-lg font-black', accentText]">{{ order.totalLabel }} Ar</p>
                <p class="text-[10px] text-gray-500">{{ order.lines.length }} ligne(s)</p>
              </div>
            </div>
          </div>

          <div v-if="canChangeStatus && actionsFor(order).length" class="px-4 py-3 border-t border-gray-100 flex flex-wrap gap-2 bg-white">
            <button
              v-for="a in actionsFor(order)"
              :key="a.status"
              type="button"
              :class="['px-3 py-2.5 rounded-xl text-xs font-bold disabled:opacity-50', a.primary ? 'flex-1 min-w-[7rem]' : '', a.cls]"
              :disabled="savingNid === order.nid"
              @click.stop="markStatus(order, a)"
            >
              <i v-if="savingNid === order.nid && a.primary" class="ri-loader-4-line animate-spin mr-1"></i>
              {{ a.label }}
            </button>
          </div>
        </article>
      </div>

      <div ref="scrollSentinel" class="h-1"></div>
      <div v-if="loadingMore" class="flex justify-center py-4">
        <div :class="['w-6 h-6 border-2 border-t-transparent rounded-full animate-spin', isBoutique ? 'border-sky-600' : 'border-orange-600']"></div>
      </div>
      <p v-if="!hasMore && orders.length > 0" class="text-center text-[10px] font-bold text-gray-400 uppercase tracking-widest py-4">
        Fin de la liste
      </p>
    </main>

    <!-- Détail vente boutique -->
    <div
      v-if="selectedOrder"
      class="fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center p-0 sm:p-4"
      @click.self="selectedOrder = null"
    >
      <div class="bg-white rounded-t-2xl sm:rounded-2xl max-w-lg w-full max-h-[90vh] overflow-y-auto">
        <div class="sticky top-0 bg-white border-b px-4 py-3 flex items-center justify-between">
          <h2 class="text-base font-bold text-gray-900">{{ selectedOrder.title }}</h2>
          <button type="button" class="text-gray-400" @click="selectedOrder = null">
            <i class="ri-close-line text-2xl"></i>
          </button>
        </div>
        <div class="p-4 space-y-4">
          <div class="grid grid-cols-2 gap-3 text-sm">
            <div>
              <span class="text-[10px] font-bold text-gray-400 uppercase">Date</span>
              <p>{{ selectedOrder.date }}</p>
            </div>
            <div>
              <span class="text-[10px] font-bold text-gray-400 uppercase">Total</span>
              <p class="font-black text-sky-700">{{ selectedOrder.totalLabel }} Ar</p>
            </div>
          </div>
          <div v-if="selectedOrder.notes">
            <span class="text-[10px] font-bold text-gray-400 uppercase">Notes / adresse</span>
            <p class="text-sm text-gray-700 mt-1 bg-gray-50 rounded-lg p-3 whitespace-pre-wrap">{{ selectedOrder.notes }}</p>
          </div>
          <div v-if="getOrderCarts(selectedOrder.raw).length">
            <span class="text-[10px] font-bold text-gray-400 uppercase block mb-2">Articles</span>
            <div class="space-y-2">
              <div
                v-for="cart in getOrderCarts(selectedOrder.raw)"
                :key="cart.nid || cart"
                class="flex gap-3 bg-gray-50 rounded-xl p-3"
              >
                <div class="w-12 h-12 rounded-lg overflow-hidden bg-white border shrink-0">
                  <img
                    v-if="getCartImage(cart)"
                    :src="getCartImage(cart)"
                    class="w-full h-full object-cover"
                    alt=""
                    @error="onCartImageError(cart)"
                  >
                </div>
                <div class="flex-1 min-w-0">
                  <p class="text-sm font-semibold truncate">{{ cart.title || 'Article' }}</p>
                  <p class="text-xs text-gray-500">Qté {{ cart.field_quantite || '?' }}</p>
                </div>
                <p v-if="cart.field_total" class="text-sm font-bold text-sky-700 shrink-0">
                  {{ formatOrderLocalPrice(cart.field_total) }}
                </p>
              </div>
            </div>
          </div>
          <div class="flex flex-col gap-2 pt-2">
            <template v-if="canChangeStatus">
              <button
                v-for="a in actionsFor(selectedOrder)"
                :key="a.status"
                type="button"
                :class="['w-full py-3 rounded-xl font-bold disabled:opacity-50', a.cls]"
                :disabled="savingNid === selectedOrder.nid"
                @click="markStatus(selectedOrder, a)"
              >
                {{ a.label }}
              </button>
            </template>
            <button
              type="button"
              class="w-full py-3 rounded-xl font-semibold bg-gray-100 text-gray-800 hover:bg-gray-200"
              @click="selectedOrder = null"
            >
              Fermer
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted, nextTick, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useUIStore } from '../../stores/useUIStore';
import {
  getOrderLocalList,
  getOrderCommandeList,
  updateOrderLocalStatus,
  cancelOrderLocal,
  saveItem,
} from '../../services/api';
import {
  rawOrderNotes,
  getOrderCarts,
  formatOrderLocalPrice,
  formatOrderLocalDate,
  useOrderLocalCartImages,
} from '../orderLocalShared';
import {
  normalizeOrderRow,
  formatOrderCommandeDate,
  formatOrderCommandePrice,
  canApplyStatusTransition,
} from '../eroso_commande/orderCommandeShared';
import { LIVRAISON_TYPES, getStage, getUserRoles, statusFilterParams } from './livraisonShared';

const PAGE_SIZE = 15;

const route = useRoute();
const router = useRouter();
const uiStore = useUIStore();
const { getCartImage, onCartImageError, resolveCartImagesFor } = useOrderLocalCartImages();

const type = computed(() => (route.params.type === 'commande' ? 'commande' : 'boutique'));
const typeDef = computed(() => LIVRAISON_TYPES[type.value]);
const stage = computed(() => getStage(type.value, route.query.etape));
const isBoutique = computed(() => type.value === 'boutique');
const accentText = computed(() => (isBoutique.value ? 'text-sky-700' : 'text-orange-700'));
const accentPill = computed(() => (isBoutique.value ? 'bg-sky-100 text-sky-800' : 'bg-orange-100 text-orange-900'));

const roles = getUserRoles();
const isAdmin = roles.includes('administrator');
const canChangeStatus = isAdmin || roles.includes('content_editor');

const orders = ref([]);
const totalOrders = ref(0);
const searchQuery = ref('');
const loading = ref(false);
const loadingMore = ref(false);
const listError = ref(false);
const currentPage = ref(0);
const hasMore = ref(true);
const savingNid = ref(null);
const selectedOrder = ref(null);
const scrollSentinel = ref(null);
let observer = null;
let searchTimer = null;
let requestSeq = 0;

const BTN = {
  green: 'bg-green-600 text-white hover:bg-green-700',
  amber: 'bg-amber-500 text-white hover:bg-amber-600',
  sky: 'bg-sky-600 text-white hover:bg-sky-700',
  orange: 'bg-orange-600 text-white hover:bg-orange-700',
  soft: 'bg-blue-50 text-blue-700 hover:bg-blue-100',
  red: 'bg-red-50 text-red-700 hover:bg-red-100',
};

/** Boutons disponibles selon le type et l'étape. */
function actionsFor(order) {
  const st = order.status;
  if (order.kind === 'boutique') {
    if (st === 'sortie') {
      return [
        { status: 'envoi_livreur', label: 'Envoyer au livreur', cls: BTN.sky, primary: true },
        { status: 'annuler', label: 'Annuler', cls: BTN.red },
      ];
    }
    if (st === 'envoi_livreur') {
      return [
        { status: 'livre_p', label: 'Livré P', cls: BTN.green, primary: true },
        { status: 'livre_np', label: 'Livré NP', cls: BTN.amber, primary: true },
        { status: 'sortie', label: 'Retour sortie', cls: BTN.soft },
        { status: 'annuler', label: 'Annuler', cls: BTN.red },
      ];
    }
    if (st === 'livre_np') {
      return [{ status: 'livre_p', label: 'Paiement reçu (Livré P)', cls: BTN.green, primary: true }];
    }
    return [];
  }
  if (st === 'recue_a_mada') {
    return [
      { status: 'en_livraison', label: 'Mettre en livraison', cls: BTN.orange, primary: true },
      { status: 'detail', label: 'Détail', cls: 'bg-indigo-50 text-indigo-700 hover:bg-indigo-100' },
    ];
  }
  if (st === 'en_livraison') {
    const list = [];
    if (isAdmin) list.push({ status: 'payer_recue', label: 'Payé reçu', cls: 'bg-emerald-600 text-white hover:bg-emerald-700', primary: true });
    list.push({ status: 'recue_a_mada', label: 'Retour reçue à Mada', cls: BTN.soft });
    list.push({ status: 'detail', label: 'Détail', cls: 'bg-indigo-50 text-indigo-700 hover:bg-indigo-100' });
    list.push({ status: 'annuler', label: 'Annuler', cls: BTN.red });
    return list;
  }
  return [];
}

function normalizeBoutique(row) {
  const carts = getOrderCarts(row);
  return {
    kind: 'boutique',
    nid: row.nid,
    title: row.title || `Vente #${row.nid}`,
    status: stage.value.status,
    client: row.uid?.name || '',
    notes: rawOrderNotes(row),
    date: formatOrderLocalDate(row.field_date || row.created),
    totalLabel: formatOrderLocalPrice(row.field_total),
    lines: carts.map((c) => ({ title: c?.title || 'Article', qty: c?.field_quantite })),
    raw: row,
  };
}

function normalizeCommande(row) {
  const o = normalizeOrderRow(row);
  return {
    kind: 'commande',
    nid: o.nid,
    title: o.title,
    status: o.status || stage.value.status,
    client: o.clientLabel || '',
    notes: o.infoPreview,
    date: formatOrderCommandeDate(o.created),
    totalLabel: formatOrderCommandePrice(o.total),
    lines: (o.cartLines || []).map((l) => ({ title: l.productTitle || l.title, qty: l.qty })),
    raw: row,
  };
}

function buildListParams() {
  let params = `offset=${PAGE_SIZE}&pager=${currentPage.value}&sort[val]=created&sort[op]=DESC`;
  params += statusFilterParams(typeDef.value, stage.value.status);
  const q = searchQuery.value.trim();
  if (q.length >= 2) params += `&search=${encodeURIComponent(q)}`;
  return params;
}

async function fetchOrders(append = false) {
  const seq = ++requestSeq;
  if (!append) {
    loading.value = true;
    currentPage.value = 0;
    hasMore.value = true;
    listError.value = false;
  } else {
    loadingMore.value = true;
  }
  try {
    const fn = isBoutique.value ? getOrderLocalList : getOrderCommandeList;
    const response = await fn(buildListParams());
    if (seq !== requestSeq) return;
    let raw = response.data?.rows;
    if (raw == null) raw = response.data;
    const list = Array.isArray(raw) ? raw : raw && typeof raw === 'object' ? Object.values(raw) : [];
    const rows = list
      .map((r) => (isBoutique.value ? normalizeBoutique(r) : normalizeCommande(r)))
      .filter((r) => r.nid != null);

    totalOrders.value = response.data?.total ?? rows.length;
    orders.value = append ? [...orders.value, ...rows] : rows;
    hasMore.value = orders.value.length < totalOrders.value && !(append && rows.length === 0);
  } catch (e) {
    if (seq !== requestSeq) return;
    console.error('livraison list:', e);
    listError.value = true;
    if (!append) orders.value = [];
  } finally {
    if (seq === requestSeq) {
      loading.value = false;
      loadingMore.value = false;
    }
  }
}

function loadMore() {
  if (loadingMore.value || !hasMore.value || loading.value) return;
  currentPage.value += 1;
  fetchOrders(true);
}

function selectStage(id) {
  router.replace({ path: route.path, query: { ...route.query, etape: id } });
}

function openOrder(order) {
  if (order.kind === 'commande') {
    router.push(`/livraison/commande/${order.nid}`);
    return;
  }
  selectedOrder.value = order;
  resolveCartImagesFor(order.raw);
}

function removeOrder(nid) {
  orders.value = orders.value.filter((o) => String(o.nid) !== String(nid));
  totalOrders.value = Math.max(0, totalOrders.value - 1);
  if (selectedOrder.value && String(selectedOrder.value.nid) === String(nid)) selectedOrder.value = null;
}

async function markStatus(order, action) {
  if (!order || savingNid.value) return;
  if (action.status === 'detail') {
    openOrder(order);
    return;
  }
  const nid = order.nid;
  const next = action.status;

  if (next === 'annuler') {
    const msg = order.kind === 'boutique'
      ? "Confirmer l'annulation ? Le stock sera remis à disposition."
      : 'Passer cette commande au statut « Annuler » ?';
    if (!window.confirm(msg)) return;
  }

  savingNid.value = nid;
  try {
    if (order.kind === 'boutique') {
      const token = localStorage.getItem('token') || '';
      const res = next === 'annuler'
        ? await cancelOrderLocal({ nid, token })
        : await updateOrderLocalStatus({ nid, status: next, token });
      if (!res?.data?.status) throw new Error(res?.data?.message || 'Erreur mise à jour.');
    } else {
      if (!canApplyStatusTransition(order.status, next, isAdmin)) {
        throw new Error(next === 'payer_recue'
          ? 'Seuls les administrateurs peuvent confirmer le paiement reçu.'
          : 'Cette transition n’est pas autorisée.');
      }
      const res = await saveItem({ entity_type: 'node', bundle: 'order_commande', nid, field_status_commande: next });
      if (res.data?.status !== true) throw new Error(res.data?.message || 'Échec de la mise à jour.');
    }
    removeOrder(nid);
  } catch (e) {
    alert(e?.response?.data?.message || e?.message || 'Erreur lors de la mise à jour.');
  } finally {
    savingNid.value = null;
  }
}

function setupObserver() {
  if (observer) observer.disconnect();
  observer = new IntersectionObserver(
    (entries) => { if (entries[0]?.isIntersecting) loadMore(); },
    { rootMargin: '200px' },
  );
  nextTick(() => { if (scrollSentinel.value) observer.observe(scrollSentinel.value); });
}

onMounted(async () => {
  await fetchOrders(false);
  setupObserver();
});

onUnmounted(() => {
  if (observer) observer.disconnect();
  if (searchTimer) clearTimeout(searchTimer);
});

watch(() => [route.params.type, route.query.etape], () => {
  if (!route.path.startsWith('/livraison/')) return;
  selectedOrder.value = null;
  fetchOrders(false);
});

watch(searchQuery, () => {
  if (searchTimer) clearTimeout(searchTimer);
  searchTimer = setTimeout(() => fetchOrders(false), 400);
});
</script>
