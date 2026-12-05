<template>
  <div class="fixed inset-0 bg-black/50 z-[60] flex items-end sm:items-center justify-center p-0 sm:p-4" @click.self="$emit('close')">
    <div class="bg-white w-full sm:max-w-2xl max-h-[90vh] rounded-t-2xl sm:rounded-2xl shadow-xl flex flex-col">
      <header class="flex items-center justify-between gap-3 px-4 py-3 border-b border-gray-100">
        <div class="min-w-0">
          <h2 class="text-base font-bold text-gray-900 truncate">
            {{ title }}
            <span class="text-gray-400 font-semibold">({{ total }})</span>
          </h2>
          <p class="text-xs text-gray-500">
            {{ spaceLabel }}
            <template v-if="dateFrom && dateTo"> · {{ formatYmd(dateFrom) }} → {{ formatYmd(dateTo) }}</template>
            · {{ formatPrice(totalAmount) }} Ar affichés
          </p>
        </div>
        <button type="button" class="p-2 rounded-lg text-gray-500 hover:bg-gray-100" @click="$emit('close')" title="Fermer">
          <i class="ri-close-line text-xl"></i>
        </button>
      </header>

      <div class="overflow-y-auto flex-1 p-4 space-y-3">
        <div v-if="error" class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-3 text-sm">{{ error }}</div>

        <div v-if="loading" class="py-12 text-center text-gray-400">
          <i class="ri-loader-4-line animate-spin text-3xl"></i>
        </div>

        <p v-else-if="!rows.length && !error" class="py-12 text-center text-sm text-gray-400">
          Aucune commande avec ce statut sur la période.
        </p>

        <article
          v-for="row in rows"
          :key="row.nid"
          class="border border-gray-100 rounded-xl p-3 bg-gray-50/50"
        >
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0 flex-1">
              <button
                v-if="row.link"
                type="button"
                class="text-sm font-bold text-gray-900 truncate hover:underline text-left"
                @click="openRow(row)"
              >
                {{ row.title }}
              </button>
              <p v-else class="text-sm font-bold text-gray-900 truncate">{{ row.title }}</p>
              <p v-if="row.who" class="text-xs text-gray-600 flex items-center gap-1 mt-0.5">
                <i class="ri-user-line text-gray-400"></i>{{ row.who }}
              </p>
              <p v-if="row.notes" class="text-xs text-gray-500 mt-0.5 line-clamp-2">{{ row.notes }}</p>
              <p class="text-[10px] text-gray-400 mt-1">{{ row.date }} · #{{ row.nid }}</p>
            </div>
            <p class="text-base font-black text-gray-900 whitespace-nowrap">{{ formatPrice(row.total) }} Ar</p>
          </div>

          <div class="flex flex-wrap items-center gap-2 mt-3">
            <select
              v-model="nextStatus[row.nid]"
              class="flex-1 min-w-[10rem] border border-gray-200 rounded-lg px-2 py-2 text-sm text-gray-800 bg-white"
              :disabled="savingNid === row.nid"
            >
              <option value="" disabled>Nouveau statut…</option>
              <option v-for="opt in statusChoices" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
            </select>
            <button
              type="button"
              class="px-4 py-2 rounded-lg bg-amber-600 text-white text-sm font-semibold hover:bg-amber-700 disabled:opacity-50"
              :disabled="!nextStatus[row.nid] || savingNid !== null"
              @click="changeStatus(row)"
            >
              <i v-if="savingNid === row.nid" class="ri-loader-4-line animate-spin mr-1"></i>
              Changer le statut
            </button>
          </div>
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
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
  getOrderCommandeList,
  getOrderLocalList,
  saveItem,
  updateOrderLocalStatus,
  cancelOrderLocal,
} from '../../services/api';
import {
  normalizeOrderRow,
  formatOrderCommandeDate,
  statusOptions as commandeStatusOptions,
  canApplyStatusTransition,
  STATUS_LABELS as COMMANDE_STATUS_LABELS,
} from '../eroso_commande/orderCommandeShared';
import {
  ORDER_LOCAL_STATUS_OPTIONS,
  ORDER_LOCAL_STATUS_LABELS,
  rawOrderNotes,
  formatOrderLocalDate,
} from '../orderLocalShared';

const props = defineProps({
  // 'commande' (order_commande) ou 'boutique' (order_local)
  space: { type: String, required: true },
  status: { type: String, required: true },
  dateFrom: { type: String, default: '' },
  dateTo: { type: String, default: '' },
});
const emit = defineEmits(['close', 'changed']);

const PAGE_SIZE = 30;
const router = useRouter();

const rows = ref([]);
const total = ref(0);
const page = ref(0);
const loading = ref(false);
const loadingMore = ref(false);
const error = ref('');
const savingNid = ref(null);
const nextStatus = reactive({});

