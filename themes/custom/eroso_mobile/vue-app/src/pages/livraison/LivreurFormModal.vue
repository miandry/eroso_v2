<template>
  <div class="fixed inset-0 z-[60] bg-black/40 flex items-end sm:items-center justify-center" @click.self="close">
    <div class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl shadow-xl max-h-[90vh] overflow-y-auto">
      <div class="flex items-center justify-between px-5 pt-4 pb-2">
        <h2 class="text-base font-bold text-gray-900">{{ livreur?.nid ? 'Modifier le livreur' : 'Nouveau livreur' }}</h2>
        <button type="button" class="p-1 text-gray-400 hover:text-gray-600" :disabled="saving" @click="close">
          <i class="ri-close-line text-xl"></i>
        </button>
      </div>
      <div class="px-5 py-3 space-y-4">
        <label class="block">
          <span class="text-xs font-semibold text-gray-600">Nom du livreur *</span>
          <input v-model="form.nom" type="text" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2.5 text-base sm:text-sm" />
        </label>
        <label class="block">
          <span class="text-xs font-semibold text-gray-600">Téléphone</span>
          <input v-model="form.telephone" type="tel" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2.5 text-base sm:text-sm" />
        </label>
        <label class="block">
          <span class="text-xs font-semibold text-gray-600">Notes</span>
          <textarea v-model="form.notes" rows="3" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2 text-base sm:text-sm"></textarea>
        </label>
        <label class="flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
          <input v-model="form.actif" type="checkbox" class="w-4 h-4 accent-sky-600" />
          Actif (proposé dans le formulaire de livraison)
        </label>
        <div v-if="error" class="bg-red-50 border border-red-200 text-red-700 rounded-lg p-2 text-xs">{{ error }}</div>
      </div>
      <div class="px-5 pb-5 pt-2 flex gap-2">
        <button type="button" class="flex-1 px-4 py-2.5 rounded-lg border border-gray-200 text-sm font-semibold text-gray-700" :disabled="saving" @click="close">
          Annuler
        </button>
        <button
          type="button"
          class="flex-1 px-4 py-2.5 rounded-lg bg-sky-600 text-white text-sm font-semibold hover:bg-sky-700 disabled:opacity-50"
          :disabled="saving || !form.nom.trim()"
          @click="save"
        >
          <i v-if="saving" class="ri-loader-4-line animate-spin mr-1"></i>
          Enregistrer
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { reactive, ref } from 'vue';
import { saveLivreur } from '../../services/api';

const props = defineProps({ livreur: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved']);

const form = reactive({
  nom: props.livreur?.nom || '',
  telephone: props.livreur?.telephone || '',
  notes: props.livreur?.notes || '',
  actif: props.livreur ? props.livreur.actif !== false : true,
});
const saving = ref(false);
const error = ref('');

function close() {
  if (!saving.value) emit('close');
}

async function save() {
  if (saving.value || !form.nom.trim()) return;
  saving.value = true;
  error.value = '';
  try {
    const res = await saveLivreur({
      nid: props.livreur?.nid || undefined,
      nom: form.nom.trim(),
      telephone: form.telephone.trim(),
      notes: form.notes.trim(),
      actif: form.actif,
    });
    if (!res.data?.status) throw new Error(res.data?.message || "Erreur à l'enregistrement.");
    emit('saved', res.data.livreur);
  } catch (e) {
    error.value = e?.response?.data?.message || e?.message || "Erreur à l'enregistrement.";
  } finally {
    saving.value = false;
  }
}
</script>
