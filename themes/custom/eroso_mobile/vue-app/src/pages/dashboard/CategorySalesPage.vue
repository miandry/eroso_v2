<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 w-full bg-white shadow-sm z-50 lg:pl-64">
      <div class="flex items-center justify-between px-4 py-3">
        <div class="flex items-center space-x-3 min-w-0">
          <button type="button" @click="uiStore.toggleSidebar" class="p-1 -ml-1 text-gray-600 cursor-pointer lg:hidden">
            <i class="ri-menu-2-line ri-lg"></i>
          </button>
          <h1 class="text-lg font-semibold text-gray-900 truncate">Ventes par catégorie</h1>
        </div>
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
                'px-3 py-1.5 rounded-lg text-sm font-semibold transition-colors',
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
              @click="setSpace(s.id)"
              :class="[
                'px-3 py-1.5 rounded-lg text-sm font-semibold transition-colors',
                space === s.id ? 'bg-white shadow-sm ' + s.activeText : 'text-gray-500 hover:text-gray-700',
              ]"
            >
              {{ s.label }}
            </button>
          </div>
        </div>

        <div v-if="period !== 'custom'" class="flex items-center gap-2">
          <button type="button" @click="shift(-1)" class="p-2 rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50" title="Précédent">
            <i class="ri-arrow-left-s-line"></i>
          </button>
          <span class="text-sm font-semibold text-gray-800 min-w-[180px] text-center">{{ rangeLabel }}</span>
          <button
            type="button"
            @click="shift(1)"
            :disabled="isCurrentRange"
            class="p-2 rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50 disabled:opacity-40"
            title="Suivant"
          >
            <i class="ri-arrow-right-s-line"></i>
          </button>
        </div>
        <div v-else class="flex flex-wrap items-end gap-2">
          <label class="text-xs text-gray-500">
            Du
            <input v-model="customFrom" type="date" class="block mt-1 border border-gray-200 rounded-lg px-2 py-1.5 text-sm text-gray-800" />
          </label>
          <label class="text-xs text-gray-500">
            Au
            <input v-model="customTo" type="date" class="block mt-1 border border-gray-200 rounded-lg px-2 py-1.5 text-sm text-gray-800" />
          </label>
          <button type="button" @click="load" class="px-4 py-2 rounded-lg bg-amber-600 text-white text-sm font-semibold hover:bg-amber-700">
            Appliquer
          </button>
        </div>
      </section>

      <div v-if="error" class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-4 text-sm mb-4">{{ error }}</div>

      <div v-if="loading && !data" class="py-16 text-center text-gray-400">
        <i class="ri-loader-4-line animate-spin text-3xl"></i>
      </div>

      <template v-if="data">
        <!-- Résumé -->
        <section class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
          <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <span class="text-xs font-semibold text-gray-500 uppercase tracking-wide">Catégorie n°1</span>
            <div class="text-lg font-bold text-amber-700 mt-2 truncate">{{ topCategory?.name || '—' }}</div>
            <div v-if="topCategory" class="text-xs text-gray-400 mt-1">{{ formatQty(topCategory.quantity) }} article(s) vendus</div>
          </div>
          <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <span class="text-xs font-semibold text-gray-500 uppercase tracking-wide">Articles vendus</span>
            <div class="text-xl font-bold text-gray-900 mt-2">{{ formatQty(data.totals.quantity) }}</div>
            <div class="text-xs text-gray-400 mt-1">{{ data.totals.categories }} catégorie(s)</div>
          </div>
          <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <span class="text-xs font-semibold text-gray-500 uppercase tracking-wide">CA des lignes</span>
            <div class="text-xl font-bold text-gray-900 mt-2">{{ formatPrice(data.totals.revenue) }} <span class="text-xs text-gray-400">Ar</span></div>
          </div>
          <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
            <span class="text-xs font-semibold text-gray-500 uppercase tracking-wide">Marge</span>
            <div :class="['text-xl font-bold mt-2', marginClass(data.totals.margin)]">{{ formatPrice(data.totals.margin) }} <span class="text-xs text-gray-400">Ar</span></div>
            <div class="text-xs text-gray-400 mt-1">Coût {{ formatPrice(data.totals.cost) }} Ar</div>
          </div>
        </section>

        <!-- Classement -->
        <section class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4 mb-4">
          <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
            <h2 class="text-sm font-bold text-gray-900">Classement des catégories</h2>
            <div class="inline-flex rounded-lg bg-gray-100 p-0.5 text-xs">
              <button
                v-for="s in sorts"
                :key="s.id"
                type="button"
                @click="sortBy = s.id"
                :class="['px-2.5 py-1 rounded-md font-semibold', sortBy === s.id ? 'bg-white text-amber-700 shadow-sm' : 'text-gray-500']"
              >
                {{ s.label }}
              </button>
            </div>
          </div>

          <p v-if="!sortedCategories.length" class="text-sm text-gray-400 text-center py-8">Aucune vente sur la période.</p>

          <ul class="space-y-2">
            <li v-for="(cat, index) in sortedCategories" :key="cat.tid ?? 'none'" class="rounded-xl border border-gray-100">
              <button type="button" @click="toggle(cat)" class="w-full text-left p-3">
                <div class="flex items-center gap-3">
                  <span
                    :class="[
                      'w-7 h-7 shrink-0 rounded-full flex items-center justify-center text-xs font-bold',
                      index === 0 ? 'bg-amber-500 text-white' : index === 1 ? 'bg-gray-300 text-gray-800' : index === 2 ? 'bg-orange-300 text-orange-900' : 'bg-gray-100 text-gray-500',
                    ]"
                  >{{ index + 1 }}</span>
                  <div class="min-w-0 flex-1">
                    <div class="flex items-baseline justify-between gap-2">
                      <span class="text-sm font-semibold text-gray-900 truncate">
                        {{ cat.name }}
                        <span v-if="cat.parent" class="text-xs font-normal text-gray-400">· {{ cat.parent }}</span>
                      </span>
                      <span class="text-sm font-bold text-gray-900 whitespace-nowrap">{{ primaryValue(cat) }}</span>
                    </div>
                    <div class="mt-1.5 h-2 rounded-full bg-gray-100 overflow-hidden flex">
                      <template v-if="space === 'total'">
                        <div class="h-full bg-emerald-500" :style="{ width: barWidth(cat, 'boutique') }"></div>
                        <div class="h-full bg-indigo-500" :style="{ width: barWidth(cat, 'commande') }"></div>
                      </template>
                      <div v-else :class="['h-full', space === 'boutique' ? 'bg-emerald-500' : 'bg-indigo-500']" :style="{ width: barWidth(cat) }"></div>
                    </div>
                    <div class="mt-1.5 flex flex-wrap gap-x-4 gap-y-0.5 text-xs text-gray-500">
                      <span>{{ formatQty(cat.quantity) }} art.</span>
                      <span>{{ formatPrice(cat.revenue) }} Ar</span>
                      <span :class="marginClass(cat.margin)">Marge {{ formatPrice(cat.margin) }} Ar ({{ formatRate(cat.margin_rate) }})</span>
                      <span>{{ cat.orders }} cmd</span>
                      <span>{{ cat.share_revenue }} % du CA</span>
                    </div>
                  </div>
                  <i :class="['text-gray-400 text-lg', expanded[key(cat)] ? 'ri-arrow-up-s-line' : 'ri-arrow-down-s-line']"></i>
                </div>
              </button>

              <div v-if="expanded[key(cat)]" class="border-t border-gray-100 px-3 py-2 bg-gray-50/60 rounded-b-xl">
                <p class="text-[11px] font-semibold text-gray-400 uppercase tracking-wide mb-1">Produits les plus vendus</p>
                <ul class="divide-y divide-gray-100">
                  <li v-for="p in cat.top_products" :key="p.space + p.nid" class="flex items-center justify-between py-1.5 text-sm gap-2">
                    <span :class="['truncate', p.nid ? 'text-gray-700' : 'text-gray-400']">{{ p.title }}</span>
                    <span class="text-xs text-gray-500 whitespace-nowrap">
                      <span v-if="space === 'total'" :class="['inline-block w-2 h-2 rounded-full mr-1', p.space === 'boutique' ? 'bg-emerald-500' : 'bg-indigo-500']"></span>
                      {{ formatQty(p.quantity) }} · {{ formatPrice(p.revenue) }} Ar
                    </span>
                  </li>
                </ul>
                <p v-if="cat.lines_without_cost" class="text-[11px] text-amber-700 mt-1">
                  {{ cat.lines_without_cost }} ligne(s) sans prix d'achat : marge surestimée.
                </p>
              </div>
            </li>
          </ul>

          <div v-if="space === 'total' && sortedCategories.length" class="flex items-center gap-3 text-xs text-gray-500 mt-3">
            <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-sm bg-emerald-500"></span>Boutique</span>
            <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-sm bg-indigo-500"></span>Sur commande</span>
          </div>
        </section>

        <p class="text-xs text-gray-400">
          Calcul sur les lignes des commandes non annulées ({{ formatDate(data.date_from) }} → {{ formatDate(data.date_to) }}).
        </p>
      </template>
    </main>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useUIStore } from '../../stores/useUIStore';
