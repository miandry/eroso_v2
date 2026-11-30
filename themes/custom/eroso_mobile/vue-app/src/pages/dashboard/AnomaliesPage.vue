<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 w-full bg-white shadow-sm z-50 lg:pl-64">
      <div class="flex items-center justify-between px-4 py-3">
        <div class="flex items-center space-x-3 min-w-0">
          <button type="button" @click="uiStore.toggleSidebar" class="p-1 -ml-1 text-gray-600 cursor-pointer lg:hidden">
            <i class="ri-menu-2-line ri-lg"></i>
          </button>
          <h1 class="text-lg font-semibold text-gray-900 truncate">Anomalies</h1>
        </div>
        <button
          type="button"
          @click="load"
          :disabled="loading"
          class="p-2 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-50"
          title="Relancer les contrôles"
        >
          <i :class="['ri-refresh-line text-lg', loading ? 'animate-spin' : '']"></i>
        </button>
      </div>
    </nav>

    <main class="pt-16 pb-24 px-4 lg:ml-64 max-w-5xl">
      <div v-if="error" class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-4 text-sm mt-4">{{ error }}</div>

      <div v-if="loading && !data" class="py-16 text-center text-gray-400">
        <i class="ri-loader-4-line animate-spin text-3xl"></i>
      </div>

      <template v-if="data">
        <!-- Résumé par gravité -->
        <section class="grid grid-cols-3 gap-3 mt-4 mb-4">
          <button
            v-for="sev in severities"
            :key="sev.id"
            type="button"
            @click="toggleSeverity(sev.id)"
            :class="[
              'text-left rounded-2xl border p-4 shadow-sm transition-all',
              severity === sev.id ? sev.activeCard : 'bg-white border-gray-100 hover:border-gray-200',
            ]"
          >
            <div class="flex items-center gap-2">
              <i :class="[sev.icon, 'text-lg', sev.text]"></i>
              <span class="text-xs font-semibold text-gray-500 uppercase tracking-wide">{{ sev.label }}</span>
            </div>
            <div :class="['text-2xl font-bold mt-1', sev.text]">{{ data.summary[sev.id] }}</div>
          </button>
        </section>

        <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
          <div class="inline-flex rounded-xl bg-gray-100 p-1">
            <button
              v-for="s in spaceFilters"
              :key="s.id"
              type="button"
              @click="space = s.id"
              :class="[
                'px-3 py-1.5 rounded-lg text-sm font-semibold transition-colors',
                space === s.id ? 'bg-white shadow-sm ' + s.activeText : 'text-gray-500 hover:text-gray-700',
              ]"
            >
              {{ s.label }}
            </button>
          </div>
          <label class="flex items-center gap-2 text-xs text-gray-500">
            <input v-model="showEmpty" type="checkbox" class="rounded border-gray-300" />
            Afficher les contrôles sans anomalie
          </label>
        </div>

        <p v-if="!visibleGroups.length" class="bg-white rounded-2xl border border-gray-100 p-8 text-center text-sm text-gray-400">
          <i class="ri-checkbox-circle-line text-3xl text-emerald-500 block mb-2"></i>
          Aucune anomalie pour ce filtre.
        </p>

        <!-- Groupes -->
        <section class="space-y-3">
          <div
            v-for="group in visibleGroups"
            :key="group.id"
            :class="['bg-white rounded-2xl border shadow-sm overflow-hidden', group.items.length ? severityMeta(group.severity).border : 'border-gray-100']"
          >
            <button type="button" @click="toggleGroup(group)" class="w-full text-left p-4 flex items-start gap-3" :disabled="!group.items.length">
              <span :class="['w-9 h-9 shrink-0 rounded-xl flex items-center justify-center', group.items.length ? severityMeta(group.severity).badge : 'bg-emerald-50 text-emerald-600']">
                <i :class="group.items.length ? groupIcon(group.id) : 'ri-check-line'"></i>
              </span>
              <div class="min-w-0 flex-1">
                <div class="flex items-center gap-2">
                  <h2 class="text-sm font-bold text-gray-900">{{ group.label }}</h2>
                  <span :class="['text-xs font-bold px-2 py-0.5 rounded-full', group.items.length ? severityMeta(group.severity).pill : 'bg-emerald-50 text-emerald-700']">
                    {{ space === 'all' ? group.count : group.items.length }}
                  </span>
                </div>
                <p class="text-xs text-gray-500 mt-0.5">{{ group.description }}</p>
                <p v-if="groupAmount(group) > 0" class="text-xs font-semibold mt-1" :class="severityMeta(group.severity).text">
                  {{ amountLabel(group.id) }} : {{ formatPrice(groupAmount(group)) }} Ar
                </p>
              </div>
              <i v-if="group.items.length" :class="['text-gray-400 text-lg', open[group.id] ? 'ri-arrow-up-s-line' : 'ri-arrow-down-s-line']"></i>
            </button>

            <ul v-if="open[group.id] && group.items.length" class="border-t border-gray-100 divide-y divide-gray-100">
              <li v-for="item in group.items" :key="item.type + item.space + item.nid" class="px-4 py-2.5 flex items-center gap-3">
                <span :class="['w-2 h-2 shrink-0 rounded-full', item.space === 'boutique' ? 'bg-emerald-500' : 'bg-indigo-500']" :title="item.space === 'boutique' ? 'Boutique' : 'Sur commande'"></span>
                <div class="min-w-0 flex-1">
                  <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                    <span class="text-sm font-medium text-gray-900 truncate">{{ item.title || '#' + item.nid }}</span>
                    <span v-if="item.sku" class="text-[11px] text-gray-400">{{ item.sku }}</span>
                    <span v-if="item.type === 'order' && item.status" class="text-[11px] px-1.5 py-0.5 rounded bg-gray-100 text-gray-600">{{ statusLabel(item) }}</span>
                  </div>
                  <p class="text-xs text-gray-500 mt-0.5">{{ item.detail }}</p>
                </div>
                <button
                  type="button"
                  @click="openItem(item)"
                  class="shrink-0 text-xs font-semibold text-amber-700 hover:text-amber-800 px-2 py-1 rounded-lg hover:bg-amber-50"
                >
                  Ouvrir <i class="ri-external-link-line"></i>
                </button>
              </li>
              <li v-if="group.count > group.items.length && space === 'all'" class="px-4 py-2 text-xs text-gray-400">
                {{ group.count - group.items.length }} autre(s) non affichée(s).
              </li>
            </ul>
          </div>
        </section>

        <p class="text-xs text-gray-400 mt-4">
          Contrôle effectué le {{ formatDateTime(data.generated_at) }}. « Ouvrir » bascule vers l'espace concerné (boutique ou sur commande).
        </p>
      </template>
    </main>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useUIStore } from '../../stores/useUIStore';
