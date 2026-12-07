<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 w-full bg-white shadow-sm z-50 lg:pl-64">
      <div class="flex items-center justify-between px-4 py-3">
        <div class="flex items-center space-x-3 min-w-0">
          <button type="button" @click="uiStore.toggleSidebar" class="p-1 -ml-1 text-gray-600 cursor-pointer lg:hidden">
            <i class="ri-menu-2-line ri-lg"></i>
          </button>
          <h1 class="text-lg font-semibold text-gray-900 truncate">État financier</h1>
        </div>
        <div class="flex items-center gap-1 shrink-0">
          <button
            type="button"
            @click="router.push('/dashboard/commandes')"
            class="flex items-center gap-1 px-3 py-1.5 rounded-lg bg-amber-50 text-amber-700 text-sm font-semibold hover:bg-amber-100"
            title="Toutes les commandes (boutique + sur commande) avec recherche client"
          >
            <i class="ri-file-list-3-line"></i>
            <span>Commandes</span>
          </button>
          <button
            type="button"
            @click="load"
            :disabled="loading"
            class="p-2 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-50"
            title="Actualiser"
          >
            <i :class="['ri-refresh-line text-lg', loading ? 'animate-spin' : '']"></i>
          </button>
        </div>
      </div>
    </nav>

    <main class="pt-16 pb-24 px-4 lg:ml-64 max-w-6xl">
      <!-- Filtres -->
      <section class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 mt-4 mb-4 space-y-3">
        <div class="flex flex-wrap items-center gap-2">
          <div class="inline-flex rounded-xl bg-gray-100 p-1">
            <button
              v-for="p in periods"
              :key="p.id"
              type="button"
              @click="setPeriod(p.id)"
              :class="[
                'px-4 py-1.5 rounded-lg text-sm font-semibold transition-colors',
                period === p.id ? 'bg-white text-amber-700 shadow-sm' : 'text-gray-500 hover:text-gray-700',
              ]"
            >
              {{ p.label }}
            </button>
          </div>
          <div class="inline-flex rounded-xl bg-gray-100 p-1">
            <button
              v-for="s in spaces"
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
        </div>
        <div class="flex flex-wrap items-end gap-2">
          <label class="text-xs text-gray-500">
            Du
            <input v-model="dateFrom" type="date" class="block mt-1 border border-gray-200 rounded-lg px-2 py-1.5 text-sm text-gray-800" />
          </label>
          <label class="text-xs text-gray-500">
            Au
            <input v-model="dateTo" type="date" class="block mt-1 border border-gray-200 rounded-lg px-2 py-1.5 text-sm text-gray-800" />
          </label>
          <button type="button" @click="load" class="px-4 py-2 rounded-lg bg-amber-600 text-white text-sm font-semibold hover:bg-amber-700">
            Appliquer
          </button>
          <button v-if="dateFrom || dateTo" type="button" @click="resetDates" class="px-3 py-2 rounded-lg text-sm text-gray-500 hover:bg-gray-100">
            Réinitialiser
          </button>
          <p v-if="data" class="text-xs text-gray-400 ml-auto">
            {{ formatDate(data.date_from) }} → {{ formatDate(data.date_to) }}
          </p>
        </div>
      </section>

      <div v-if="error" class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-4 text-sm mb-4">{{ error }}</div>

      <div v-if="loading && !data" class="py-16 text-center text-gray-400">
        <i class="ri-loader-4-line animate-spin text-3xl"></i>
      </div>

      <template v-if="data">
        <!-- Indicateurs -->
        <section class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
          <div v-for="card in kpiCards" :key="card.id" class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <div class="flex items-center justify-between">
              <span class="text-xs font-semibold text-gray-500 uppercase tracking-wide">{{ card.label }}</span>
              <span :class="['w-8 h-8 rounded-lg flex items-center justify-center', card.iconClass]">
                <i :class="card.icon"></i>
              </span>
            </div>
            <div :class="['text-xl font-bold mt-2', card.valueClass || 'text-gray-900']">
              {{ card.value }}
              <span v-if="card.unit" class="text-xs font-semibold text-gray-400">{{ card.unit }}</span>
            </div>
            <div v-if="card.hint" class="text-xs text-gray-400 mt-1">{{ card.hint }}</div>
            <div v-if="card.id === 'pending'" class="mt-2 space-y-1">
              <button
                v-for="p in pendingLinks"
                :key="p.space"
                type="button"
                @click="openStatusList(p.space, p.status)"
                class="w-full flex items-center justify-between gap-2 text-xs rounded-lg px-2 py-1 bg-orange-50 text-orange-800 hover:bg-orange-100"
              >
                <span class="truncate">{{ p.label }} ({{ p.count }})</span>
                <span class="font-semibold whitespace-nowrap">{{ formatPrice(p.amount) }}</span>
              </button>
            </div>
          </div>
        </section>

        <div
          v-if="current.lines_without_cost > 0"
          class="bg-amber-50 border border-amber-200 text-amber-800 rounded-xl px-4 py-3 text-sm mb-4 flex items-start gap-2"
        >
          <i class="ri-error-warning-line text-lg leading-5"></i>
          <span>
            {{ current.lines_without_cost }} ligne(s) vendue(s) sans prix d'achat (field_price du produit) :
            le coût est sous-estimé et la marge surestimée.
          </span>
        </div>

        <!-- Boutique vs sur commande -->
        <section v-if="space === 'total'" class="grid sm:grid-cols-2 gap-3 mb-4">
          <div
            v-for="s in compareSpaces"
            :key="s.id"
            class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4"
          >
            <div class="flex items-center gap-2 mb-3">
              <span :class="['w-2.5 h-2.5 rounded-full', s.dot]"></span>
              <h3 class="text-sm font-bold text-gray-900">{{ s.label }}</h3>
              <span class="ml-auto text-xs text-gray-400">{{ share(s.id) }} % du CA</span>
            </div>
            <dl class="grid grid-cols-3 gap-2 text-sm">
              <div>
                <dt class="text-xs text-gray-400">CA</dt>
                <dd class="font-semibold text-gray-900">{{ formatPrice(data.totals[s.id].revenue) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-gray-400">Encaissé</dt>
                <dd class="font-semibold text-emerald-700">{{ formatPrice(data.totals[s.id].paid) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-gray-400">Marge</dt>
                <dd :class="['font-semibold', marginClass(data.totals[s.id].margin)]">{{ formatPrice(data.totals[s.id].margin) }}</dd>
              </div>
            </dl>
          </div>
        </section>

        <!-- Graphique -->
        <section class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 mb-4">
          <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
            <h2 class="text-sm font-bold text-gray-900">Chiffre d'affaires par {{ periodNoun }}</h2>
            <div class="flex items-center gap-3 text-xs text-gray-500">
              <span v-if="space !== 'commande'" class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-sm bg-emerald-500"></span>Boutique</span>
              <span v-if="space !== 'boutique'" class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-sm bg-indigo-500"></span>Sur commande</span>
              <span class="flex items-center gap-1"><span class="w-2.5 h-0.5 bg-amber-500"></span>Marge</span>
            </div>
          </div>
          <div class="overflow-x-auto">
            <div class="flex items-end gap-2 h-56 min-w-full" :style="{ minWidth: data.series.length * 44 + 'px' }">
              <div
                v-for="row in data.series"
                :key="row.key"
                class="flex-1 min-w-[36px] h-full flex flex-col justify-end items-center group relative"
                :title="barTitle(row)"
              >
                <div class="w-full max-w-[42px] flex flex-col justify-end h-full relative">
                  <div
                    v-if="space !== 'boutique'"
                    class="w-full bg-indigo-500 rounded-t-sm transition-all"
                    :style="{ height: barHeight(row.commande.revenue) }"
                  ></div>
                  <div
                    v-if="space !== 'commande'"
                    class="w-full bg-emerald-500 rounded-t-sm transition-all"
                    :style="{ height: barHeight(row.boutique.revenue) }"
                  ></div>
                  <div
                    v-if="metrics(row).margin > 0"
                    class="absolute left-0 right-0 border-t-2 border-amber-500"
                    :style="{ bottom: barHeight(metrics(row).margin) }"
                  ></div>
                </div>
              </div>
            </div>
            <div class="flex gap-2 mt-2 min-w-full" :style="{ minWidth: data.series.length * 44 + 'px' }">
              <div v-for="row in data.series" :key="row.key" class="flex-1 min-w-[36px] text-[10px] text-gray-500 text-center leading-tight">
                {{ shortLabel(row) }}
              </div>
            </div>
          </div>
          <p v-if="maxRevenue === 0" class="text-center text-sm text-gray-400 mt-2">Aucune vente sur la période.</p>
        </section>

        <!-- Tableau par période -->
        <section class="bg-white rounded-2xl border border-gray-100 shadow-sm mb-4 overflow-hidden">
          <h2 class="text-sm font-bold text-gray-900 px-4 pt-4 pb-2">Détail par {{ periodNoun }}</h2>
          <div class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead class="bg-gray-50 text-xs text-gray-500 uppercase">
                <tr>
                  <th class="text-left font-semibold px-4 py-2">Période</th>
                  <th class="text-right font-semibold px-3 py-2">Cmd</th>
                  <th class="text-right font-semibold px-3 py-2">CA</th>
                  <th class="text-right font-semibold px-3 py-2">Encaissé</th>
                  <th class="text-right font-semibold px-3 py-2">Reste</th>
                  <th class="text-right font-semibold px-3 py-2">Coût</th>
                  <th class="text-right font-semibold px-3 py-2">Marge</th>
                  <th class="text-right font-semibold px-4 py-2">Taux</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="row in tableRows" :key="row.key" :class="metrics(row).orders ? '' : 'text-gray-300'">
                  <td class="px-4 py-2 whitespace-nowrap font-medium" :class="metrics(row).orders ? 'text-gray-800' : ''">{{ row.label }}</td>
                  <td class="px-3 py-2 text-right">{{ metrics(row).orders }}</td>
                  <td class="px-3 py-2 text-right whitespace-nowrap">{{ formatPrice(metrics(row).revenue) }}</td>
                  <td class="px-3 py-2 text-right whitespace-nowrap" :class="metrics(row).orders ? 'text-emerald-700' : ''">{{ formatPrice(metrics(row).paid) }}</td>
                  <td class="px-3 py-2 text-right whitespace-nowrap" :class="metrics(row).pending > 0 ? 'text-orange-600' : ''">{{ formatPrice(metrics(row).pending) }}</td>
                  <td class="px-3 py-2 text-right whitespace-nowrap">{{ formatPrice(metrics(row).cost) }}</td>
                  <td class="px-3 py-2 text-right whitespace-nowrap font-semibold" :class="metrics(row).orders ? marginClass(metrics(row).margin) : ''">{{ formatPrice(metrics(row).margin) }}</td>
                  <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatRate(metrics(row).margin_rate) }}</td>
                </tr>
              </tbody>
              <tfoot class="bg-amber-50/60 font-bold text-gray-900">
                <tr>
                  <td class="px-4 py-2">Total</td>
                  <td class="px-3 py-2 text-right">{{ current.orders }}</td>
                  <td class="px-3 py-2 text-right whitespace-nowrap">{{ formatPrice(current.revenue) }}</td>
                  <td class="px-3 py-2 text-right whitespace-nowrap text-emerald-700">{{ formatPrice(current.paid) }}</td>
                  <td class="px-3 py-2 text-right whitespace-nowrap text-orange-600">{{ formatPrice(current.pending) }}</td>
                  <td class="px-3 py-2 text-right whitespace-nowrap">{{ formatPrice(current.cost) }}</td>
                  <td class="px-3 py-2 text-right whitespace-nowrap" :class="marginClass(current.margin)">{{ formatPrice(current.margin) }}</td>
                  <td class="px-4 py-2 text-right whitespace-nowrap">{{ formatRate(current.margin_rate) }}</td>
                </tr>
              </tfoot>
            </table>
          </div>
        </section>

        <!-- Répartition par statut -->
        <section class="grid sm:grid-cols-2 gap-3">
          <div
            v-for="s in statusSpaces"
            :key="s.id"
            class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4"
          >
            <h3 class="text-sm font-bold text-gray-900 mb-3 flex items-center gap-2">
              <span :class="['w-2.5 h-2.5 rounded-full', s.dot]"></span>
              Statuts — {{ s.label }}
            </h3>
            <ul v-if="statusRows(s.id).length" class="space-y-2">
              <li v-for="st in statusRows(s.id)" :key="st.status">
                <button
                  v-if="isListable(s.id, st.status)"
                  type="button"
                  @click="openStatusList(s.id, st.status)"
                  class="w-full flex items-center justify-between text-sm rounded-lg -mx-2 px-2 py-1 hover:bg-amber-50 text-left"
                  title="Voir la liste et changer le statut"
                >
                  <span class="text-amber-700 font-semibold flex items-center gap-1">
                    {{ st.label }} <i class="ri-arrow-right-s-line"></i>
                  </span>
                  <span class="text-gray-900 font-semibold whitespace-nowrap">
                    {{ st.count }} · {{ formatPrice(st.amount) }} Ar
                  </span>
                </button>
                <div v-else class="flex items-center justify-between text-sm">
                  <span class="text-gray-600">{{ st.label }}</span>
                  <span class="text-gray-900 font-semibold whitespace-nowrap">
                    {{ st.count }} · {{ formatPrice(st.amount) }} Ar
                  </span>
                </div>
              </li>
            </ul>
            <p v-else class="text-sm text-gray-400">Aucune commande.</p>
          </div>
        </section>
      </template>
    </main>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useUIStore } from '../../stores/useUIStore';
import { getFinanceSummary } from '../../services/api';
import { STATUS_LABELS as COMMANDE_STATUS_LABELS } from '../eroso_commande/orderCommandeShared';

const uiStore = useUIStore();

const periods = [
  { id: 'week', label: 'Semaine', noun: 'semaine' },
  { id: 'month', label: 'Mois', noun: 'mois' },
  { id: 'year', label: 'Année', noun: 'année' },
];
const spaces = [
  { id: 'total', label: 'Tout', activeText: 'text-amber-700' },
  { id: 'boutique', label: 'Boutique', activeText: 'text-emerald-700' },
  { id: 'commande', label: 'Sur commande', activeText: 'text-indigo-700' },
];
const compareSpaces = [
  { id: 'boutique', label: 'Boutique', dot: 'bg-emerald-500' },
  { id: 'commande', label: 'Sur commande', dot: 'bg-indigo-500' },
];
const BOUTIQUE_STATUS_LABELS = {
  sortie: 'Sortie',
  envoi_livreur: 'Envoi livreur',
  livre_np: 'Livré non payé',
  livre_p: 'Livré payé',
  annuler: 'Annulé',
};

const period = ref('month');
const space = ref('total');
const dateFrom = ref('');
const dateTo = ref('');
const data = ref(null);
const loading = ref(false);
const error = ref('');
const router = useRouter();

// Statuts « reste à encaisser » : cliquables pour afficher la liste et changer le statut.
const PENDING_STATUSES = {
  commande: { status: 'en_livraison', label: 'En livraison (sur commande)' },
  boutique: { status: 'sortie', label: 'Sortie (boutique)' },
};

const periodNoun = computed(() => periods.find((p) => p.id === period.value)?.noun || '');
const current = computed(() => data.value?.totals?.[space.value] || {});
const metrics = (row) => row[space.value];
const tableRows = computed(() => [...(data.value?.series || [])].reverse());
const statusSpaces = computed(() => compareSpaces.filter((s) => space.value === 'total' || space.value === s.id));

const maxRevenue = computed(() => {
  const rows = data.value?.series || [];
  return rows.reduce((max, row) => Math.max(max, metrics(row).revenue), 0);
});

const kpiCards = computed(() => {
  const m = current.value;
  return [
    { id: 'revenue', label: "Chiffre d'affaires", value: formatPrice(m.revenue), unit: 'Ar', icon: 'ri-money-dollar-circle-line', iconClass: 'bg-amber-50 text-amber-600', hint: `${m.orders || 0} commande(s)` },
    { id: 'paid', label: 'Encaissé', value: formatPrice(m.paid), unit: 'Ar', icon: 'ri-wallet-3-line', iconClass: 'bg-emerald-50 text-emerald-600', valueClass: 'text-emerald-700', hint: `${m.paid_count || 0} commande(s) payée(s)` },
    { id: 'pending', label: 'Reste à encaisser', value: formatPrice(m.pending), unit: 'Ar', icon: 'ri-time-line', iconClass: 'bg-orange-50 text-orange-600', valueClass: m.pending > 0 ? 'text-orange-600' : 'text-gray-900', hint: `${m.pending_count || 0} commande(s) en attente` },
    { id: 'margin', label: 'Marge brute', value: formatPrice(m.margin), unit: 'Ar', icon: 'ri-line-chart-line', iconClass: 'bg-blue-50 text-blue-600', valueClass: marginClass(m.margin), hint: `Taux ${formatRate(m.margin_rate)} · coût ${formatPrice(m.cost)} Ar` },
    { id: 'cost', label: "Coût d'achat", value: formatPrice(m.cost), unit: 'Ar', icon: 'ri-shopping-cart-2-line', iconClass: 'bg-slate-100 text-slate-600' },
    { id: 'orders', label: 'Commandes', value: String(m.orders || 0), icon: 'ri-file-list-3-line', iconClass: 'bg-indigo-50 text-indigo-600' },
    { id: 'average', label: 'Panier moyen', value: formatPrice(m.average_order), unit: 'Ar', icon: 'ri-shopping-basket-line', iconClass: 'bg-violet-50 text-violet-600' },
    { id: 'cancelled', label: 'Annulées', value: String(m.cancelled_count || 0), icon: 'ri-close-circle-line', iconClass: 'bg-red-50 text-red-500', hint: `${formatPrice(m.cancelled_amount)} Ar (hors CA)` },
  ];
});

const pendingLinks = computed(() =>
  ['commande', 'boutique']
    .filter((id) => space.value === 'total' || space.value === id)
    .map((id) => {
      const status = PENDING_STATUSES[id].status;
      const st = data.value?.by_status?.[id]?.[status] || {};
      return { space: id, status, label: PENDING_STATUSES[id].label, count: st.count || 0, amount: st.amount || 0 };
    }),
);

function isListable(spaceId, status) {
  return PENDING_STATUSES[spaceId]?.status === status;
}

function openStatusList(spaceId, status) {
  const query = {};
  if (data.value?.date_from) query.date_from = data.value.date_from;
  if (data.value?.date_to) query.date_to = data.value.date_to;
  router.push({ path: `/dashboard/statut/${spaceId}/${status}`, query });
}

function setPeriod(id) {
  if (period.value === id) return;
  period.value = id;
  load();
}

function resetDates() {
  dateFrom.value = '';
  dateTo.value = '';
  load();
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const params = { period: period.value };
    if (dateFrom.value) params.date_from = dateFrom.value;
    if (dateTo.value) params.date_to = dateTo.value;
    const res = await getFinanceSummary(params);
    data.value = res.data;
  } catch (e) {
    error.value = e?.response?.data?.message || 'Impossible de charger le récapitulatif financier.';
  } finally {
    loading.value = false;
  }
}