import { getFinanceCategories } from '../../services/api';

const uiStore = useUIStore();

const periods = [
  { id: 'week', label: 'Semaine' },
  { id: 'month', label: 'Mois' },
  { id: 'year', label: 'Année' },
  { id: 'custom', label: 'Période' },
];
const spaces = [
  { id: 'total', label: 'Tout', activeText: 'text-amber-700' },
  { id: 'boutique', label: 'Boutique', activeText: 'text-emerald-700' },
  { id: 'commande', label: 'Sur commande', activeText: 'text-indigo-700' },
];
const sorts = [
  { id: 'quantity', label: 'Quantité' },
  { id: 'revenue', label: 'CA' },
  { id: 'margin', label: 'Marge' },
];
const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

const period = ref('month');
const space = ref('total');
const sortBy = ref('quantity');
const anchor = ref(new Date());
const customFrom = ref('');
const customTo = ref('');
const data = ref(null);
const loading = ref(false);
const error = ref('');
const expanded = reactive({});

const range = computed(() => periodRange(period.value, anchor.value));
const isCurrentRange = computed(() => range.value && range.value.to >= startOfDay(new Date()));

const rangeLabel = computed(() => {
  const r = range.value;
  if (!r) return '';
  if (period.value === 'year') return String(r.from.getFullYear());
  if (period.value === 'month') return `${MONTHS[r.from.getMonth()]} ${r.from.getFullYear()}`;
  return `Semaine du ${pad(r.from.getDate())}/${pad(r.from.getMonth() + 1)} au ${pad(r.to.getDate())}/${pad(r.to.getMonth() + 1)}/${r.to.getFullYear()}`;
});

