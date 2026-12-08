<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 left-0 right-0 lg:left-64 bg-white shadow-sm z-50 border-b border-sky-100">
      <div class="flex items-center justify-between px-4 py-3">
        <div class="flex items-center space-x-3">
          <button type="button" class="p-1 -ml-1 text-gray-600 cursor-pointer lg:hidden" @click="uiStore.toggleSidebar">
            <i class="ri-menu-2-line ri-lg"></i>
          </button>
          <div>
            <h1 class="text-lg font-semibold text-gray-900">Eroso Livraison</h1>
            <p class="text-[10px] text-sky-700 font-medium">Boutique et sur commande</p>
          </div>
        </div>
        <button
          type="button"
          class="w-8 h-8 flex items-center justify-center text-sky-700 bg-sky-50 rounded-lg"
          :disabled="loading"
          @click="loadCounts"
        >
          <i class="ri-refresh-line" :class="loading ? 'animate-spin' : ''"></i>
        </button>
      </div>
    </nav>

    <main class="pt-16 pb-24 px-4 lg:ml-64 max-w-3xl">
      <div class="bg-gradient-to-br from-sky-500 to-cyan-700 rounded-3xl p-6 text-white shadow-xl mb-6 mt-2">
        <div class="flex items-start space-x-4">
          <div class="w-14 h-14 rounded-2xl bg-white/15 flex items-center justify-center shrink-0">
            <i class="ri-truck-line text-3xl"></i>
          </div>
          <div>
            <h2 class="text-xl font-bold">Suivi des livraisons</h2>
            <p class="text-sky-50 text-sm mt-1 leading-relaxed">
              Commandes à envoyer, chez le livreur et livrées, pour la boutique et le sur commande.
            </p>
            <p class="text-2xl font-black mt-3 tabular-nums">{{ totalEnCours }} <span class="text-sm font-semibold">en cours de livraison</span></p>
          </div>
        </div>
      </div>

      <router-link
        to="/livraison/commandes"
        class="flex items-center justify-between w-full bg-white rounded-2xl border border-sky-200 p-4 shadow-sm mb-6 active:scale-[0.99] transition-transform"
      >
        <div class="flex items-center space-x-3">
          <div class="w-12 h-12 rounded-xl bg-sky-50 flex items-center justify-center text-sky-600">
            <i class="ri-checkbox-multiple-line text-2xl"></i>
          </div>
          <div class="text-left">
            <p class="text-sm font-bold text-gray-900">Commandes à livrer</p>
            <p class="text-xs text-gray-500">Boutique + sur commande : sélectionner et confier à un livreur</p>
          </div>
        </div>
        <i class="ri-arrow-right-s-line text-xl text-sky-400"></i>
      </router-link>

      <section v-for="type in types" :key="type.id" class="mb-6">
        <div class="flex items-center justify-between mb-2 px-1">
          <h3 class="text-sm font-bold text-gray-700 flex items-center gap-2">
            <i :class="[type.icon, type.color === 'sky' ? 'text-sky-600' : 'text-orange-600']"></i>
            {{ type.label }}
          </h3>
          <router-link :to="{ path: '/livraison/commandes', query: { space: type.id, etape: 'all' } }" class="text-xs font-semibold text-gray-500 hover:text-sky-700">
            Voir tout <i class="ri-arrow-right-s-line"></i>
          </router-link>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <router-link
            v-for="stage in type.stages"
            :key="stage.id"
            :to="{ path: '/livraison/commandes', query: { space: type.id, etape: stage.id === 'livre_np' ? 'all' : stage.id } }"
            :class="[
              'block bg-white rounded-2xl border p-4 shadow-sm active:scale-[0.99] transition-transform',
              type.color === 'sky' ? 'border-sky-100 hover:border-sky-300' : 'border-orange-100 hover:border-orange-300',
            ]"
          >
            <p class="text-[10px] font-bold uppercase tracking-wider text-gray-400">{{ stage.label }}</p>
            <p :class="['text-3xl font-black tabular-nums mt-1', type.color === 'sky' ? 'text-sky-700' : 'text-orange-700']">
              <span v-if="counts[key(type.id, stage.id)] == null" class="text-gray-300">…</span>
              <span v-else>{{ counts[key(type.id, stage.id)] }}</span>
            </p>
            <p class="text-[11px] text-gray-500 mt-1 leading-snug">{{ stage.hint }}</p>
          </router-link>
        </div>
      </section>

      <p v-if="error" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
        Impossible de charger certains compteurs.
      </p>
    </main>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { useUIStore } from '../../stores/useUIStore';
import { getOrderLocalList, getOrderCommandeList } from '../../services/api';
import { LIVRAISON_TYPES, statusFilterParams } from './livraisonShared';

const uiStore = useUIStore();
const types = Object.values(LIVRAISON_TYPES);
const counts = ref({});
const loading = ref(false);
const error = ref(false);

const key = (typeId, stageId) => `${typeId}:${stageId}`;

const totalEnCours = computed(() => {
  const a = counts.value[key('boutique', 'en_cours')] || 0;
  const b = counts.value[key('commande', 'en_cours')] || 0;
  return a + b;
});

async function countFor(type, stage) {
  const params = `offset=1&pager=0${statusFilterParams(type, stage.status)}`;
  const fn = type.id === 'boutique' ? getOrderLocalList : getOrderCommandeList;
  const res = await fn(params);
  const rows = res.data?.rows;
  if (res.data?.total != null) return Number(res.data.total);
  return Array.isArray(rows) ? rows.length : 0;
}

async function loadCounts() {
  loading.value = true;
  error.value = false;
  const jobs = [];
  types.forEach((type) => {
    type.stages.forEach((stage) => {
      jobs.push(
        countFor(type, stage)
          .then((n) => { counts.value = { ...counts.value, [key(type.id, stage.id)]: n }; })
          .catch((e) => { console.error('livraison count', type.id, stage.id, e); error.value = true; }),
      );
    });
  });
  await Promise.all(jobs);
  loading.value = false;
}

onMounted(loadCounts);
</script>