function share(id) {
  const total = data.value?.totals?.total?.revenue || 0;
  if (!total) return 0;
  return Math.round((100 * data.value.totals[id].revenue) / total);
}

function statusRows(id) {
  const labels = id === 'boutique' ? BOUTIQUE_STATUS_LABELS : COMMANDE_STATUS_LABELS;
  const byStatus = data.value?.by_status?.[id] || {};
  return Object.entries(byStatus)
    .map(([status, v]) => ({ status, label: labels[status] || status || 'Sans statut', count: v.count, amount: v.amount }))
    .sort((a, b) => b.amount - a.amount);
}

function barHeight(value) {
  if (!maxRevenue.value || value <= 0) return '0%';
  return `${Math.max(1, (100 * value) / maxRevenue.value)}%`;
}

function barTitle(row) {
  const m = metrics(row);
  return `${row.label}\nCA : ${formatPrice(m.revenue)} Ar\nEncaissé : ${formatPrice(m.paid)} Ar\nMarge : ${formatPrice(m.margin)} Ar\nCommandes : ${m.orders}`;
}

function shortLabel(row) {
  if (period.value === 'week') return row.label.replace(/^Sem\. (\d+).*$/, 'S$1');
  return row.label;
}

function formatPrice(value) {
  return Math.round(Number(value) || 0).toLocaleString('fr-FR');
}

function formatRate(rate) {
  return rate === null || rate === undefined ? '—' : `${rate} %`;
}

function formatDate(ymd) {
  if (!ymd) return '';
  const [y, m, d] = ymd.split('-');
  return `${d}/${m}/${y}`;
}

function marginClass(value) {
  if (value > 0) return 'text-blue-700';
  if (value < 0) return 'text-red-600';
  return 'text-gray-900';
}

onMounted(load);
</script>