const sortedCategories = computed(() => {
  const rows = [...(data.value?.categories || [])];
  const k = sortBy.value;
  return rows.sort((a, b) => b[k] - a[k] || b.quantity - a.quantity);
});
const topCategory = computed(() => (data.value?.categories || []).find((c) => c.tid) || null);
const maxValue = computed(() => sortedCategories.value.reduce((max, c) => Math.max(max, c[sortBy.value]), 0));

function periodRange(p, date) {
  const d = startOfDay(date);
  if (p === 'week') {
    const from = new Date(d);
    from.setDate(d.getDate() - ((d.getDay() + 6) % 7));
    const to = new Date(from);
    to.setDate(from.getDate() + 6);
    return { from, to };
  }
  if (p === 'month') {
    return { from: new Date(d.getFullYear(), d.getMonth(), 1), to: new Date(d.getFullYear(), d.getMonth() + 1, 0) };
  }
  if (p === 'year') {
    return { from: new Date(d.getFullYear(), 0, 1), to: new Date(d.getFullYear(), 11, 31) };
  }
  return null;
}

function shift(step) {
  const d = new Date(anchor.value);
  if (period.value === 'week') d.setDate(d.getDate() + 7 * step);
  else if (period.value === 'month') d.setMonth(d.getMonth() + step, 1);
  else d.setFullYear(d.getFullYear() + step, 0, 1);
  anchor.value = d;
  load();
}

function setPeriod(id) {
  if (period.value === id) return;
  period.value = id;
  anchor.value = new Date();
  if (id === 'custom') {
    if (!customFrom.value || !customTo.value) {
      const r = periodRange('month', new Date());
      customFrom.value = toYmd(r.from);
      customTo.value = toYmd(r.to);
    }
  }
  load();
}

function setSpace(id) {
  if (space.value === id) return;
  space.value = id;
  load();
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const params = { space: space.value };
    if (period.value === 'custom') {
      if (customFrom.value) params.date_from = customFrom.value;
      if (customTo.value) params.date_to = customTo.value;
    } else {
      params.date_from = toYmd(range.value.from);
      params.date_to = toYmd(range.value.to);
    }
    const res = await getFinanceCategories(params);
    data.value = res.data;
    Object.keys(expanded).forEach((k) => delete expanded[k]);
  } catch (e) {
    error.value = e?.response?.data?.message || 'Impossible de charger les ventes par catégorie.';
  } finally {
    loading.value = false;
  }
}

function key(cat) {
  return cat.tid ?? 'none';
}

function toggle(cat) {
  expanded[key(cat)] = !expanded[key(cat)];
}

function primaryValue(cat) {
  if (sortBy.value === 'quantity') return `${formatQty(cat.quantity)} art.`;
  return `${formatPrice(cat[sortBy.value])} Ar`;
}

function barWidth(cat, spaceId = null) {
  if (!maxValue.value) return '0%';
  if (!spaceId) return `${Math.max(0, (100 * cat[sortBy.value]) / maxValue.value)}%`;
  const metric = sortBy.value === 'quantity' ? 'quantity' : 'revenue';
  const part = cat.by_space?.[spaceId]?.[metric] || 0;
  const whole = (cat.by_space?.boutique?.[metric] || 0) + (cat.by_space?.commande?.[metric] || 0);
  if (!whole) return '0%';
  return `${Math.max(0, (100 * cat[sortBy.value] * (part / whole)) / maxValue.value)}%`;
}

function startOfDay(date) {
  const d = new Date(date);
  d.setHours(0, 0, 0, 0);
  return d;
}

function pad(n) {
  return String(n).padStart(2, '0');
}

function toYmd(date) {
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

function formatDate(ymd) {
  if (!ymd) return '';
  const [y, m, d] = ymd.split('-');
  return `${d}/${m}/${y}`;
}

function formatPrice(value) {
  return Math.round(Number(value) || 0).toLocaleString('fr-FR');
}

function formatQty(value) {
  const n = Number(value) || 0;
  return Number.isInteger(n) ? n.toLocaleString('fr-FR') : n.toLocaleString('fr-FR', { maximumFractionDigits: 2 });
}

function formatRate(rate) {
  return rate === null || rate === undefined ? '—' : `${rate} %`;
}

function marginClass(value) {
  if (value > 0) return 'text-blue-700';
  if (value < 0) return 'text-red-600';
  return 'text-gray-900';
}

onMounted(load);
</script>
