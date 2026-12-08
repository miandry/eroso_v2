<template>
  <div class="fixed inset-0 bg-black/50 flex items-center justify-center z-[120] p-4" @click.self="$emit('close')">
    <div class="bg-white rounded-3xl w-full max-w-md max-h-[85vh] flex flex-col shadow-xl">
      <div class="p-6 pb-3 border-b border-gray-100 text-center">
        <div class="w-14 h-14 bg-red-100 rounded-full flex items-center justify-center mx-auto mb-3">
          <i class="ri-file-copy-2-line text-2xl text-red-600"></i>
        </div>
        <h3 class="text-lg font-bold text-gray-900">Produit déjà existant</h3>
        <p class="text-sm text-gray-500 mt-1">
          « {{ name }} » existe déjà. Création bloquée pour éviter un doublon.
        </p>
      </div>
      <div class="flex-1 overflow-y-auto p-4 space-y-3">
        <div v-for="item in items" :key="item.bundle + item.nid" class="flex items-center gap-3 p-3 rounded-xl border border-gray-100 bg-gray-50">
          <img :src="thumb(item)" :alt="item.title" class="w-14 h-14 rounded-lg object-cover bg-white shrink-0">
          <div class="flex-1 min-w-0">
            <p class="text-sm font-bold text-gray-900 truncate">{{ item.title }}</p>
            <p class="text-xs text-gray-500">Réf : {{ item.field_sku || 'N/A' }}</p>
            <span :class="['inline-block mt-1 px-2 py-0.5 rounded-full text-[10px] font-bold', item.bundle === 'product' ? 'bg-blue-100 text-blue-700' : 'bg-indigo-100 text-indigo-700']">
              {{ item.bundle === 'product' ? 'Boutique' : 'Sur commande' }}
            </span>
          </div>
          <router-link :to="link(item)" class="shrink-0 text-xs font-semibold text-blue-600 hover:underline" @click="$emit('close')">
            Voir
          </router-link>
        </div>
      </div>
      <div class="p-4 border-t border-gray-100">
        <button type="button" class="w-full py-3 rounded-xl font-bold bg-gray-900 text-white" @click="$emit('close')">
          Modifier le nom
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { proxyImage } from '../services/image';

defineProps({
  name: { type: String, default: '' },
  items: { type: Array, default: () => [] },
});
defineEmits(['close']);

const link = (item) => (item.bundle === 'product' ? `/product/${item.nid}` : `/sur-commande/product/${item.nid}`);
const thumb = (p) => {
  const url = p?.field_media_image?.image?.url || p?.field_images?.[0]?.image?.url
    || 'https://readdy.ai/api/search-image?query=icon%2C%20generic%20product';
  return proxyImage(url, { w: 120, h: 120, fit: 'cover' });
};
</script>
