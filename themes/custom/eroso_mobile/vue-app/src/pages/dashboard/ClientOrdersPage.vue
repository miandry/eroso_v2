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

    <main class="pt-20 pb-32 px-4 lg:ml-64 max-w-3xl">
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

      <!-- Filtrer par produits -->
      <div class="relative mb-3">
        <i class="ri-price-tag-3-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
        <input
          v-model="productQuery"
          type="search"
          placeholder="Filtrer par produits (boutique et sur commande)…"
          class="w-full pl-9 pr-9 py-2.5 border border-gray-200 rounded-xl text-base sm:text-sm text-gray-800 bg-white focus:outline-none focus:ring-2 focus:ring-amber-200"
          @focus="showProductSuggestions = productSuggestions.length > 0"
          @blur="hideProductSuggestionsSoon"
          @keydown.esc="showProductSuggestions = false"
        />
        <i v-if="productSearching" class="ri-loader-4-line animate-spin absolute right-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
        <div
          v-if="showProductSuggestions && productQuery.trim().length >= 2"
          class="absolute left-0 right-0 top-full mt-1 z-30 bg-white border border-gray-200 rounded-xl shadow-lg max-h-72 overflow-y-auto"
        >
          <p v-if="!productSearching && !productSuggestions.length" class="px-3 py-2 text-sm text-gray-400">Aucun produit.</p>
          <button
            v-for="p in productSuggestions"
            :key="`${p.bundle}-${p.nid}`"
            type="button"
            class="w-full text-left px-3 py-2 text-sm hover:bg-amber-50 flex items-center gap-2 disabled:opacity-50"
            :disabled="isProductSelected(p)"
            @mousedown.prevent="addProduct(p)"
          >
            <span class="flex-1 min-w-0 truncate text-gray-800">{{ p.title || `#${p.nid}` }}</span>
            <span :class="['shrink-0 px-1.5 py-0.5 rounded-full text-[10px] font-bold uppercase', productBadgeClass(p.bundle)]">
              {{ productBadgeLabel(p.bundle) }}
            </span>
            <i v-if="isProductSelected(p)" class="ri-check-line text-amber-600"></i>
          </button>
        </div>
      </div>

      <div v-if="selectedProducts.length" class="flex flex-wrap items-center gap-2 mb-3">
        <span
          v-for="p in selectedProducts"
          :key="p.nid"
          class="inline-flex items-center gap-1.5 max-w-full pl-2.5 pr-1 py-1 rounded-full bg-white border border-amber-200 text-xs text-gray-800"
        >
          <span class="truncate max-w-[14rem]">{{ p.title || `#${p.nid}` }}</span>
          <span v-if="p.bundle" :class="['px-1.5 py-0.5 rounded-full text-[9px] font-bold uppercase', productBadgeClass(p.bundle)]">
            {{ productBadgeLabel(p.bundle) }}
          </span>
          <button type="button" class="p-0.5 text-gray-400 hover:text-red-600" title="Retirer" @click="removeProduct(p.nid)">
            <i class="ri-close-line"></i>
          </button>
        </span>
        <button type="button" class="text-xs font-semibold text-amber-700 hover:underline" @click="clearProducts">Effacer</button>
      </div>

      <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
        <div class="inline-flex rounded-xl bg-gray-100 p-1">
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
        <div class="flex items-center gap-3">
          <button
            v-if="selectedCount"
            type="button"
            :class="[
              'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-sm font-semibold border transition-colors',
              showSelectedOnly
                ? 'bg-amber-600 border-amber-600 text-white hover:bg-amber-700'
                : 'bg-white border-amber-300 text-amber-700 hover:bg-amber-50',
            ]"
            :aria-pressed="showSelectedOnly"
            :title="showSelectedOnly ? 'Afficher toutes les commandes' : 'Afficher toutes les commandes sélectionnées'"
            @click="showSelectedOnly = !showSelectedOnly"
          >
            <i :class="showSelectedOnly ? 'ri-list-check' : 'ri-checkbox-multiple-line'"></i>
            {{ showSelectedOnly ? 'Retour à la liste' : `Afficher la sélection (${selectedCount})` }}
          </button>
          <label v-if="displayedRows.length" class="flex items-center gap-2 text-sm text-gray-600 cursor-pointer select-none">
            <input
              type="checkbox"
              class="w-4 h-4 accent-amber-600"
              :checked="allVisibleSelected"
              @change="toggleAllVisible"
            />
            Tout sélectionner
          </label>
        </div>
      </div>

      <p v-if="activeClient" class="text-xs text-amber-700 mb-3">
        <i class="ri-filter-3-line"></i>
        Client « {{ activeClient }} » · boutique : notes · sur commande : client ou notes
      </p>

      <div v-if="notice" class="bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-xl p-3 text-sm mb-3 flex items-start gap-2">
        <i class="ri-checkbox-circle-line text-lg leading-5"></i>
        <span class="flex-1">{{ notice }}</span>
        <button type="button" class="text-emerald-600" @click="notice = ''"><i class="ri-close-line"></i></button>
      </div>

      <div class="space-y-3">
        <div v-if="error" class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-3 text-sm whitespace-pre-line">{{ error }}</div>

        <div v-if="loading" class="py-12 text-center text-gray-400">
          <i class="ri-loader-4-line animate-spin text-3xl"></i>
        </div>

        <p v-else-if="!displayedRows.length && !error" class="py-12 text-center text-sm text-gray-400">
          {{ activeClient || selectedProducts.length ? 'Aucune commande pour ces filtres.' : 'Aucune commande.' }}
        </p>

        <div v-if="showSelectedOnly" class="bg-amber-50 border border-amber-200 text-amber-800 rounded-xl px-3 py-2 text-sm flex items-center gap-2">
          <i class="ri-filter-3-line"></i>
          <span class="flex-1">Affichage des {{ selectedCount }} commande(s) sélectionnée(s)</span>
          <button type="button" class="text-xs font-semibold hover:underline" @click="showSelectedOnly = false">Retour à la liste</button>
        </div>

        <article
          v-for="row in displayedRows"
          :key="keyOf(row)"
          :class="[
            'bg-white border rounded-2xl shadow-sm p-4 cursor-pointer flex gap-3',
            isSelected(row) ? 'border-amber-400 ring-2 ring-amber-100' : 'border-gray-100 hover:border-amber-200',
          ]"
          @click="openRow(row)"
        >
          <label class="pt-0.5 -m-2 p-2 shrink-0 cursor-pointer" @click.stop>
            <input
              type="checkbox"
              class="w-5 h-5 accent-amber-600"
              :checked="isSelected(row)"
              @change="toggleRow(row)"
            />
          </label>
          <div class="min-w-0 flex-1">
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
              <span :class="['text-xs font-semibold px-2 py-0.5 rounded-lg', statusClass(row)]" :title="statusTitle(row)">{{ statusLabel(row) }}</span>
            </div>
            <p v-if="row.client_name" class="text-xs text-gray-600 flex items-center gap-1 mt-1">
              <i class="ri-user-line text-gray-400"></i><span class="break-words">{{ row.client_name }}</span>
            </p>
            <p v-if="row.notes" class="text-xs text-gray-500 mt-0.5 line-clamp-3 break-words whitespace-pre-line">{{ row.notes }}</p>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 mt-1 text-[11px] text-gray-400">
              <span>{{ formatDateTime(row.created) }}</span>
              <span v-if="row.date_paiement" class="text-emerald-700 font-semibold">
                <i class="ri-wallet-3-line"></i> Payé le {{ formatYmd(row.date_paiement) }}
              </span>
            </div>
          </div>
        </article>

        <div v-if="hasMore && !loading && !showSelectedOnly" class="text-center">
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

    <!-- Barre de sélection -->
    <div v-if="selectedCount" class="fixed bottom-4 left-0 right-0 z-40 px-4 lg:pl-72 pointer-events-none">
      <div class="max-w-3xl mx-auto lg:mx-0 bg-gray-900 text-white rounded-2xl shadow-lg px-4 py-3 flex items-center gap-3 pointer-events-auto">
        <i class="ri-shopping-basket-2-line text-xl text-amber-400"></i>
        <div class="flex-1 min-w-0 text-sm">
          <span class="font-bold">{{ selectedCount }}</span> sélectionnée(s)
          <span class="text-gray-400 text-xs block sm:inline sm:ml-1">
            {{ selectedBoutique.length }} boutique · {{ selectedCommande.length }} sur commande
          </span>
        </div>
        <button
          type="button"
          :class="['px-3 py-2 rounded-lg text-sm hover:bg-gray-800', showSelectedOnly ? 'text-amber-400 font-semibold' : 'text-gray-300']"
          :title="showSelectedOnly ? 'Afficher toutes les commandes' : 'Afficher seulement la sélection'"
          @click="showSelectedOnly = !showSelectedOnly"
        >
          <i :class="showSelectedOnly ? 'ri-filter-off-line' : 'ri-filter-3-line'"></i>
          {{ showSelectedOnly ? 'Tout' : 'Voir' }}
        </button>
        <button type="button" class="px-3 py-2 rounded-lg text-sm text-gray-300 hover:bg-gray-800" @click="clearSelection">Vider</button>
        <button type="button" class="px-4 py-2 rounded-lg bg-amber-500 text-gray-900 text-sm font-bold hover:bg-amber-400 text-left leading-tight" @click="openForm">
          Modifier
          <span class="block text-xs font-semibold">{{ formatPrice(selectedTotal) }} Ar</span>
        </button>
      </div>
    </div>

    <!-- Formulaire de mise à jour groupée -->
    <div v-if="formOpen" class="fixed inset-0 z-[60] bg-black/40 flex items-end sm:items-center justify-center" @click.self="closeForm">
      <div class="bg-white w-full sm:max-w-lg rounded-t-2xl sm:rounded-2xl shadow-xl max-h-[90vh] overflow-y-auto">
        <div class="flex items-center justify-between px-5 pt-4 pb-2">
          <h2 class="text-base font-bold text-gray-900">Modifier {{ selectedCount }} commande(s)</h2>
          <button type="button" class="p-1 text-gray-400 hover:text-gray-600" :disabled="saving" @click="closeForm">
            <i class="ri-close-line text-xl"></i>
          </button>
        </div>
        <div class="mx-5 mb-2 rounded-xl bg-amber-50 border border-amber-100 px-4 py-3">
          <div class="flex items-center justify-between">
            <span class="text-xs font-semibold text-amber-800 uppercase tracking-wide">Montant total</span>
            <span class="text-xl font-black text-amber-700">{{ formatPrice(selectedTotal) }} Ar</span>
          </div>
          <div class="flex flex-wrap justify-between gap-x-3 text-xs text-gray-500 mt-1">
            <span v-if="selectedBoutique.length">Boutique ({{ selectedBoutique.length }}) : {{ formatPrice(sumTotal(selectedBoutique)) }} Ar</span>
            <span v-if="selectedCommande.length">Sur commande ({{ selectedCommande.length }}) : {{ formatPrice(sumTotal(selectedCommande)) }} Ar</span>
          </div>
        </div>
        <p class="px-5 text-xs text-gray-500">Laissez un champ vide pour ne pas le changer.</p>

        <div class="px-5 py-4 space-y-4">
          <label v-if="selectedBoutique.length" class="block">
            <span class="text-xs font-semibold text-gray-600">Statut boutique ({{ selectedBoutique.length }})</span>
            <select v-model="form.statusBoutique" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2.5 text-base sm:text-sm bg-white">
              <option value="">— Ne pas changer —</option>
              <option v-for="opt in boutiqueStatusOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
            </select>
            <span v-if="form.statusBoutique === 'annuler'" class="text-xs text-red-600 mt-1 block">
              L'annulation remet les produits en stock.
            </span>
          </label>

          <label v-if="selectedCommande.length" class="block">
            <span class="text-xs font-semibold text-gray-600">Statut sur commande ({{ selectedCommande.length }})</span>
            <select v-model="form.statusCommande" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2.5 text-base sm:text-sm bg-white">
              <option value="">— Ne pas changer —</option>
              <option v-for="opt in commandeStatusOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
            </select>
          </label>

          <div>
            <span class="text-xs font-semibold text-gray-600">Notes</span>
            <textarea
              v-model="form.notes"
              rows="3"
              placeholder="Texte à ajouter aux notes…"
              class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2 text-base sm:text-sm"
            ></textarea>
            <div class="flex gap-4 mt-1 text-xs text-gray-600">
              <label class="flex items-center gap-1 cursor-pointer">
                <input v-model="form.notesMode" type="radio" value="append" class="accent-amber-600" /> Ajouter à la suite
              </label>
              <label class="flex items-center gap-1 cursor-pointer">
                <input v-model="form.notesMode" type="radio" value="replace" class="accent-amber-600" /> Remplacer
              </label>
            </div>
            <span v-if="form.notesMode === 'replace' && form.notes.trim()" class="text-xs text-orange-600 mt-1 block">
              Attention : en boutique le nom du client est dans les notes, il sera remplacé.
            </span>
          </div>

          <div>
            <span class="text-xs font-semibold text-gray-600">Date de paiement</span>
            <input
              v-model="form.datePaiement"
              type="date"
              :disabled="form.clearDate"
              class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2 text-base sm:text-sm disabled:bg-gray-100"
            />
            <label class="flex items-center gap-1 mt-1 text-xs text-gray-600 cursor-pointer">
              <input v-model="form.clearDate" type="checkbox" class="accent-amber-600" /> Effacer la date de paiement
            </label>
          </div>

          <div v-if="formError" class="bg-red-50 border border-red-200 text-red-700 rounded-lg p-2 text-xs whitespace-pre-line">{{ formError }}</div>
        </div>

        <div class="px-5 pb-5 flex gap-2">
          <button type="button" class="flex-1 px-4 py-2.5 rounded-lg border border-gray-200 text-sm font-semibold text-gray-700" :disabled="saving" @click="closeForm">
            Annuler
          </button>
          <button
            type="button"
            class="flex-1 px-4 py-2.5 rounded-lg bg-amber-600 text-white text-sm font-semibold hover:bg-amber-700 disabled:opacity-50"
            :disabled="saving || !formHasChanges"
            @click="saveForm"
          >
            <i v-if="saving" class="ri-loader-4-line animate-spin mr-1"></i>
            {{ saving ? `Enregistrement… ${progress}` : 'Enregistrer' }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  getFinanceOrders,
  getLists,
  bulkUpdateFinanceOrders,
  saveItem,
  updateOrderLocalStatus,
  cancelOrderLocal,
} from '../../services/api';
import { STATUS_LABELS as COMMANDE_STATUS_LABELS, statusOptions } from '../eroso_commande/orderCommandeShared';
import { ORDER_LOCAL_STATUS_OPTIONS } from '../orderLocalShared';

