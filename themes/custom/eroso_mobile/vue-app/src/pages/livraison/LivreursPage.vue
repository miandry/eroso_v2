<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 left-0 right-0 lg:left-64 bg-white shadow-sm z-40 border-b border-sky-100">
      <div class="flex items-center justify-between gap-2 px-4 py-3">
        <div class="flex items-center gap-2 min-w-0">
          <button type="button" class="p-1 -ml-1 text-gray-600 cursor-pointer lg:hidden" @click="uiStore.toggleSidebar">
            <i class="ri-menu-2-line ri-lg"></i>
          </button>
          <h1 class="text-lg font-semibold text-gray-900 truncate">Livreurs <span class="text-gray-400">({{ rows.length }})</span></h1>
        </div>
        <div class="flex items-center gap-2">
          <button
            type="button"
            class="p-2 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-50"
            :disabled="loading"
            title="Actualiser"
            @click="load"
          >
            <i :class="['ri-refresh-line text-lg', loading ? 'animate-spin' : '']"></i>
          </button>
          <button
            v-if="canEdit"
            type="button"
            class="flex items-center gap-1 bg-sky-600 text-white px-3 py-2 rounded-lg hover:bg-sky-700 text-sm font-semibold"
            @click="openForm(null)"
          >
            <i class="ri-user-add-line"></i>
            <span>Nouveau livreur</span>
          </button>
        </div>
      </div>
    </nav>

    <main class="pt-20 pb-24 px-4 lg:ml-64 max-w-3xl">
      <div class="relative mb-3">
        <i class="ri-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
        <input
          v-model="search"
          type="search"
          placeholder="Nom ou téléphone…"
          class="w-full pl-9 pr-4 py-2.5 border border-gray-200 rounded-xl text-base sm:text-sm bg-white focus:outline-none focus:ring-2 focus:ring-sky-200"
        />
      </div>
      <label class="flex items-center gap-2 text-xs text-gray-600 mb-3 cursor-pointer">
        <input v-model="showInactive" type="checkbox" class="accent-sky-600" /> Afficher les livreurs inactifs
      </label>

      <div v-if="error" class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-3 text-sm mb-3">{{ error }}</div>
      <div v-if="loading && !rows.length" class="py-12 text-center text-gray-400"><i class="ri-loader-4-line animate-spin text-3xl"></i></div>
      <p v-else-if="!filtered.length && !error" class="py-12 text-center text-sm text-gray-400">
        Aucun livreur. Ajoutez-en un avec « Nouveau livreur ».
      </p>

      <div class="space-y-3">
        <article
          v-for="l in filtered"
          :key="l.nid"
          :class="['bg-white border rounded-2xl shadow-sm p-4 cursor-pointer hover:border-sky-300', l.actif ? 'border-gray-100' : 'border-gray-100 opacity-60']"
          @click="router.push(`/livraison/livreurs/${l.nid}`)"
        >
          <div class="flex items-start justify-between gap-3">
            <div class="flex items-center gap-3 min-w-0">
              <div class="w-11 h-11 rounded-full bg-sky-100 text-sky-700 flex items-center justify-center font-bold shrink-0">
                {{ l.nom.charAt(0).toUpperCase() }}
              </div>
              <div class="min-w-0">
                <p class="text-sm font-bold text-gray-900 truncate">
                  {{ l.nom }}
                  <span v-if="!l.actif" class="ml-1 text-[10px] font-semibold text-gray-500 bg-gray-100 px-1.5 py-0.5 rounded">Inactif</span>
                </p>
                <p v-if="l.telephone" class="text-xs text-gray-600">
                  <i class="ri-phone-line text-gray-400"></i>
                  <a :href="`tel:${l.telephone}`" class="hover:underline" @click.stop>{{ l.telephone }}</a>
                </p>
              </div>
            </div>
            <button
              v-if="canEdit"
              type="button"
              class="p-2 rounded-lg text-gray-400 hover:bg-gray-100 hover:text-sky-700 shrink-0"
              title="Modifier"
              @click.stop="openForm(l)"
            >
              <i class="ri-edit-line"></i>
            </button>
          </div>
          <div class="grid grid-cols-3 gap-2 mt-3 text-center">
            <div class="bg-sky-50 rounded-xl py-2">
              <p class="text-lg font-black text-sky-700 tabular-nums">{{ l.en_cours_commandes }}</p>
              <p class="text-[10px] text-gray-500 leading-tight">commande(s) chez lui</p>
            </div>
            <div class="bg-amber-50 rounded-xl py-2">
              <p class="text-sm font-black text-amber-700 tabular-nums pt-1">{{ formatPrice(l.en_cours_montant) }}</p>
              <p class="text-[10px] text-gray-500 leading-tight">Ar à encaisser</p>
            </div>
            <div class="bg-gray-50 rounded-xl py-2">
              <p class="text-lg font-black text-gray-700 tabular-nums">{{ l.colis_total }}</p>
              <p class="text-[10px] text-gray-500 leading-tight">colis · {{ l.livraisons }} livraison(s)</p>
            </div>
          </div>
        </article>
      </div>
    </main>

    <LivreurFormModal v-if="formOpen" :livreur="editing" @close="formOpen = false" @saved="onSaved" />
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useUIStore } from '../../stores/useUIStore';
import { getLivreurs } from '../../services/api';
import { getUserRoles } from './livraisonShared';
import LivreurFormModal from './LivreurFormModal.vue';

const router = useRouter();
const uiStore = useUIStore();
const roles = getUserRoles();
const canEdit = roles.includes('administrator') || roles.includes('content_editor');

const rows = ref([]);
const loading = ref(false);
const error = ref('');
const search = ref('');
const showInactive = ref(false);
const formOpen = ref(false);
const editing = ref(null);

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase();
  return rows.value.filter((l) => {
    if (!showInactive.value && !l.actif) return false;
    if (!q) return true;
    return l.nom.toLowerCase().includes(q) || (l.telephone || '').toLowerCase().includes(q);
  });
});

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const res = await getLivreurs();
    rows.value = Array.isArray(res.data?.rows) ? res.data.rows : [];
  } catch (e) {
    error.value = e?.response?.data?.message || 'Impossible de charger les livreurs.';
  } finally {
    loading.value = false;
  }
}

function openForm(l) {
  editing.value = l;
  formOpen.value = true;
}

function onSaved() {
  formOpen.value = false;
  load();
}

function formatPrice(v) {
  return Math.round(Number(v) || 0).toLocaleString('fr-FR');
}

onMounted(load);
</script>
