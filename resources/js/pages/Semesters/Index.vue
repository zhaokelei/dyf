<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { CalendarCheck2, CalendarRange, Pencil, Plus, Trash2 } from 'lucide-vue-next';
import AuthenticatedLayout from '@/layouts/AuthenticatedLayout.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import Card from '@/components/ui/Card.vue';
import EmptyState from '@/components/ui/EmptyState.vue';
import Modal from '@/components/ui/Modal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import Field from '@/components/ui/Field.vue';
import Button from '@/components/ui/Button.vue';

const props = defineProps({
    semesters: { type: Array, default: () => [] },
});

const modalOpen = ref(false);
const editing = ref(null);
const currentTarget = ref(null);
const deleteTarget = ref(null);
const actionLoading = ref(false);

const form = useForm({
    academic_year: '',
    term: 1,
    name: '',
    start_date: '',
    end_date: '',
    create_both: true,
    second_start_date: '',
    second_end_date: '',
});

const statusClasses = {
    current: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
    in_progress: 'bg-brand-50 text-brand-700 ring-brand-200',
    upcoming: 'bg-amber-50 text-amber-700 ring-amber-200',
    ended: 'bg-slate-100 text-slate-500 ring-slate-200',
    unscheduled: 'bg-rose-50 text-rose-600 ring-rose-200',
};

const grouped = computed(() => {
    const groups = {};
    props.semesters.forEach((semester) => {
        groups[semester.academic_year] = groups[semester.academic_year] ?? [];
        groups[semester.academic_year].push(semester);
    });

    return Object.entries(groups)
        .sort(([a], [b]) => b.localeCompare(a))
        .map(([year, items]) => ({
            year,
            semesters: [...items].sort((a, b) => a.term - b.term),
        }));
});

function autoName(year, term) {
    return `${year}学年${Number(term) === 1 ? '第一学期' : '第二学期'}`;
}

watch(
    () => [form.academic_year, form.term],
    () => {
        if (!editing.value) return;

        const oldAuto = autoName(editing.value.academic_year, editing.value.term);

        if (!form.name || form.name === oldAuto) {
            form.name = autoName(form.academic_year, form.term);
        }
    },
);

function openCreate() {
    editing.value = null;
    form.clearErrors();
    form.defaults({
        academic_year: '',
        term: 1,
        name: '',
        start_date: '',
        end_date: '',
        create_both: true,
        second_start_date: '',
        second_end_date: '',
    });
    form.reset();
    modalOpen.value = true;
}

function openEdit(semester) {
    editing.value = semester;
    form.clearErrors();
    form.defaults({
        academic_year: semester.academic_year,
        term: semester.term,
        name: semester.name,
        start_date: semester.start_date ?? '',
        end_date: semester.end_date ?? '',
        create_both: false,
        second_start_date: '',
        second_end_date: '',
    });
    form.reset();
    modalOpen.value = true;
}

function submit() {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            modalOpen.value = false;
            editing.value = null;
            form.reset();
        },
    };

    if (editing.value) {
        form.put(`/admin/semesters/${editing.value.id}`, options);
    } else {
        form.post('/admin/semesters', options);
    }
}

function setCurrent() {
    if (!currentTarget.value) return;

    actionLoading.value = true;
    router.post(`/admin/semesters/${currentTarget.value.id}/current`, {}, {
        preserveScroll: true,
        onFinish: () => {
            actionLoading.value = false;
            currentTarget.value = null;
        },
    });
}

function destroy() {
    if (!deleteTarget.value) return;

    actionLoading.value = true;
    router.delete(`/admin/semesters/${deleteTarget.value.id}`, {
        preserveScroll: true,
        onFinish: () => {
            actionLoading.value = false;
            deleteTarget.value = null;
        },
    });
}
</script>