// Route : /dashboard/commandes?client=texte&space=total|boutique|commande&products=1,2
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
  avance_payer: 'Avance payée',
  envoi_livreur: 'Envoi livreur',
  livre_np: 'Livré non payé',
  livre_p: 'Livré payé',
  annuler: 'Annulé',
};
const PAID = { boutique: ['livre_p'], commande: ['payer_recue'] };
const PENDING = { boutique: ['sortie'], commande: ['en_livraison'] };
const boutiqueStatusOptions = ORDER_LOCAL_STATUS_OPTIONS;
const commandeStatusOptions = statusOptions();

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
const notice = ref('');
let searchTimer = null;
let requestId = 0;

// Filtre par produits (boutique : product, sur commande : product_commande).
const PRODUCT_BUNDLES = ['product', 'product_commande'];
function parseProductIds(raw) {
  const str = Array.isArray(raw) ? raw.join(',') : typeof raw === 'string' ? raw : '';
  return [...new Set(str.split(',').map((v) => parseInt(v, 10)).filter((n) => n > 0))];
}
const selectedProducts = ref(parseProductIds(route.query.products).map((nid) => ({ nid, title: '', bundle: '' })));
const productQuery = ref('');
const productSuggestions = ref([]);
const productSearching = ref(false);
const showProductSuggestions = ref(false);
let productTimer = null;
let productSearchId = 0;
let productBlurTimer = null;

