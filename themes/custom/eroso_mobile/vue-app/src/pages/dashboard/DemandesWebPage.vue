<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 w-full bg-white shadow-sm z-40 lg:ml-64">
      <div class="flex items-center gap-3 px-4 py-3">
        <button @click="uiStore.toggleSidebar" class="p-1 -ml-1 text-gray-600 cursor-pointer lg:hidden">
          <i class="ri-menu-2-line ri-lg"></i>
        </button>
        <h1 class="text-lg font-semibold text-gray-900">Demandes web</h1>
        <span class="text-xs font-semibold bg-amber-100 text-amber-800 px-2 py-0.5 rounded-full">{{ rows.length }}</span>
        <button type="button" class="ml-auto text-sm text-blue-600" @click="load"><i class="ri-refresh-line"></i> Actualiser</button>
      </div>
    </nav>

    <main class="pt-16 pb-24 px-4 lg:ml-64 max-w-3xl space-y-3">
      <p class="text-sm text-gray-600">
        Achats envoyés depuis la page publique <a href="/trouver" target="_blank" class="text-blue-600">/trouver</a>.
        Appelez le client, puis confirmez. Boutique : le stock sort à la confirmation. Sur commande : la commande passe en brouillon.
      </p>
      <p v-if="message" :class="['rounded-xl px-4 py-2 text-sm', messageError ? 'bg-red-50 text-red-700' : 'bg-green-50 text-green-700']">{{ message }}</p>
      <div v-if="loading" class="py-16 text-center text-gray-500">Chargement…</div>
      <p v-else-if="!rows.length" class="bg-white rounded-2xl p-6 text-center text-gray-500 border border-gray-200">Aucune demande en attente.</p>

      <article v-for="row in rows" :key="row.space + row.nid" class="bg-white rounded-2xl border border-gray-200 p-4 space-y-2">
        <div class="flex items-start justify-between gap-3">
          <div>
            <p class="font-semibold text-gray-900">{{ row.items.join(', ') || row.title }}</p>
            <p class="text-xs text-gray-500">
              <span :class="['font-semibold px-2 py-0.5 rounded-full mr-1', row.space === 'boutique' ? 'bg-blue-100 text-blue-700' : 'bg-violet-100 text-violet-700']">
                {{ row.space === 'boutique' ? 'Boutique' : 'Sur commande' }}
              </span>
              #{{ row.nid }} · {{ formatDate(row.created) }}
            </p>
          </div>
          <router-link :to="`/dashboard/commande/${row.space}/${row.nid}`" class="text-xs text-blue-600 shrink-0">Détails</router-link>
        </div>
        <pre class="whitespace-pre-wrap font-sans text-sm text-gray-700 bg-gray-50 rounded-xl p-3">{{ row.info }}</pre>
        <div class="flex gap-2">
          <button type="button" :disabled="busy === row.nid" class="flex-1 rounded-xl bg-green-600 text-white font-semibold py-2 text-sm disabled:opacity-50" @click="act(row, 'confirm')">
            <i class="ri-check-line"></i> Confirmer
          </button>
          <button type="button" :disabled="busy === row.nid" class="rounded-xl border border-red-200 text-red-600 font-semibold px-4 py-2 text-sm disabled:opacity-50" @click="act(row, 'cancel')">
            Annuler
          </button>
        </div>
      </article>
    </main>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { useUIStore } from '../../stores/useUIStore';
import { getDemandesWeb, demandeWebAction, getApiErrorMessage } from '../../services/api';

const uiStore = useUIStore();
const rows = ref([]);
const loading = ref(true);
const busy = ref(null);
const message = ref('');
const messageError = ref(false);

function formatDate(ts) {
  return new Date(ts * 1000).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' });
}

async function load() {
  loading.value = true;
  try {
    const { data } = await getDemandesWeb();
    rows.value = data.rows || [];
  } catch (e) {
    message.value = getApiErrorMessage(e, 'Chargement impossible.');
    messageError.value = true;
  } finally {
    loading.value = false;
  }
}

async function act(row, action) {
  busy.value = row.nid;
  try {
    const { data } = await demandeWebAction(row.space, row.nid, action);
    message.value = data.message;
    messageError.value = false;
    rows.value = rows.value.filter((r) => !(r.nid === row.nid && r.space === row.space));
  } catch (e) {
    message.value = getApiErrorMessage(e, 'Action impossible.');
    messageError.value = true;
  } finally {
    busy.value = null;
  }
}

onMounted(load);
</script>
