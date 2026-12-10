<template>
  <div class="fixed inset-0 bg-black/50 flex items-center justify-center z-[120] p-4" @click.self="$emit('cancel')">
    <div class="bg-white rounded-3xl w-full max-w-lg max-h-[85vh] flex flex-col shadow-xl">
      <div class="p-6 pb-3 border-b border-gray-100 text-center">
        <div class="w-14 h-14 bg-amber-100 rounded-full flex items-center justify-center mx-auto mb-3">
          <i class="ri-error-warning-line text-2xl text-amber-600"></i>
        </div>
        <h3 class="text-lg font-bold text-gray-900">Commande similaire déjà enregistrée</h3>
        <p class="text-sm text-gray-500 mt-1">
          {{ matches.length > 1 ? `${matches.length} commandes récentes (48 h) ressemblent` : 'Une commande récente (48 h) ressemble' }}
          à celle-ci. Vérifiez avant d'enregistrer pour éviter un doublon.
        </p>
      </div>

      <div class="flex-1 overflow-y-auto p-4 space-y-3">
        <div v-for="m in matches" :key="m.space + m.nid" class="p-3 rounded-xl border border-gray-100 bg-gray-50">
          <div class="flex items-center gap-2 flex-wrap">
            <span :class="['px-2 py-0.5 rounded-full text-[10px] font-bold', m.space === 'boutique' ? 'bg-blue-100 text-blue-700' : 'bg-violet-100 text-violet-700']">
              {{ m.space === 'boutique' ? 'Boutique' : 'Sur commande' }}
            </span>
            <a v-if="link(m)" :href="link(m)" target="_blank" rel="noopener" class="text-sm font-bold text-blue-600 hover:underline">#{{ m.nid }}</a>
            <span v-else class="text-sm font-bold text-gray-900">#{{ m.nid }}</span>
            <span class="text-xs text-gray-500">{{ formatDate(m.created) }}</span>
            <span class="text-xs text-gray-500">· {{ m.status }}</span>
            <span class="ml-auto text-sm font-bold text-gray-900 whitespace-nowrap">{{ formatPrice(m.total) }}</span>
          </div>
          <p v-if="m.client" class="text-xs text-gray-700 mt-1"><i class="ri-user-line"></i> {{ m.client }}</p>
          <p class="text-xs text-gray-600 mt-1">{{ m.items.length ? m.items.join(' ; ') : '—' }}</p>
          <p v-if="m.avance > 0" class="text-xs text-gray-600 mt-0.5">Avance : {{ formatPrice(m.avance) }}</p>
          <p :class="['text-[11px] font-semibold mt-1', m.rank === 1 ? 'text-red-600' : 'text-amber-700']">{{ m.reason }}</p>
        </div>
      </div>

      <div class="p-4 border-t border-gray-100 grid grid-cols-2 gap-3">
        <button type="button" class="py-3 rounded-xl font-bold bg-gray-100 text-gray-800" @click="$emit('cancel')">
          Annuler
        </button>
        <button type="button" class="py-3 rounded-xl font-bold bg-gray-900 text-white" @click="$emit('confirm')">
          Enregistrer quand même
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { isAdminUser } from '../config/appContext';

defineProps({
  matches: { type: Array, default: () => [] },
});
defineEmits(['cancel', 'confirm']);

const isAdmin = isAdminUser();

function link(m) {
  if (m.space === 'commande') return `/sur-commande/order/${m.nid}`;
  return isAdmin ? `/dashboard/commande/boutique/${m.nid}` : '';
}

function formatDate(ts) {
  return new Date(ts * 1000).toLocaleString('fr-FR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
}

function formatPrice(v) {
  return `${Number(v || 0).toLocaleString('fr-FR')} Ar`;
}
</script>
