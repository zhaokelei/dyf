<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { Check, ChevronDown, Search, X } from 'lucide-vue-next';

const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    users: { type: Array, default: () => [] },
    placeholder: { type: String, default: '搜索姓名或学号，可多选' },
    disabled: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'change']);

const open = ref(false);
const keyword = ref('');
const root = ref(null);
const searchInput = ref(null);

const selectedIds = computed(() => props.modelValue.map((id) => String(id)));
const selectedUsers = computed(() => props.users.filter((user) => selectedIds.value.includes(String(user.id))));

const filtered = computed(() => {
    const value = keyword.value.trim().toLowerCase();

    if (!value) {
        return props.users;
    }

    return props.users.filter((user) =>
        [user.name, user.student_id, user.class_name]
            .filter(Boolean)
            .some((field) => String(field).toLowerCase().includes(value)),
    );
});

const filteredAllSelected = computed(
    () => filtered.value.length > 0 && filtered.value.every((user) => selectedIds.value.includes(String(user.id))),
);

function subtitle(user) {
    return [user.student_id, user.class_name].filter(Boolean).join(' · ');
}

function isSelected(user) {
    return selectedIds.value.includes(String(user.id));
}

function toggle(user) {
    const next = isSelected(user)
        ? props.modelValue.filter((id) => String(id) !== String(user.id))
        : [...props.modelValue, user.id];

    emit('update:modelValue', next);
    emit('change', next);
}

function toggleAll() {
    const visibleIds = filtered.value.map((user) => user.id);
    let next;

    if (filteredAllSelected.value) {
        next = props.modelValue.filter((id) => !visibleIds.some((visible) => String(visible) === String(id)));
    } else {
        const merged = [...props.modelValue];

        visibleIds.forEach((id) => {
            if (!merged.some((value) => String(value) === String(id))) {
                merged.push(id);
            }
        });

        next = merged;
    }

    emit('update:modelValue', next);
    emit('change', next);
}

function remove(id) {
    const next = props.modelValue.filter((value) => String(value) !== String(id));
    emit('update:modelValue', next);
    emit('change', next);
}

function clear() {
    emit('update:modelValue', []);
    emit('change', []);
}

async function toggleOpen() {
    if (props.disabled) {
        return;
    }

    open.value = !open.value;

    if (open.value) {
        keyword.value = '';
        await nextTick();
        searchInput.value?.focus();
    }
}

function onClickOutside(event) {
    if (open.value && root.value && !root.value.contains(event.target)) {
        open.value = false;
    }
}

onMounted(() => document.addEventListener('mousedown', onClickOutside));
onBeforeUnmount(() => document.removeEventListener('mousedown', onClickOutside));
</script>

<template>
    <div ref="root" class="relative">
        <button
            type="button"
            :disabled="disabled"
            class="input flex w-full items-center justify-between gap-2 text-left disabled:cursor-not-allowed disabled:opacity-60"
            @click="toggleOpen"
        >
            <span v-if="selectedUsers.length" class="min-w-0 truncate">
                已选 <strong class="text-slate-800">{{ selectedUsers.length }}</strong> 人
                <span class="text-slate-400">· {{ selectedUsers.slice(0, 3).map((user) => user.name).join('、') }}{{ selectedUsers.length > 3 ? ' 等' : '' }}</span>
            </span>
            <span v-else class="truncate text-slate-400">{{ placeholder }}</span>
            <span class="flex shrink-0 items-center gap-1">
                <X v-if="selectedUsers.length && !disabled" class="h-4 w-4 text-slate-400 hover:text-rose-500" @click.stop="clear" />
                <ChevronDown :class="['h-4 w-4 text-slate-400 transition', open ? 'rotate-180' : '']" />
            </span>
        </button>

        <div v-if="selectedUsers.length" class="mt-2 flex flex-wrap gap-1.5">
            <span
                v-for="user in selectedUsers"
                :key="user.id"
                class="inline-flex items-center gap-1 rounded-full bg-brand-50 px-2 py-0.5 text-xs text-brand-700"
            >
                {{ user.name }}
                <button type="button" class="text-brand-500 hover:text-rose-600" @click="remove(user.id)">
                    <X class="h-3 w-3" />
                </button>
            </span>
        </div>

        <div v-if="open" class="mt-1.5 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-lg">
            <div class="flex items-center gap-2 border-b border-slate-100 p-2">
                <div class="relative flex-1">
                    <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                    <input
                        ref="searchInput"
                        v-model="keyword"
                        type="text"
                        class="input !h-9 !py-1.5 !pl-9 text-sm"
                        placeholder="输入姓名 / 学号搜索"
                        autocomplete="off"
                    />
                </div>
                <button type="button" class="btn-ghost shrink-0 !px-2.5 !py-1.5 text-xs" @click="toggleAll">
                    {{ filteredAllSelected ? '取消全选' : '全选' }}
                </button>
            </div>
            <ul class="max-h-64 overflow-y-auto p-1">
                <li v-for="user in filtered" :key="user.id">
                    <button
                        type="button"
                        class="flex w-full items-center gap-2 rounded-lg px-2.5 py-2 text-left transition hover:bg-slate-50"
                        @click="toggle(user)"
                    >
                        <span
                            :class="[
                                'flex h-4 w-4 shrink-0 items-center justify-center rounded border',
                                isSelected(user) ? 'border-brand-600 bg-brand-600 text-white' : 'border-slate-300 bg-white',
                            ]"
                        >
                            <Check v-if="isSelected(user)" class="h-3 w-3" />
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-medium text-slate-700">{{ user.name }}</span>
                            <span class="mt-0.5 block truncate text-xs text-slate-400">{{ subtitle(user) || '未填写学号' }}</span>
                        </span>
                    </button>
                </li>
                <li v-if="!filtered.length" class="px-3 py-6 text-center text-xs text-slate-400">
                    没有匹配的学生
                </li>
            </ul>
        </div>
    </div>
</template>