const isCommande = computed(() => props.space === 'commande');
const spaceLabel = computed(() => (isCommande.value ? 'Sur commande' : 'Boutique'));
const title = computed(() => {
  const labels = isCommande.value ? COMMANDE_STATUS_LABELS : ORDER_LOCAL_STATUS_LABELS;
  return labels[props.status] || props.status;
});
const hasMore = computed(() => rows.value.length < total.value);
const totalAmount = computed(() => rows.value.reduce((sum, r) => sum + (Number(r.total) || 0), 0));

const isAdmin = (() => {
  try {
    const roles = JSON.parse(localStorage.getItem('roles') || '[]');
    return Array.isArray(roles) && roles.includes('administrator');
  } catch {
    return false;
  }
})();

const statusChoices = computed(() => {
  if (isCommande.value) {
    return commandeStatusOptions().filter((o) => canApplyStatusTransition(props.status, o.value, isAdmin));
  }
  return ORDER_LOCAL_STATUS_OPTIONS.filter((o) => o.value !== props.status);
});

function buildParams() {
  const field = isCommande.value ? 'field_status_commande' : 'field_status_local';
  let params = `offset=${PAGE_SIZE}&pager=${page.value}&sort[val]=created&sort[op]=DESC`;
  params += `&filters[${field}][val]=${encodeURIComponent(props.status)}`;
  if (!isCommande.value) params += `&filters[${field}][op]==`;
  if (props.dateFrom) params += `&date_from=${encodeURIComponent(props.dateFrom)}`;
  if (props.dateTo) params += `&date_to=${encodeURIComponent(props.dateTo)}`;
  return params;
}

function toRow(raw) {
  if (isCommande.value) {
    const o = normalizeOrderRow(raw);
    return {
      nid: o.nid,
      title: o.title,
      who: o.clientLabel,
      notes: o.infoPreview,
      date: formatOrderCommandeDate(o.created),
      total: o.total,
      link: `/sur-commande/order/${o.nid}`,
    };
  }
  const total = Array.isArray(raw.field_total) ? raw.field_total[0]?.value ?? raw.field_total[0] : raw.field_total;
  return {
    nid: raw.nid,
    title: raw.title || `Vente #${raw.nid}`,
    who: raw.uid?.name || '',
    notes: rawOrderNotes(raw),
    date: formatOrderLocalDate(raw.field_date || raw.created),
    total: Number(total) || 0,
    link: null,
  };
}

async function fetchRows(append = false) {
  if (append) {
    loadingMore.value = true;
    page.value += 1;
  } else {
    loading.value = true;
    page.value = 0;
  }
  error.value = '';
  try {
    const res = isCommande.value
      ? await getOrderCommandeList(buildParams())
      : await getOrderLocalList(buildParams());
    let raw = res.data?.rows;
    if (raw == null) raw = res.data;
    const list = Array.isArray(raw) ? raw : raw && typeof raw === 'object' ? Object.values(raw) : [];
    const mapped = list.map(toRow).filter((r) => r.nid != null);
    total.value = res.data?.total ?? mapped.length;
    rows.value = append ? [...rows.value, ...mapped] : mapped;
    if (append && !mapped.length) total.value = rows.value.length;
  } catch (e) {
    error.value = e?.response?.data?.message || 'Impossible de charger la liste.';
    if (!append) rows.value = [];
  } finally {
    loading.value = false;
    loadingMore.value = false;
  }
}

function openRow(row) {
  if (row.link) router.push(row.link);
}

async function changeStatus(row) {
  const target = nextStatus[row.nid];
  if (!target || savingNid.value !== null) return;

  if (target === 'annuler') {
    const msg = isCommande.value
      ? 'Passer cette commande au statut « Annuler » ?'
      : "Confirmer l'annulation ? Le stock sera remis à disposition.";
    if (!window.confirm(msg)) return;
  }

  savingNid.value = row.nid;
  error.value = '';
  try {
    let res;
    if (isCommande.value) {
      res = await saveItem({ entity_type: 'node', bundle: 'order_commande', nid: row.nid, field_status_commande: target });
      if (res.data?.status !== true) throw new Error(res.data?.message || 'Échec de la mise à jour.');
    } else {
      const token = localStorage.getItem('token') || '';
      res = target === 'annuler'
        ? await cancelOrderLocal({ nid: row.nid, token })
        : await updateOrderLocalStatus({ nid: row.nid, status: target, token });
      if (!res?.data?.status) throw new Error(res?.data?.message || 'Erreur mise à jour.');
    }
    rows.value = rows.value.filter((r) => String(r.nid) !== String(row.nid));
    total.value = Math.max(0, total.value - 1);
    delete nextStatus[row.nid];
    emit('changed');
  } catch (e) {
    error.value = e?.response?.data?.message || e?.message || 'Erreur lors de la mise à jour.';
  } finally {
    savingNid.value = null;
  }
}

function formatPrice(value) {
  return Math.round(Number(value) || 0).toLocaleString('fr-FR');
}

function formatYmd(ymd) {
  const [y, m, d] = String(ymd).split('-');
  return d ? `${d}/${m}/${y}` : ymd;
}

onMounted(() => fetchRows(false));
</script>
