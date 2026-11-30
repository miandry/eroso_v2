<template>
  <div class="fixed inset-0 bg-black/50 flex items-center justify-center z-[100] p-4">
    <div class="bg-white rounded-3xl w-full max-w-md shadow-xl p-6 space-y-5">
      <div class="text-center">
        <div
          class="w-14 h-14 rounded-full flex items-center justify-center mx-auto mb-3"
          :class="suggestion ? 'bg-violet-100' : 'bg-red-100'"
        >
          <i :class="suggestion ? 'ri-sparkling-2-line text-violet-600' : 'ri-error-warning-line text-red-600'" class="text-2xl"></i>
        </div>
        <h3 class="text-lg font-bold text-gray-900">
          {{ suggestion ? 'Suggestions IA' : 'Analyse IA indisponible' }}
        </h3>
        <p v-if="!suggestion" class="text-sm text-gray-500 mt-1">{{ error }}</p>
        <p v-else class="text-sm text-gray-500 mt-1">L'IA a analysé la photo. Appliquer ces valeurs ?</p>
      </div>

      <dl v-if="suggestion" class="space-y-2 text-sm">
        <div v-if="suggestion.name" class="rounded-xl bg-violet-50/60 border border-violet-100 px-3 py-2">
          <dt class="text-[10px] font-semibold uppercase text-violet-600">Nom</dt>
          <dd class="font-medium text-gray-900">{{ suggestion.name }}</dd>
        </div>
        <div v-if="suggestion.category" class="rounded-xl bg-violet-50/60 border border-violet-100 px-3 py-2">
          <dt class="text-[10px] font-semibold uppercase text-violet-600">Catégorie</dt>
          <dd class="font-medium text-gray-900">{{ suggestion.category }}</dd>
        </div>
        <div v-if="suggestion.ref" class="rounded-xl bg-violet-50/60 border border-violet-100 px-3 py-2">
          <dt class="text-[10px] font-semibold uppercase text-violet-600">Référence / SKU</dt>
          <dd class="font-medium text-gray-900">{{ suggestion.ref }}</dd>
        </div>
      </dl>

      <div class="space-y-2">
        <template v-if="suggestion">
          <button type="button" class="w-full py-3 rounded-xl font-bold bg-violet-600 text-white hover:bg-violet-700" @click="emit('accept')">
            Appliquer les suggestions
          </button>
          <button type="button" class="w-full py-3 rounded-xl font-bold bg-gray-100 text-gray-700 hover:bg-gray-200" @click="emit('close')">
            Ignorer
          </button>
        </template>
        <template v-else>
          <button
            type="button"
            class="w-full py-3 rounded-xl font-bold bg-violet-600 text-white hover:bg-violet-700 flex items-center justify-center gap-2 disabled:opacity-50"
            :disabled="analyzing"
            @click="emit('retry')"
          >
            <i v-if="analyzing" class="ri-loader-4-line animate-spin"></i>
            <span>Réessayer l'analyse IA</span>
          </button>
          <button
            v-for="provider in alternativeProviders"
            :key="provider.id"
            type="button"
            class="w-full py-3 rounded-xl font-bold border-2 border-violet-200 text-violet-700 bg-white hover:bg-violet-50 flex items-center justify-center gap-2 disabled:opacity-50"
            :disabled="analyzing || Boolean(switchingProvider)"
            @click="retryWithProvider(provider.id)"
          >
            <i :class="switchingProvider === provider.id ? 'ri-loader-4-line animate-spin' : 'ri-swap-line'"></i>
            <span>Réessayer avec {{ provider.label }}</span>
          </button>
          <p v-if="providerSwitchError" class="text-xs text-red-600 text-center">{{ providerSwitchError }}</p>
          <button type="button" class="w-full py-3 rounded-xl font-bold bg-gray-100 text-gray-700 hover:bg-gray-200" @click="emit('close')">
            Continuer sans IA
          </button>
          <router-link to="/settings" class="block text-center text-xs font-semibold text-indigo-600 hover:underline">
            Changer de fournisseur dans Réglages IA
          </router-link>
        </template>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { getAiSettings, saveAiSettings, getApiErrorMessage } from '../services/api';

const props = defineProps({
  suggestion: { type: Object, default: null },
  error: { type: String, default: '' },
  analyzing: { type: Boolean, default: false },
});

const emit = defineEmits(['accept', 'close', 'retry']);

const aiProviders = ref([]);
const activeProvider = ref('');
const switchingProvider = ref('');
const providerSwitchError = ref('');

const alternativeProviders = computed(() =>
  aiProviders.value.filter((p) => p.configured && p.id !== activeProvider.value),
);

const loadAiProviders = async () => {
  try {
    const res = await getAiSettings();
    const data = res?.data || {};
    activeProvider.value = data.ai_provider || '';
    aiProviders.value = data.status && !data.locked_by_settings && Array.isArray(data.providers)
      ? data.providers
      : [];
  } catch {
    aiProviders.value = [];
  }
};

const retryWithProvider = async (providerId) => {
  switchingProvider.value = providerId;
  providerSwitchError.value = '';
  try {
    const res = await saveAiSettings(providerId);
    if (!res?.data?.status) {
      providerSwitchError.value = res?.data?.message || 'Impossible de changer de fournisseur IA.';
      return;
    }
    activeProvider.value = res.data.ai_provider || providerId;
  } catch (e) {
    providerSwitchError.value = getApiErrorMessage(e, 'Impossible de changer de fournisseur IA.');
    return;
  } finally {
    switchingProvider.value = '';
  }
  emit('retry');
};

onMounted(() => {
  if (!props.suggestion) {
    loadAiProviders();
  }
});
</script>