import { getFinanceAnomalies } from '../../services/api';
import { setSelectedAppId, SPACE_BOUTIQUE, SPACE_SUR_COMMANDE } from '../../config/appContext';
import { getOrderLocalStatusLabel } from '../orderLocalShared';
import { STATUS_LABELS as COMMANDE_STATUS_LABELS } from '../eroso_commande/orderCommandeShared';

const router = useRouter();
const uiStore = useUIStore();

const severities = [
  { id: 'critical', label: 'Critique', icon: 'ri-error-warning-fill', text: 'text-red-600', activeCard: 'bg-red-50 border-red-200', badge: 'bg-red-50 text-red-600', pill: 'bg-red-100 text-red-700', border: 'border-red-100' },
  { id: 'warning', label: 'À vérifier', icon: 'ri-alert-fill', text: 'text-amber-600', activeCard: 'bg-amber-50 border-amber-200', badge: 'bg-amber-50 text-amber-600', pill: 'bg-amber-100 text-amber-800', border: 'border-amber-100' },
  { id: 'info', label: 'Qualité données', icon: 'ri-information-fill', text: 'text-sky-600', activeCard: 'bg-sky-50 border-sky-200', badge: 'bg-sky-50 text-sky-600', pill: 'bg-sky-100 text-sky-800', border: 'border-gray-100' },
];
const spaceFilters = [
  { id: 'all', label: 'Tout', activeText: 'text-amber-700' },
  { id: 'boutique', label: 'Boutique', activeText: 'text-emerald-700' },
  { id: 'commande', label: 'Sur commande', activeText: 'text-indigo-700' },
];
const GROUP_ICONS = {
  loss_lines: 'ri-arrow-down-circle-line',
  unpaid_delivered: 'ri-hand-coin-line',
  stale_orders: 'ri-time-line',
  total_mismatch: 'ri-calculator-line',
  empty_orders: 'ri-file-forbid-line',
  missing_status: 'ri-question-line',
  deleted_products: 'ri-delete-bin-line',
  negative_stock: 'ri-subtract-line',
  sale_below_cost: 'ri-price-tag-3-line',
  low_stock: 'ri-inbox-line',
  missing_sale_price: 'ri-money-dollar-circle-line',
  missing_cost: 'ri-shopping-cart-2-line',
  missing_category: 'ri-folder-unknow-line',
};
const AMOUNT_LABELS = {
  loss_lines: 'Perte totale',
  unpaid_delivered: 'À encaisser',
  stale_orders: 'Montant bloqué',
  total_mismatch: 'Écart cumulé',
  sale_below_cost: 'Perte unitaire cumulée',
};

