<!-- components/TodoList.vue: a filterable list with a slot per item. -->
<template>
  <section class="todos" :class="{ empty: items.length === 0 }">
    <h2 v-if="title">{{ title.toUpperCase() }} ({{ remaining }} left)</h2>
    <input v-model.trim="query" placeholder="Filter&hellip;" @keyup.enter="add(query)">

    <ul>
      <li v-for="(item, index) in visible" :key="item.id" v-bind:data-index="index">
        <slot name="item" v-bind="item">{{ item.label }}</slot>
        <button type="button" @click="remove(item.id)" :disabled="item.locked">&times;</button>
      </li>
    </ul>

    <MyFooter v-else #default="{ total }">Showing {{ visible.length }} of {{ total }}</MyFooter>
  </section>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue';

interface Item { id: number; label: string; locked?: boolean }

const props = defineProps<{ title?: string; items: Item[] }>();
const query = ref('');
const visible = computed(() => props.items.filter((i) => i.label.includes(query.value)));
const remaining = computed(() => visible.value.length);

function add(label: string): void {
  if (label !== '') emit('add', label);
}
</script>

<style scoped lang="scss">
$accent: #42b883;

.todos {
  border: 1px solid $accent;
  &.empty { opacity: 0.5; }
}
</style>