// Sélection type « panier » : conservée entre onglets / recherches, et
// en sessionStorage pour survivre à l'ouverture du détail d'une commande.
const SELECTION_KEY = 'eroso_dashboard_commandes_selection';
function loadSelection() {
  try {
    const list = JSON.parse(sessionStorage.getItem(SELECTION_KEY) || '[]');
    return new Map(Array.isArray(list) ? list.filter((r) => r && r.space && r.nid).map((r) => [`${r.space}-${r.nid}`, r]) : []);
  } catch {
    return new Map();
  }
}
const selected = ref(loadSelection());
watch(selected, (map) => {
  try {
    if (map.size) sessionStorage.setItem(SELECTION_KEY, JSON.stringify([...map.values()]));
    else sessionStorage.removeItem(SELECTION_KEY);
  } catch {
    // stockage indisponible : la sélection reste en mémoire.
  }
});
const formOpen = ref(false);
const saving = ref(false);
const progress = ref('');
const formError = ref('');
const form = reactive({ statusBoutique: '', statusCommande: '', notes: '', notesMode: 'append', datePaiement: '', clearDate: false });

const hasMore = computed(() => rows.value.length < total.value);
// « Voir la sélection » : n'afficher que les commandes cochées (tous onglets / pages).
const showSelectedOnly = ref(false);
const displayedRows = computed(() => (showSelectedOnly.value ? selectedItems.value : rows.value));
watch(
  () => selected.value.size,
  (n) => {
    if (!n) showSelectedOnly.value = false;
  },
);
const selectedCount = computed(() => selected.value.size);
const selectedItems = computed(() => [...selected.value.values()]);
const selectedBoutique = computed(() => selectedItems.value.filter((r) => r.space === 'boutique'));
const selectedCommande = computed(() => selectedItems.value.filter((r) => r.space === 'commande'));
const selectedTotal = computed(() => sumTotal(selectedItems.value));
const allVisibleSelected = computed(() => displayedRows.value.length > 0 && displayedRows.value.every((r) => selected.value.has(keyOf(r))));
const formHasChanges = computed(
  () =>
    (selectedBoutique.value.length && form.statusBoutique) ||
    (selectedCommande.value.length && form.statusCommande) ||
    form.notes.trim() ||
    form.datePaiement ||
    form.clearDate,
);