const data = ref(null);
const loading = ref(false);
const error = ref('');
const severity = ref('');
const space = ref('all');
const showEmpty = ref(false);
const open = reactive({});

const visibleGroups = computed(() => {
  return (data.value?.groups || [])
    .filter((g) => !severity.value || g.severity === severity.value)
    .map((g) => (space.value === 'all' ? g : { ...g, items: g.items.filter((i) => i.space === space.value) }))
    .filter((g) => showEmpty.value || g.items.length);
});

function severityMeta(id) {
  return severities.find((s) => s.id === id) || severities[2];
}

function groupIcon(id) {
  return GROUP_ICONS[id] || 'ri-alert-line';
}

function amountLabel(id) {
  return AMOUNT_LABELS[id] || 'Montant';
}

function groupAmount(group) {
  if (!AMOUNT_LABELS[group.id]) return 0;
  if (space.value === 'all') return group.amount;
  // total_mismatch items carry the order total, not the gap.
  if (group.id === 'total_mismatch') return 0;
  return group.items.reduce((sum, i) => sum + (Number(i.amount) || 0), 0);
}

function toggleSeverity(id) {
  severity.value = severity.value === id ? '' : id;
}

function toggleGroup(group) {
  open[group.id] = !open[group.id];
}

function statusLabel(item) {
  if (item.space === 'boutique') return getOrderLocalStatusLabel(item.status);
  return COMMANDE_STATUS_LABELS[item.status] || item.status;
}

function openItem(item) {
  if (item.space === 'boutique') {
    setSelectedAppId(SPACE_BOUTIQUE);
    if (item.type === 'order') {
      router.push({ path: '/commandes', query: { search: item.title } });
    } else {
      router.push(`/product/${item.nid}`);
    }
    return;
  }
  setSelectedAppId(SPACE_SUR_COMMANDE);
  router.push(item.type === 'order' ? `/sur-commande/order/${item.nid}` : `/sur-commande/product/${item.nid}`);
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const res = await getFinanceAnomalies();
    data.value = res.data;
    const firstCritical = res.data.groups.find((g) => g.severity === 'critical' && g.count > 0);
    if (firstCritical && !Object.keys(open).length) open[firstCritical.id] = true;
  } catch (e) {
    error.value = e?.response?.data?.message || 'Impossible de charger les anomalies.';
  } finally {
    loading.value = false;
  }
}

function formatPrice(value) {
  return Math.round(Number(value) || 0).toLocaleString('fr-FR');
}

function formatDateTime(iso) {
  if (!iso) return '';
  return new Date(iso).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' });
}

onMounted(load);
</script>
