<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 w-full bg-white shadow-sm z-40 lg:ml-64">
      <div class="flex items-center gap-3 px-4 py-3">
        <button @click="uiStore.toggleSidebar" class="p-1 -ml-1 text-gray-600 cursor-pointer lg:hidden">
          <i class="ri-menu-2-line ri-lg"></i>
        </button>
        <h1 class="text-lg font-semibold text-gray-900">Caisse — avances</h1>
        <button type="button" class="ml-auto text-sm text-blue-600" @click="loadEntries"><i class="ri-refresh-line"></i> Actualiser</button>
      </div>
    </nav>

    <main class="pt-16 pb-24 px-4 lg:ml-64 max-w-4xl space-y-4">
      <!-- Saisie avance -->
      <section class="bg-white rounded-2xl border border-gray-200 p-4 space-y-3">
        <h2 class="text-sm font-bold text-gray-900">Enregistrer une avance</h2>
        <div class="flex flex-wrap gap-2">
          <select v-model="form.space" class="px-3 py-2 border border-gray-200 rounded-lg text-sm">
            <option value="commande">Sur commande</option>
            <option value="boutique">Boutique</option>
          </select>
          <input
            v-model.trim="form.nid"
            type="text"
            inputmode="numeric"
            placeholder="N° commande (ex : 1234)"
            class="flex-1 min-w-[10rem] px-3 py-2 border border-gray-200 rounded-lg text-sm"
            @keydown.enter.prevent="loadOrder"
          >
          <button type="button" class="px-4 py-2 rounded-lg text-sm font-semibold bg-gray-900 text-white disabled:opacity-50" :disabled="orderLoading || !form.nid" @click="loadOrder">
            <i v-if="orderLoading" class="ri-loader-4-line animate-spin"></i>
            Charger
          </button>
        </div>
        <p v-if="orderError" class="text-sm text-red-600">{{ orderError }}</p>

        <div v-if="order" class="rounded-xl bg-gray-50 p-3 space-y-3">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <p class="text-sm font-semibold text-gray-900 truncate">{{ order.client || order.title }}</p>
              <p class="text-xs text-gray-500">
                {{ order.space === 'boutique' ? 'Boutique' : 'Sur commande' }} #{{ order.nid }} · {{ statusLabel(order) }}
              </p>
              <router-link :to="`/dashboard/commande/${order.space}/${order.nid}`" class="text-xs text-blue-600">Voir la commande</router-link>
            </div>
            <div class="text-right text-xs shrink-0">
              <p class="text-sm font-black text-gray-900">{{ formatPrice(order.total) }} Ar</p>
              <p class="text-green-700 font-semibold">Avance : {{ formatPrice(order.avance) }} Ar</p>
              <p class="text-orange-600 font-bold">Reste : {{ formatPrice(order.reste) }} Ar</p>
            </div>
          </div>

          <div class="flex gap-4 text-sm">
            <label class="inline-flex items-center gap-1.5 cursor-pointer">
              <input v-model="form.mode" type="radio" value="ajouter" class="accent-blue-600"> Ajouter un paiement
            </label>
            <label class="inline-flex items-center gap-1.5 cursor-pointer">
              <input v-model="form.mode" type="radio" value="modifier" class="accent-blue-600"> Modifier l'avance totale
            </label>
          </div>
          <div class="grid sm:grid-cols-2 gap-2">
            <div>
              <label class="block text-xs font-semibold text-gray-600 mb-1">
                {{ form.mode === 'ajouter' ? 'Montant payé (Ar)' : 'Nouvelle avance totale (Ar)' }}
              </label>
              <input v-model.number="form.amount" type="number" min="0" step="1" inputmode="numeric" class="w-full px-3 py-2 border border-gray-200 rounded-lg text-sm">
            </div>
            <div>
              <label class="block text-xs font-semibold text-gray-600 mb-1">Note (optionnel)</label>
              <input v-model="form.note" type="text" placeholder="Ex : Mvola, espèces…" class="w-full px-3 py-2 border border-gray-200 rounded-lg text-sm">
            </div>
          </div>
          <p class="text-xs text-gray-600">
            Avance après enregistrement : <strong>{{ formatPrice(newAvance) }} Ar</strong>
            · Reste : <strong>{{ formatPrice(Math.max(0, order.total - newAvance)) }} Ar</strong>
          </p>
          <p v-if="formError" class="text-sm text-red-600">{{ formError }}</p>
          <button type="button" class="w-full py-2.5 rounded-xl font-bold text-white bg-green-600 hover:bg-green-700 disabled:opacity-50" :disabled="saving || !!formError" @click="save">
            <i v-if="saving" class="ri-loader-4-line animate-spin"></i>
            Enregistrer en caisse
          </button>
        </div>
        <p v-if="message" class="rounded-xl px-3 py-2 text-sm bg-green-50 text-green-700">{{ message }}</p>
      </section>

      <!-- Filtres -->
      <section class="bg-white rounded-2xl border border-gray-200 p-4 space-y-3">
        <div class="flex flex-wrap gap-2 items-end">
          <div>
            <label class="block text-[11px] font-semibold text-gray-500 mb-1">Du</label>
            <input v-model="filters.date_from" type="date" class="px-3 py-2 border border-gray-200 rounded-lg text-sm">
          </div>
          <div>
            <label class="block text-[11px] font-semibold text-gray-500 mb-1">Au</label>
            <input v-model="filters.date_to" type="date" class="px-3 py-2 border border-gray-200 rounded-lg text-sm">
          </div>
          <select v-model="filters.space" class="px-3 py-2 border border-gray-200 rounded-lg text-sm">
            <option value="">Tout</option>
            <option value="boutique">Boutique</option>
            <option value="commande">Sur commande</option>
          </select>
          <select v-model="filters.status" class="px-3 py-2 border border-gray-200 rounded-lg text-sm">
            <option value="">Tous statuts</option>
            <option v-for="(s, key) in CAISSE_STATUS" :key="key" :value="key">{{ s.label }}</option>
          </select>
          <input v-model.trim="filters.q" type="search" placeholder="N° commande, client, note…" class="flex-1 min-w-[10rem] px-3 py-2 border border-gray-200 rounded-lg text-sm" @keydown.enter.prevent="loadEntries">
          <button type="button" class="px-4 py-2 rounded-lg text-sm font-semibold bg-blue-600 text-white" @click="loadEntries">Filtrer</button>
        </div>
        <div class="flex gap-3">
          <div class="flex-1 rounded-xl bg-green-50 p-3">
            <p class="text-[11px] font-bold text-green-700 uppercase">Total encaissé</p>
            <p class="text-xl font-black text-green-800">{{ formatPrice(totalMontant) }} Ar</p>
            <p v-if="byStatus" class="text-[11px] text-gray-600 mt-1">
              Reçue {{ formatPrice(byStatus.payement_recue) }} · En cours {{ formatPrice(byStatus.en_confirmation) }}
              <template v-if="byStatus.cancel"> · Annulée {{ formatPrice(byStatus.cancel) }}</template>
            </p>
          </div>
          <div class="flex-1 rounded-xl bg-gray-50 p-3">
            <p class="text-[11px] font-bold text-gray-500 uppercase">Mouvements</p>
            <p class="text-xl font-black text-gray-900">{{ count }}</p>
          </div>
        </div>
      </section>

      <!-- Journal -->
      <div v-if="loading" class="py-12 text-center text-gray-500">Chargement…</div>
      <p v-else-if="listError" class="bg-red-50 text-red-700 rounded-xl px-4 py-3 text-sm">{{ listError }}</p>
      <p v-else-if="!rows.length" class="bg-white rounded-2xl p-6 text-center text-gray-500 border border-gray-200">Aucun mouvement de caisse sur cette période.</p>
      <div v-else class="space-y-2">
        <article v-for="row in rows" :key="row.nid" :class="['bg-white rounded-2xl border border-gray-200 p-3 flex items-start justify-between gap-3', row.status === 'cancel' ? 'opacity-60' : '']">
          <div class="min-w-0">
            <p class="text-sm font-semibold text-gray-900">
              <span :class="['text-[11px] font-bold px-2 py-0.5 rounded-full mr-1', row.type === 'modification' ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-green-700']">
                {{ row.type === 'modification' ? 'Modification' : 'Avance' }}
              </span>
              <span v-if="hasStatus" :class="['text-[11px] font-bold px-2 py-0.5 rounded-full mr-1', statusOf(row).cls]">
                {{ statusOf(row).label }}
              </span>
              <span :class="row.status === 'cancel' ? 'line-through' : ''">{{ row.order?.client || row.order?.title || 'Commande supprimée' }}</span>
            </p>
            <p class="text-xs text-gray-500 mt-1">
              {{ formatDate(row.created) }} · {{ row.author || '—' }}
              <template v-if="row.order">
                · <router-link :to="`/dashboard/commande/${row.order.space}/${row.order.nid}`" class="text-blue-600">
                  {{ row.order.space === 'boutique' ? 'Boutique' : 'Sur commande' }} #{{ row.order.nid }}
                </router-link>
              </template>
            </p>
            <p v-if="row.order?.client_contact || row.order?.client_address" class="text-xs text-gray-600 mt-1 break-words">
              <span v-if="row.order.client_contact" class="block">Téléphone · {{ row.order.client_contact }}</span>
              <span v-if="row.order.client_address" class="block whitespace-pre-line">Adresse · {{ row.order.client_address }}</span>
            </p>
            <ul v-if="row.order?.products?.length" aria-label="Articles" class="text-xs text-gray-800 mt-1 list-disc list-inside break-words">
              <li v-for="product in row.order.products" :key="product.nid">
                {{ product.title }}<template v-if="product.quantity"> × {{ product.quantity }}</template>
              </li>
            </ul>
            <p v-if="row.order?.notes" class="text-xs text-gray-600 mt-1 whitespace-pre-wrap break-words"><span class="font-semibold">Notes commande</span> · {{ row.order.notes }}</p>
            <p v-if="row.note" class="text-xs text-gray-600 mt-1 whitespace-pre-wrap break-words"><span class="font-semibold">Note caisse</span> · {{ row.note }}</p>
            <div v-if="hasStatus" class="mt-2 flex flex-wrap items-center gap-1.5">
              <template v-if="confirmCancel === row.nid">
                <span class="text-xs text-red-700">Retirer {{ formatPrice(row.montant) }} Ar de l'avance de la commande ?</span>
                <button type="button" class="px-2 py-1 rounded-lg text-xs font-bold bg-red-600 text-white disabled:opacity-50" :disabled="statusSaving" @click="changeStatus(row, 'cancel')">Oui, annuler</button>
                <button type="button" class="px-2 py-1 rounded-lg text-xs bg-gray-100" @click="confirmCancel = null">Non</button>
              </template>
              <template v-else>
                <div class="inline-flex rounded-lg bg-gray-100 p-0.5" role="group" aria-label="Statut">
                  <button
                    v-for="(s, key) in CAISSE_STATUS"
                    :key="key"
                    type="button"
                    :class="[
                      'px-2.5 py-1 rounded-md text-xs font-semibold disabled:opacity-50',
                      (row.status || 'en_confirmation') === key ? s.on : 'text-gray-600 hover:bg-white',
                    ]"
                    :aria-pressed="(row.status || 'en_confirmation') === key"
                    :disabled="statusSaving || (row.status || 'en_confirmation') === key"
                    @click="key === 'cancel' ? (confirmCancel = row.nid) : changeStatus(row, key)"
                  >
                    <i v-if="statusSaving && savingRow === row.nid && pendingStatus === key" class="ri-loader-4-line animate-spin"></i>
                    {{ s.label }}
                  </button>
                </div>
              </template>
            </div>
            <p v-if="statusMsg.nid === row.nid" :class="['text-xs mt-1', statusMsg.ok ? 'text-green-700' : 'text-red-600']">{{ statusMsg.text }}</p>
          </div>
          <div class="text-right shrink-0">
            <p :class="['text-base font-black', row.montant < 0 ? 'text-red-600' : 'text-green-700']">
              {{ row.montant > 0 ? '+' : '' }}{{ formatPrice(row.montant) }} Ar
            </p>
            <p class="text-[11px] text-gray-500">Avance totale : {{ formatPrice(row.avance_total) }} Ar</p>
            <div class="flex flex-col items-end gap-0.5 mt-1">
              <button v-if="row.order && row.status !== 'cancel'" type="button" class="text-[11px] text-blue-600 font-semibold" @click="pickOrder(row.order)">Modifier</button>
            </div>
          </div>
        </article>
        <button v-if="rows.length < count" type="button" class="w-full py-2 text-sm text-blue-600" @click="loadMore">Voir plus</button>
      </div>
    </main>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { useUIStore } from '../../stores/useUIStore';
