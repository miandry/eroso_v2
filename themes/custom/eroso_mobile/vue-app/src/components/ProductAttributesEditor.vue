<template>
  <div class="space-y-3">
    <div class="flex items-center justify-between">
      <label class="block text-sm font-medium text-gray-700">Attributs</label>
      <span class="text-[10px] text-gray-400">Couleurs, modèles, pointures, tailles…</span>
    </div>

    <div v-if="!rows.length" class="text-xs text-gray-500 bg-gray-50 rounded-xl px-3 py-3">
      Aucun attribut. Ajoutez-en un ci-dessous.
    </div>

    <div
      v-for="(attr, i) in rows"
      :key="i"
      class="border border-gray-200 rounded-xl p-3 space-y-2 bg-white"
    >
      <div class="flex items-center gap-2">
        <input
          v-model="attr.name"
          type="text"
          list="product-attribute-presets"
          class="flex-1 px-3 py-2 border border-gray-300 rounded-lg text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-blue-600"
          placeholder="Nom (ex : Couleur)"
          @input="emitChange"
        >
        <button
          type="button"
          class="w-9 h-9 flex items-center justify-center rounded-lg text-red-500 bg-red-50 hover:bg-red-100"
          title="Supprimer l'attribut"
          @click="removeRow(i)"
        >
          <i class="ri-delete-bin-line"></i>
        </button>
      </div>

      <div v-if="attr.values.length" class="space-y-1.5">
        <div class="grid grid-cols-[1fr_6.5rem_4.5rem_1.75rem] gap-1.5 px-1 text-[10px] font-semibold text-gray-400 uppercase">
          <span>Valeur</span>
          <span>Prix (Ar)</span>
          <span>Qté</span>
          <span></span>
        </div>
        <div
          v-for="(val, j) in attr.values"
          :key="val"
          class="grid grid-cols-[1fr_6.5rem_4.5rem_1.75rem] gap-1.5 items-center"
        >
          <span class="truncate px-2.5 py-1.5 rounded-lg bg-blue-50 text-blue-700 text-xs font-semibold">{{ val }}</span>
          <input
            v-model="attr.details[val].price"
            type="number"
            min="0"
            step="1"
            class="w-full px-2 py-1.5 border border-gray-200 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-blue-600"
            placeholder="Prix produit"
            @input="emitChange"
          >
          <input
            v-model="attr.details[val].stock"
            type="number"
            min="0"
            step="1"
            class="w-full px-2 py-1.5 border border-gray-200 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-blue-600"
            placeholder="—"
            @input="emitChange"
          >
          <button
            type="button"
            class="w-7 h-7 flex items-center justify-center rounded-full text-gray-400 hover:bg-red-50 hover:text-red-500"
            title="Retirer la valeur"
            @click="removeValue(i, j)"
          >
            <i class="ri-close-line"></i>
          </button>
        </div>
        <p class="text-[10px] text-gray-400 px-1">Prix et quantité facultatifs : laissez vide pour garder ceux du produit.</p>
      </div>

      <div class="flex gap-2">
        <input
          v-model="drafts[i]"
          type="text"
          class="flex-1 px-3 py-2 border border-gray-200 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-600"
          placeholder="Valeur puis Entrée (ex : Rouge, Noir, 42)"
          @keydown.enter.prevent="addValues(i)"
          @blur="addValues(i)"
        >
        <button
          type="button"
          class="px-3 py-2 rounded-lg text-sm font-semibold bg-gray-100 text-gray-700 hover:bg-gray-200"
          @click="addValues(i)"
        >
          Ajouter
        </button>
      </div>
    </div>

    <div class="flex flex-wrap gap-1.5">
      <button
        v-for="p in availablePresets"
        :key="p"
        type="button"
        class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-semibold border border-dashed border-gray-300 text-gray-600 hover:bg-gray-50"
        @click="addRow(p)"
      >
        <i class="ri-add-line"></i>{{ p }}
      </button>
      <button
        type="button"
        class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-semibold border border-dashed border-blue-300 text-blue-600 hover:bg-blue-50"
        @click="addRow('')"
      >
        <i class="ri-add-line"></i>Autre attribut
      </button>
    </div>

    <datalist id="product-attribute-presets">
      <option v-for="p in ATTRIBUTE_PRESETS" :key="p" :value="p" />
    </datalist>
  </div>
</template>

<script setup>
import { ref, computed, watch } from 'vue';
import { ATTRIBUTE_PRESETS, parseProductAttributes } from '../utils/productAttributes';

const props = defineProps({
  modelValue: { type: Array, default: () => [] },
});
const emit = defineEmits(['update:modelValue']);

const rows = ref([]);
const drafts = ref([]);

const emptyDetail = (d) => ({
  price: d?.price ?? '',
  stock: d?.stock ?? '',
});

const sync = (list) => {
  rows.value = parseProductAttributes(list).map((a) => {
    const details = {};
    a.values.forEach((v) => {
      details[v] = emptyDetail(a.details?.[v]);
    });
    return { name: a.name, values: [...a.values], details };
  });
  drafts.value = rows.value.map(() => '');
};

watch(
  () => props.modelValue,
  (val) => {
    // Évite de réinitialiser pendant la saisie (même contenu).
    if (val === rows.value) return;
    sync(val);
  },
  { immediate: true }
);

const emitChange = () => emit('update:modelValue', rows.value);

const availablePresets = computed(() => {
  const used = new Set(rows.value.map((r) => (r.name || '').trim().toLowerCase()));
  return ATTRIBUTE_PRESETS.filter((p) => !used.has(p.toLowerCase()));
});

const addRow = (name) => {
  rows.value.push({ name, values: [], details: {} });
  drafts.value.push('');
  emitChange();
};

const removeRow = (i) => {
  rows.value.splice(i, 1);
  drafts.value.splice(i, 1);
  emitChange();
};

const addValues = (i) => {
  const raw = (drafts.value[i] || '').trim();
  if (!raw) return;
  const row = rows.value[i];
  const existing = new Set(row.values.map((v) => v.toLowerCase()));
  raw
    .split(/[,;\n]+/)
    .map((v) => v.trim())
    .filter(Boolean)
    .forEach((v) => {
      if (!existing.has(v.toLowerCase())) {
        existing.add(v.toLowerCase());
        row.values.push(v);
        row.details[v] = emptyDetail();
      }
    });
  drafts.value[i] = '';
  emitChange();
};

const removeValue = (i, j) => {
  const row = rows.value[i];
  const [removed] = row.values.splice(j, 1);
  delete row.details[removed];
  emitChange();
};
</script>
