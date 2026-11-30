<script setup>
import { ChevronDown, ChevronUp } from 'lucide-vue-next';

const props = defineProps({
    modelValue: { type: String, default: 'desc' },
});

const emit = defineEmits(['toggle']);
</script>

<template>
    <button
        type="button"
        class="ml-1 inline-flex shrink-0 flex-col leading-none transition-colors hover:opacity-80"
        :title="modelValue === 'asc' ? '按日期排序：最早优先，点击切换为最新优先' : '按日期排序：最新优先，点击切换为最早优先'"
        @click.stop="emit('toggle')"
    >
        <ChevronUp class="h-3.5 w-3.5" :class="modelValue === 'asc' ? 'text-brand-600' : 'text-slate-300'" />
        <ChevronDown class="-mt-1.5 h-3.5 w-3.5" :class="modelValue === 'desc' ? 'text-brand-600' : 'text-slate-300'" />
    </button>
</template>