import { getCaisseEntries, getCaisseOrder, setOrderAvance, setCaisseStatus, getApiErrorMessage } from '../../services/api';
import { getOrderLocalStatusLabel } from '../orderLocalShared';

const uiStore = useUIStore();
const route = useRoute();

const pad = (n) => String(n).padStart(2, '0');
const ymd = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const now = new Date();

const filters = ref({
  date_from: ymd(new Date(now.getFullYear(), now.getMonth(), 1)),
  date_to: ymd(now),
  space: '',
  status: '',
  q: '',
});
const rows = ref([]);
const count = ref(0);
const totalMontant = ref(0);
const page = ref(0);
const loading = ref(false);
const listError = ref('');
const byStatus = ref(null);
const hasStatus = ref(false);

const CAISSE_STATUS = {
  en_confirmation: { label: 'En cours', cls: 'bg-amber-100 text-amber-800', on: 'bg-amber-500 text-white' },
  payement_recue: { label: 'Reçue', cls: 'bg-green-100 text-green-700', on: 'bg-green-600 text-white' },
  cancel: { label: 'Annulée', cls: 'bg-red-100 text-red-700', on: 'bg-red-600 text-white' },
};
const statusOf = (row) => CAISSE_STATUS[row.status] || CAISSE_STATUS.en_confirmation;
const confirmCancel = ref(null);
const statusSaving = ref(false);
const savingRow = ref(null);
const pendingStatus = ref('');
const statusMsg = ref({ nid: null, ok: true, text: '' });