function sumTotal(list) {
  return list.reduce((sum, r) => sum + (Number(r.total) || 0), 0);
}

function keyOf(row) {
  return `${row.space}-${row.nid}`;
}

function isSelected(row) {
  return selected.value.has(keyOf(row));
}

function toggleRow(row) {
  const next = new Map(selected.value);
  const k = keyOf(row);
  if (next.has(k)) next.delete(k);
  else next.set(k, row);
  selected.value = next;
}

function toggleAllVisible() {
  const next = new Map(selected.value);
  if (allVisibleSelected.value) displayedRows.value.forEach((r) => next.delete(keyOf(r)));
  else displayedRows.value.forEach((r) => next.set(keyOf(r), r));
  selected.value = next;
}

function clearSelection() {
  selected.value = new Map();
}

function clientParam() {
  const q = searchQuery.value.trim();
  return q.length >= 2 ? q : '';
}

function productsParam() {
  return selectedProducts.value.map((p) => p.nid).join(',');
}

function productBadgeLabel(bundle) {
  return bundle === 'product_commande' ? 'Sur commande' : 'Boutique';
}

function productBadgeClass(bundle) {
  return bundle === 'product_commande' ? 'bg-indigo-50 text-indigo-700' : 'bg-emerald-50 text-emerald-700';
}