<template>
    <Head title="学期管理" />

    <AuthenticatedLayout>
        <PageHeader title="学期管理" description="按学期记录成绩，学年成绩由两个学期汇总得出">
            <template #actions>
                <button type="button" class="btn-primary" @click="openCreate">
                    <Plus class="h-4 w-4" />
                    新增学期
                </button>
            </template>
        </PageHeader>

        <div class="mb-4 flex items-start gap-3 rounded-xl border border-brand-100 bg-brand-50/60 px-4 py-3 text-sm text-brand-800">
            <CalendarRange class="mt-0.5 h-4 w-4 shrink-0" />
            <p class="leading-relaxed">
                每个学年包含第一学期与第二学期，成绩分别保留；<span class="font-medium">当前学期</span>用于新申请与审核计分。
                查看历史学期数据时，点击页面右上角的学期下拉切换“查看学期”（不改变当前学期），或在各列表页的学期筛选中选择对应学期；
                需要学年成绩时，在排行榜或数据统计中选择“学年汇总”即可聚合两个学期。
            </p>
        </div>

        <div v-if="grouped.length" class="space-y-4">
            <Card v-for="group in grouped" :key="group.year" :padding="false" :title="`${group.year} 学年`" :description="`${group.semesters.length} 个学期`">
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>学期</th>
                                <th>起止日期</th>
                                <th>状态</th>
                                <th class="text-right">个人申请</th>
                                <th class="text-right">集体申请</th>
                                <th class="text-right">成绩记录</th>
                                <th class="text-right">操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="semester in group.semesters" :key="semester.id">
                                <td class="whitespace-nowrap font-medium text-slate-800">{{ semester.name }}</td>
                                <td class="whitespace-nowrap text-xs text-slate-500">
                                    {{ semester.start_date || '未设置' }} ~ {{ semester.end_date || '未设置' }}
                                </td>
                                <td>
                                    <span
                                        class="inline-flex items-center whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ring-1"
                                        :class="statusClasses[semester.status] ?? statusClasses.ended"
                                    >
                                        {{ semester.status_label }}
                                    </span>
                                </td>
                                <td class="text-right text-slate-600">{{ semester.applications }}</td>
                                <td class="text-right text-slate-600">{{ semester.groups }}</td>
                                <td class="text-right text-slate-600">{{ semester.records }}</td>
                                <td>
                                    <div class="flex items-center justify-end gap-1.5">
                                        <button
                                            type="button"
                                            class="btn-ghost !px-2.5 !py-1.5"
                                            title="编辑学期"
                                            @click="openEdit(semester)"
                                        >
                                            <Pencil class="h-4 w-4" />
                                        </button>
                                        <button
                                            v-if="!semester.is_current"
                                            type="button"
                                            class="btn-secondary !px-3 !py-1.5 text-xs"
                                            @click="currentTarget = semester"
                                        >
                                            <CalendarCheck2 class="h-3.5 w-3.5" />
                                            设为当前
                                        </button>
                                        <button
                                            v-if="!semester.is_current"
                                            type="button"
                                            class="btn-ghost !px-2.5 !py-1.5 hover:!text-rose-600"
                                            title="删除学期"
                                            @click="deleteTarget = semester"
                                        >
                                            <Trash2 class="h-4 w-4" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>
        </div>
        <Card v-else>
            <EmptyState title="尚未创建学期" description="创建学年与学期并设为当前后即可开始接收申请">
                <button type="button" class="btn-primary" @click="openCreate">新增学期</button>
            </EmptyState>
        </Card>

        <Modal
            :open="modalOpen"
            :title="editing ? '编辑学期' : '新增学期'"
            :description="editing ? '可修改学年、学期、名称与起止日期，不影响已有申请与成绩记录的归属' : '可一次创建该学年的两个学期，并分别设置起止日期'"
            @update:open="modalOpen = false"
        >
            <form class="space-y-4" @submit.prevent="submit">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <Field label="学年" :error="form.errors.academic_year" required hint="如 2026-2027，也支持 2026">
                        <input v-model="form.academic_year" type="text" placeholder="2026-2027" class="input" />
                    </Field>
                    <Field label="学期" :error="form.errors.term" required>
                        <select v-model.number="form.term" class="input" :disabled="!editing && form.create_both">
                            <option :value="1">第一学期</option>
                            <option :value="2">第二学期</option>
                        </select>
                    </Field>
                </div>

                <template v-if="editing">
                    <Field label="学期名称" :error="form.errors.name" hint="留空将按“学年 + 学期”自动生成，可自定义">
                        <input v-model="form.name" type="text" maxlength="60" class="input" placeholder="如 2026-2027学年第一学期" />
                    </Field>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Field label="开始日期" :error="form.errors.start_date" hint="用于判断学期状态：未开始 / 进行中 / 已结束">
                            <input v-model="form.start_date" type="date" class="input" />
                        </Field>
                        <Field label="结束日期" :error="form.errors.end_date" hint="需不早于开始日期，可留空">
                            <input v-model="form.end_date" type="date" class="input" />
                        </Field>
                    </div>

                    <div
                        v-if="editing.applications + editing.groups + editing.records > 0"
                        class="rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs leading-relaxed text-amber-700"
                    >
                        该学期已有 {{ editing.applications }} 条个人申请、{{ editing.groups }} 条集体申请、{{ editing.records }} 条成绩记录；修改学年、学期或名称只影响显示，不会改变已有数据归属。
                    </div>
                </template>

                <template v-else>
                    <label class="flex items-center gap-2 text-sm text-slate-600">
                        <input v-model="form.create_both" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-brand-600" />
                        同时创建该学年的第一、第二学期
                    </label>

                    <div v-if="form.create_both" class="space-y-3 rounded-xl border border-slate-200 bg-slate-50/70 p-3.5">
                        <p class="text-xs font-medium text-slate-600">第一学期起止日期</p>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <Field label="开始日期" :error="form.errors.start_date">
                                <input v-model="form.start_date" type="date" class="input" />
                            </Field>
                            <Field label="结束日期" :error="form.errors.end_date">
                                <input v-model="form.end_date" type="date" class="input" />
                            </Field>
                        </div>
                        <p class="pt-1 text-xs font-medium text-slate-600">第二学期起止日期</p>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <Field label="开始日期" :error="form.errors.second_start_date">
                                <input v-model="form.second_start_date" type="date" class="input" />
                            </Field>
                            <Field label="结束日期" :error="form.errors.second_end_date">
                                <input v-model="form.second_end_date" type="date" class="input" />
                            </Field>
                        </div>
                    </div>
                    <div v-else class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Field label="开始日期" :error="form.errors.start_date">
                            <input v-model="form.start_date" type="date" class="input" />
                        </Field>
                        <Field label="结束日期" :error="form.errors.end_date">
                            <input v-model="form.end_date" type="date" class="input" />
                        </Field>
                    </div>
                    <p class="text-xs leading-relaxed text-slate-400">
                        起止日期可留空，创建后仍可在学期管理中编辑补充；未设置日期的非当前学期状态显示为“未设置日期”。
                    </p>
                </template>

                <div class="flex justify-end gap-2 border-t border-slate-100 pt-4">
                    <Button variant="secondary" @click="modalOpen = false">取消</Button>
                    <Button type="submit" :loading="form.processing">{{ editing ? '保存修改' : '创建学期' }}</Button>
                </div>
            </form>
        </Modal>

        <ConfirmDialog
            :open="!!currentTarget"
            title="设为当前学期"
            :message="`确认将 ${currentTarget?.name ?? ''} 设为当前学期吗？之后的申请默认记入该学期。`"
            confirm-text="确认设置"
            :loading="actionLoading"
            @update:open="currentTarget = null"
            @confirm="setCurrent"
        />

        <ConfirmDialog
            :open="!!deleteTarget"
            title="删除学期"
            :message="`确认删除 ${deleteTarget?.name ?? ''} 吗？已有申请或成绩的学期无法删除。`"
            confirm-text="确认删除"
            danger
            :loading="actionLoading"
            @update:open="deleteTarget = null"
            @confirm="destroy"
        />
    </AuthenticatedLayout>
</template>