const form = ref({ space: 'commande', nid: '', mode: 'ajouter', amount: '', note: '' });
const order = ref(null);
const orderLoading = ref(false);
const orderError = ref('');
const saving = ref(false);
const message = ref('');

const COMMANDE_STATUS = {
  draft: 'Brouillon',
  avance_payer: 'Avance payée',
  en_livraison: 'En livraison',
  payer_recue: 'Payée',
  annuler: 'Annulée',
};
const statusLabel = (o) => (o.space === 'boutique' ? getOrderLocalStatusLabel(o.status) : (COMMANDE_STATUS[o.status] || o.status || '—'));

const amountNumber = computed(() => {
  const n = Number(form.value.amount);
  return Number.isFinite(n) ? n : NaN;
});
const newAvance = computed(() => {
  if (!order.value) return 0;
  const n = Number.isFinite(amountNumber.value) ? amountNumber.value : 0;
  return form.value.mode === 'ajouter' ? order.value.avance + n : n;
});
const formError = computed(() => {
  if (!order.value) return '';
  if (form.value.amount === '' || form.value.amount === null) return '';
  if (!Number.isFinite(amountNumber.value) || amountNumber.value < 0) return 'Montant invalide.';
  if (form.value.mode === 'ajouter' && amountNumber.value === 0) return 'Saisir un montant.';
  if (newAvance.value > order.value.total + 0.01) return "L'avance dépasse le total de la commande.";
  if (Math.abs(newAvance.value - order.value.avance) < 0.01) return 'Aucun changement.';
  if (order.value.status === 'annuler') return 'Commande annulée.';
  return '';
});