function isProductSelected(p) {
  return selectedProducts.value.some((s) => s.nid === p.nid);
}

async function searchProducts(q) {
  const id = ++productSearchId;
  productSearching.value = true;
  const params = `filters[title][val]=${encodeURIComponent(q)}&filters[title][op]=CONTAINS&offset=8`;
  const results = await Promise.all(
    PRODUCT_BUNDLES.map((bundle) =>
      getLists('node', bundle, params)
        .then((res) => {
          const raw = res?.data?.rows ?? [];
          return (Array.isArray(raw) ? raw : []).map((r) => ({
            nid: parseInt(r?.nid ?? r?.id, 10),
            title: String(r?.title ?? ''),
            bundle,
          }));
        })
        .catch(() => []),
    ),
  );
  if (id !== productSearchId) return;
  productSuggestions.value = results.flat().filter((p) => p.nid > 0);
  productSearching.value = false;
  showProductSuggestions.value = true;
}

function addProduct(p) {
  if (!isProductSelected(p)) {
    selectedProducts.value = [...selectedProducts.value, { nid: p.nid, title: p.title, bundle: p.bundle }];
    fetchRows(false);
  }
  productQuery.value = '';
  productSuggestions.value = [];
  showProductSuggestions.value = false;
}

function removeProduct(nid) {
  selectedProducts.value = selectedProducts.value.filter((p) => p.nid !== nid);
  fetchRows(false);
}