const formatPrice = (v) => Number(v || 0).toLocaleString('fr-FR', { maximumFractionDigits: 2 });
const formatDate = (ts) => new Date(ts * 1000).toLocaleString('fr-FR', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });

async function fetchPage(p) {
  const { data } = await getCaisseEntries({ ...filters.value, page: p, limit: 50 });
  if (data?.status === false) throw new Error(data.message || 'Erreur');
  return data;
}

async function loadEntries() {
  loading.value = true;
  listError.value = '';
  page.value = 0;
  try {
    const data = await fetchPage(0);
    rows.value = data.rows || [];
    count.value = data.count || 0;
    totalMontant.value = data.total_montant || 0;
    byStatus.value = data.total_by_status || null;
    hasStatus.value = !!data.has_status;
  } catch (e) {
    listError.value = getApiErrorMessage(e, 'Impossible de charger la caisse.');
  } finally {
    loading.value = false;
  }
}

async function loadMore() {
  try {
    const data = await fetchPage(page.value + 1);
    page.value += 1;
    rows.value = [...rows.value, ...(data.rows || [])];
  } catch (e) {
    listError.value = getApiErrorMessage(e, 'Impossible de charger la suite.');
  }
}

async function loadOrder() {
  const nid = String(form.value.nid || '').replace(/^#/, '').trim();
  if (!nid) return;
  orderLoading.value = true;
  orderError.value = '';
  message.value = '';
  order.value = null;
  try {
    const { data } = await getCaisseOrder(form.value.space, nid);
    order.value = data.order;
    form.value.amount = '';
    form.value.note = '';
    form.value.mode = data.order.avance > 0 ? 'ajouter' : 'ajouter';
  } catch (e) {
    orderError.value = getApiErrorMessage(e, 'Commande introuvable.');
  } finally {
    orderLoading.value = false;
  }
}

function pickOrder(o) {
  form.value.space = o.space;
  form.value.nid = String(o.nid);
  loadOrder();
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

async function changeStatus(row, status) {
  if (statusSaving.value) return;
  statusSaving.value = true;
  savingRow.value = row.nid;
  pendingStatus.value = status;
  try {
    const { data } = await setCaisseStatus(row.nid, status);
    confirmCancel.value = null;
    if (order.value && data.order && order.value.nid === data.order.nid) order.value = data.order;
    await loadEntries();
    statusMsg.value = { nid: row.nid, ok: true, text: data.message || 'Statut mis à jour.' };
  } catch (e) {
    statusMsg.value = { nid: row.nid, ok: false, text: getApiErrorMessage(e, 'Échec du changement de statut.') };
  } finally {
    statusSaving.value = false;
    savingRow.value = null;
    pendingStatus.value = '';
  }
}

async function save() {
  if (!order.value || formError.value || saving.value) return;
  if (form.value.amount === '' || form.value.amount === null) return;
  saving.value = true;
  try {
    const { data } = await setOrderAvance({
      space: order.value.space,
      nid: order.value.nid,
      avance: newAvance.value,
      note: form.value.note,
    });
    order.value = data.order;
    form.value.amount = '';
    form.value.note = '';
    message.value = `Avance enregistrée : ${formatPrice(data.order.avance)} Ar (reste ${formatPrice(data.order.reste)} Ar).`;
    await loadEntries();
  } catch (e) {
    orderError.value = getApiErrorMessage(e, "Échec de l'enregistrement.");
  } finally {
    saving.value = false;
  }
}

onMounted(() => {
  if (route.query.nid) {
    form.value.space = route.query.space === 'boutique' ? 'boutique' : 'commande';
    form.value.nid = String(route.query.nid);
    loadOrder();
  }
  loadEntries();
});
</script>