function clearProducts() {
  if (!selectedProducts.value.length) return;
  selectedProducts.value = [];
  fetchRows(false);
}

function hideProductSuggestionsSoon() {
  if (productBlurTimer) clearTimeout(productBlurTimer);
  productBlurTimer = setTimeout(() => {
    showProductSuggestions.value = false;
  }, 150);
}

function syncUrl() {
  const query = {};
  const client = clientParam();
  if (client) query.client = client;
  const products = productsParam();
  if (products) query.products = products;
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
    const products = productsParam();
    if (products) params.products = products;
    const res = await getFinanceOrders(params);
    if (id !== requestId) return;
    const list = Array.isArray(res.data?.rows) ? res.data.rows : [];
    rows.value = append ? [...rows.value, ...list] : list;
    total.value = res.data?.total ?? rows.value.length;
    counts.value = res.data?.counts || {};
    activeClient.value = res.data?.client || '';
    // Compléter titre / catalogue des puces (ex. restaurées depuis l'URL).
    if (Array.isArray(res.data?.products) && res.data.products.length) {
      const info = new Map(res.data.products.map((p) => [Number(p.nid), p]));
      selectedProducts.value = selectedProducts.value.map((p) => {
        const i = info.get(p.nid);
        return i && (!p.title || !p.bundle) ? { ...p, title: p.title || i.title || '', bundle: p.bundle || i.bundle || '' } : p;
      });
    }
    page.value = nextPage;
    if (append && !list.length) total.value = rows.value.length;
    // Rafraîchir les données des commandes déjà sélectionnées.
    if (selected.value.size) {
      const next = new Map(selected.value);
      list.forEach((r) => {
        if (next.has(keyOf(r))) next.set(keyOf(r), r);
      });
      selected.value = next;
    }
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

function openForm() {
  Object.assign(form, { statusBoutique: '', statusCommande: '', notes: '', notesMode: 'append', datePaiement: '', clearDate: false });
  formError.value = '';
  progress.value = '';
  formOpen.value = true;
}

function closeForm() {
  if (!saving.value) formOpen.value = false;
}

async function saveForm() {
  if (saving.value || !formHasChanges.value) return;
  const statusBoutique = selectedBoutique.value.length ? form.statusBoutique : '';
  const statusCommande = selectedCommande.value.length ? form.statusCommande : '';
  const notes = form.notes.trim();

  if (statusBoutique === 'annuler') {
    const n = selectedBoutique.value.filter((r) => r.status !== 'annuler').length;
    if (n && !window.confirm(`Annuler ${n} vente(s) boutique ? Les produits seront remis en stock.`)) return;
  }

  saving.value = true;
  formError.value = '';
  const errors = [];
  const items = selectedItems.value;
  const failed = new Set();

  // 1) Notes + date de paiement (un seul appel).
  if (notes || form.datePaiement || form.clearDate) {
    progress.value = 'notes / date';
    try {
      const res = await bulkUpdateFinanceOrders({
        items: items.map((r) => ({ space: r.space, nid: r.nid })),
        notes,
        notes_mode: form.notesMode,
        date_paiement: form.clearDate ? '' : form.datePaiement,
        clear_date_paiement: form.clearDate,
      });
      (res.data?.errors || []).forEach((e) => {
        errors.push(`#${e.nid} : ${e.message}`);
        failed.add(`${e.space}-${e.nid}`);
      });
    } catch (e) {
      errors.push(e?.response?.data?.message || 'Erreur lors de la mise à jour des notes / date.');
      items.forEach((r) => failed.add(keyOf(r)));
    }
  }

  // 2) Statuts, commande par commande (mêmes API que les autres pages).
  const token = localStorage.getItem('token') || '';
  const statusJobs = [
    ...(statusBoutique ? selectedBoutique.value.filter((r) => r.status !== statusBoutique).map((r) => [r, statusBoutique]) : []),
    ...(statusCommande ? selectedCommande.value.filter((r) => r.status !== statusCommande).map((r) => [r, statusCommande]) : []),
  ];
  let done = 0;
  for (const [row, target] of statusJobs) {
    done += 1;
    progress.value = `${done}/${statusJobs.length}`;
    try {
      if (row.space === 'commande') {
        const res = await saveItem({ entity_type: 'node', bundle: 'order_commande', nid: row.nid, field_status_commande: target });
        if (res.data?.status !== true) throw new Error(res.data?.message || 'Échec de la mise à jour.');
      } else {
        const res = target === 'annuler'
          ? await cancelOrderLocal({ nid: row.nid, token })
          : await updateOrderLocalStatus({ nid: row.nid, status: target, token });
        if (!res?.data?.status) throw new Error(res?.data?.message || 'Erreur mise à jour.');
      }
    } catch (e) {
      errors.push(`#${row.nid} : ${e?.response?.data?.message || e?.message || 'Erreur statut'}`);
      failed.add(keyOf(row));
    }
  }

  saving.value = false;
  progress.value = '';
  const okCount = items.filter((r) => !failed.has(keyOf(r))).length;

  // Garder sélectionnées uniquement les commandes en erreur.
  const next = new Map();
  items.forEach((r) => {
    if (failed.has(keyOf(r))) next.set(keyOf(r), r);
  });
  selected.value = next;

  if (errors.length) {
    formError.value = `${okCount} commande(s) mise(s) à jour, ${failed.size} en erreur :\n${errors.join('\n')}`;
  } else {
    formOpen.value = false;
    notice.value = `${okCount} commande(s) mise(s) à jour.`;
  }
  fetchRows(false);
}

function setTab(id) {
  if (tab.value === id && !showSelectedOnly.value) return;
  showSelectedOnly.value = false;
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

// Une commande avec une date de paiement est affichée comme payée,
// même si son statut enregistré est resté en arrière (ex. "Envoi livreur").
function displayStatus(row) {
  if (row.date_paiement && row.status !== 'annuler' && !PAID[row.space]?.includes(row.status)) {
    return PAID[row.space]?.[0] || row.status;
  }
  return row.status;
}

function rawStatusLabel(row, status) {
  const labels = row.space === 'boutique' ? BOUTIQUE_STATUS_LABELS : COMMANDE_STATUS_LABELS;
  return labels[status] || status || 'Sans statut';
}

function statusLabel(row) {
  return rawStatusLabel(row, displayStatus(row));
}

function statusTitle(row) {
  const shown = displayStatus(row);
  return shown !== row.status ? `Statut enregistré : ${rawStatusLabel(row, row.status)}` : '';
}

function statusClass(row) {
  const status = displayStatus(row);
  if (status === 'annuler') return 'bg-red-50 text-red-600';
  if (PAID[row.space]?.includes(status)) return 'bg-emerald-50 text-emerald-700';
  if (PENDING[row.space]?.includes(status)) return 'bg-orange-50 text-orange-700';
  return 'bg-gray-100 text-gray-600';
}

function formatPrice(value) {
  return Math.round(Number(value) || 0).toLocaleString('fr-FR');
}

function formatYmd(ymd) {
  const [y, m, d] = String(ymd).split('-');
  return d ? `${d}/${m}/${y}` : ymd;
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

// Mettre une date de paiement propose le statut payé (modifiable avant d'enregistrer).
watch(() => form.datePaiement, (date) => {
  if (!date || form.clearDate) return;
  if (!form.statusBoutique) form.statusBoutique = 'livre_p';
  if (!form.statusCommande) form.statusCommande = 'payer_recue';
});

watch(searchQuery, (q, prev) => {
  if (searchTimer) clearTimeout(searchTimer);
  const now = q.trim();
  const before = (prev || '').trim();
  // Recharger seulement si le filtre effectif change (≥ 2 car. ou effacé).
  if (now.length < 2 && before.length < 2) return;
  searchTimer = setTimeout(() => fetchRows(false), 400);
});

watch(productQuery, (q) => {
  if (productTimer) clearTimeout(productTimer);
  const term = q.trim();
  if (term.length < 2) {
    productSearchId++;
    productSuggestions.value = [];
    productSearching.value = false;
    showProductSuggestions.value = false;
    return;
  }
  productTimer = setTimeout(() => searchProducts(term), 300);
});

onMounted(() => fetchRows(false));
onUnmounted(() => {
  if (searchTimer) clearTimeout(searchTimer);
  if (productTimer) clearTimeout(productTimer);
  if (productBlurTimer) clearTimeout(productBlurTimer);
});
</script>
