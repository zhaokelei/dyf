<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { HandHeart, Pencil, Plus, Tags, Trash2 } from 'lucide-vue-next';
import AuthenticatedLayout from '@/layouts/AuthenticatedLayout.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import Card from '@/components/ui/Card.vue';
import Badge from '@/components/ui/Badge.vue';
import EmptyState from '@/components/ui/EmptyState.vue';
import Modal from '@/components/ui/Modal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import Field from '@/components/ui/Field.vue';
import Button from '@/components/ui/Button.vue';

const props = defineProps({
    categories: { type: Array, default: () => [] },
    volunteerPrograms: { type: Array, default: () => [] },
});

const modalOpen = ref(false);
const editing = ref(null);
const deleteTarget = ref(null);
const actionLoading = ref(false);

const form = useForm({
    name: '',
    type: 'add',
    description: '',
    default_score: '',
    max_score: '',
    sort_order: 0,
    is_active: true,
});

const categories = computed(() => props.categories);
const volunteerCategory = computed(() => categories.value.find((item) => item.code === 'volunteer') ?? null);
const volunteerPrograms = computed(() => props.volunteerPrograms);

const programsOpen = ref(false);
const programFormOpen = ref(false);
const editingProgram = ref(null);
const deleteProgramTarget = ref(null);
const programActionLoading = ref(false);

const programForm = useForm({
    name: '',
    required_count: 1,
    bonus_score: '',
    sort_order: 0,
    is_active: true,
});

function openCreate() {
    editing.value = null;
    form.clearErrors();
    form.defaults({
        name: '',
        type: 'add',
        description: '',
        default_score: '',
        max_score: '',
        sort_order: 0,
        is_active: true,
    });
    form.reset();
    modalOpen.value = true;
}

function openEdit(category) {
    editing.value = category;
    form.clearErrors();
    form.defaults({
        name: category.name,
        type: category.type,
        description: category.description ?? '',
        default_score: category.default_score ?? '',
        max_score: category.max_score ?? '',
        sort_order: category.sort_order ?? 0,
        is_active: category.is_active,
    });
    form.reset();
    modalOpen.value = true;
}

function submit() {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            modalOpen.value = false;
        },
    };

    if (editing.value) {
        form.put(`/admin/categories/${editing.value.id}`, options);
    } else {
        form.post('/admin/categories', options);
    }
}

function destroy() {
    if (!deleteTarget.value) return;

    actionLoading.value = true;
    router.delete(`/admin/categories/${deleteTarget.value.id}`, {
        preserveScroll: true,
        onFinish: () => {
            actionLoading.value = false;
            deleteTarget.value = null;
        },
    });
}

function openPrograms() {
    programFormOpen.value = false;
    editingProgram.value = null;
    programForm.clearErrors();
    programsOpen.value = true;
}

function openProgramCreate() {
    editingProgram.value = null;
    programForm.clearErrors();
    programForm.defaults({
        name: '',
        required_count: 1,
        bonus_score: '',
        sort_order: (volunteerPrograms.value.at(-1)?.sort_order ?? 0) + 10,
        is_active: true,
    });
    programForm.reset();
    programFormOpen.value = true;
}

function openProgramEdit(program) {
    editingProgram.value = program;
    programForm.clearErrors();
    programForm.defaults({
        name: program.name,
        required_count: program.required_count,
        bonus_score: program.bonus_score,
        sort_order: program.sort_order ?? 0,
        is_active: program.is_active,
    });
    programForm.reset();
    programFormOpen.value = true;
}

function submitProgram() {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            programFormOpen.value = false;
            editingProgram.value = null;
        },
    };

    if (editingProgram.value) {
        programForm.put(`/admin/categories/volunteer-programs/${editingProgram.value.id}`, options);
    } else {
        programForm.post('/admin/categories/volunteer-programs', options);
    }
}

function destroyProgram() {
    if (!deleteProgramTarget.value) return;

    programActionLoading.value = true;
    router.delete(`/admin/categories/volunteer-programs/${deleteProgramTarget.value.id}`, {
        preserveScroll: true,
        onFinish: () => {
            programActionLoading.value = false;
            deleteProgramTarget.value = null;
        },
    });
}

function formatScore(value) {
    const number = Number(value ?? 0);
    return Number.isInteger(number) ? String(number) : number.toFixed(1);
}
</script>

<template>
    <Head title="类别管理" />

    <AuthenticatedLayout>
        <PageHeader title="类别管理" description="配置加分与扣分类别、参考分值与单次上限">
            <template #actions>
                <button type="button" class="btn-primary" @click="openCreate">
                    <Plus class="h-4 w-4" />
                    新增类别
                </button>
            </template>
        </PageHeader>

        <div class="mb-4 flex items-start gap-3 rounded-xl border border-brand-100 bg-brand-50/60 px-4 py-3 text-sm text-brand-800">
            <Tags class="mt-0.5 h-4 w-4 shrink-0" />
            <p class="leading-relaxed">
                学生申请时从启用的类别中选择；分值由学生填写、管理员审核时核定。
                <span class="font-medium">单次上限留空表示不限制</span>，扣分类别会按负分计入总分。
                志愿服务类别可点击右侧 <HandHeart class="inline h-3.5 w-3.5" /> 按钮维护具体项目：每个项目单独设置名称、需完成次数和完成后加分。
            </p>
        </div>

        <Card :padding="false">
            <div v-if="categories.length" class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>类别名称</th>
                            <th>类型</th>
                            <th class="hidden md:table-cell">说明</th>
                            <th class="text-right">参考分值</th>
                            <th class="text-right">单次上限</th>
                            <th class="text-right">排序</th>
                            <th>状态</th>
                            <th class="hidden lg:table-cell">使用情况</th>
                            <th class="text-right">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="category in categories" :key="category.id">
                            <td class="font-medium text-slate-800">
                                <span class="flex flex-wrap items-center gap-1.5">
                                    {{ category.name }}
                                    <span
                                        v-if="category.code === 'volunteer'"
                                        class="rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700 ring-1 ring-amber-200"
                                    >
                                        {{ volunteerPrograms.length }} 个项目
                                    </span>
                                </span>
                            </td>
                            <td><Badge :status="category.type" /></td>
                            <td class="hidden max-w-[260px] md:table-cell">
                                <span class="line-clamp-2 text-slate-500">{{ category.description || '—' }}</span>
                            </td>
                            <td class="text-right text-slate-600">{{ category.default_score ?? '—' }}</td>
                            <td class="text-right text-slate-600">{{ category.max_score ?? '不限' }}</td>
                            <td class="text-right text-slate-400">{{ category.sort_order }}</td>
                            <td><Badge :status="category.is_active ? 'active' : 'inactive'" /></td>
                            <td class="hidden whitespace-nowrap lg:table-cell">
                                <span class="text-xs text-slate-400">申请 {{ category.applications_count }} · 记录 {{ category.records_count }}</span>
                            </td>
                            <td>
                                <div class="flex items-center justify-end gap-1">
                                    <button
                                        v-if="category.code === 'volunteer'"
                                        type="button"
                                        class="btn-ghost !px-2.5 !py-1.5 !text-amber-700 hover:!bg-amber-50"
                                        title="志愿服务项目"
                                        @click="openPrograms"
                                    >
                                        <HandHeart class="h-4 w-4" />
                                    </button>
                                    <button type="button" class="btn-ghost !px-2.5 !py-1.5" title="编辑" @click="openEdit(category)">
                                        <Pencil class="h-4 w-4" />
                                    </button>
                                    <button type="button" class="btn-ghost !px-2.5 !py-1.5 hover:!text-rose-600" title="删除" @click="deleteTarget = category">
                                        <Trash2 class="h-4 w-4" />
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState v-else title="还没有配置类别" description="至少添加一个加分类别后才能接收申请">
                <button type="button" class="btn-primary" @click="openCreate">新增类别</button>
            </EmptyState>
        </Card>

        <Modal :open="modalOpen" :title="editing ? '编辑类别' : '新增类别'" @update:open="modalOpen = false">
            <form class="space-y-4" @submit.prevent="submit">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <Field label="类别名称" :error="form.errors.name" required>
                        <input v-model="form.name" type="text" maxlength="50" class="input" placeholder="如 校级活动" />
                    </Field>
                    <Field label="类型" :error="form.errors.type" required>
                        <select v-model="form.type" class="input">
                            <option value="add">加分</option>
                            <option value="deduct">扣分</option>
                        </select>
                    </Field>
                </div>

                <Field label="说明" :error="form.errors.description">
                    <textarea v-model="form.description" rows="3" maxlength="500" class="input resize-none" placeholder="说明该类别适用的活动范围" />
                </Field>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <Field label="参考分值" :error="form.errors.default_score" hint="选填，申请时自动带出">
                        <input v-model="form.default_score" type="number" min="0" step="0.5" inputmode="decimal" class="input" />
                    </Field>
                    <Field label="单次上限" :error="form.errors.max_score" hint="留空不限制，支持 0.5 分">
                        <input v-model="form.max_score" type="number" min="0.5" step="0.5" inputmode="decimal" class="input" />
                    </Field>
                    <Field label="排序" :error="form.errors.sort_order" hint="数字越小越靠前">
                        <input v-model="form.sort_order" type="number" min="0" class="input" />
                    </Field>
                </div>

                <label class="flex items-center gap-2 text-sm text-slate-600">
                    <input v-model="form.is_active" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-brand-600" />
                    启用类别
                </label>

                <div class="flex justify-end gap-2 border-t border-slate-100 pt-4">
                    <Button variant="secondary" @click="modalOpen = false">取消</Button>
                    <Button type="submit" :loading="form.processing">{{ editing ? '保存修改' : '创建类别' }}</Button>
                </div>
            </form>
        </Modal>

        <Modal
            :open="programsOpen"
            title="志愿服务项目"
            description="每个项目独立设置名称、需完成次数和完成后加分；学生申请志愿服务时按项目选择，本学期内独立计次"
            size="lg"
            @update:open="programsOpen = false"
        >
            <div class="space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs leading-relaxed text-slate-500">
                        项目达到“需完成次数”后，系统自动加“加分分值”分，并对该学生本学期关闭该项目申请；取消通过或删除通过记录会扣回对应奖励分。
                    </p>
                    <Button v-if="!programFormOpen" size="sm" @click="openProgramCreate">
                        <Plus class="h-4 w-4" />
                        添加项目
                    </Button>
                </div>

                <form
                    v-if="programFormOpen"
                    class="space-y-4 rounded-xl border border-slate-200 bg-slate-50/70 p-4"
                    @submit.prevent="submitProgram"
                >
                    <p class="text-sm font-semibold text-slate-800">{{ editingProgram ? '编辑志愿服务项目' : '添加志愿服务项目' }}</p>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Field label="项目名称" :error="programForm.errors.name" required>
                            <input v-model="programForm.name" type="text" maxlength="50" class="input" placeholder="如 校园文明引导" />
                        </Field>
                        <Field label="需完成次数" :error="programForm.errors.required_count" required hint="本学期内完成多少次">
                            <input v-model="programForm.required_count" type="number" min="1" max="50" step="1" inputmode="numeric" class="input" />
                        </Field>
                    </div>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <Field label="加分分值" :error="programForm.errors.bonus_score" required hint="完成后自动加多少分，支持 0.5 分">
                            <input v-model="programForm.bonus_score" type="number" min="0.5" max="1000" step="0.5" inputmode="decimal" class="input" />
                        </Field>
                        <Field label="排序" :error="programForm.errors.sort_order" hint="数字越小越靠前">
                            <input v-model="programForm.sort_order" type="number" min="0" class="input" />
                        </Field>
                        <label class="flex items-end gap-2 pb-2.5 text-sm text-slate-600">
                            <input v-model="programForm.is_active" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-brand-600" />
                            启用项目
                        </label>
                    </div>
                    <div class="flex justify-end gap-2">
                        <Button variant="secondary" size="sm" @click="programFormOpen = false">取消</Button>
                        <Button type="submit" size="sm" :loading="programForm.processing">
                            {{ editingProgram ? '保存修改' : '添加项目' }}
                        </Button>
                    </div>
                </form>

                <div v-if="volunteerPrograms.length" class="space-y-2">
                    <div
                        v-for="program in volunteerPrograms"
                        :key="program.id"
                        class="flex flex-col gap-3 rounded-xl border border-slate-200 px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-sm font-semibold text-slate-800">{{ program.name }}</span>
                                <Badge :status="program.is_active ? 'active' : 'inactive'" />
                            </div>
                            <p class="mt-1 text-xs text-slate-500">
                                完成 <span class="font-medium text-amber-700">{{ program.required_count }}</span> 次
                                · 自动加 <span class="font-medium text-emerald-700">{{ formatScore(program.bonus_score) }}</span> 分
                                · 排序 {{ program.sort_order }}
                            </p>
                            <p class="mt-0.5 text-[11px] text-slate-400">
                                申请 {{ program.applications_count }} 条 · 奖励记录 {{ program.bonus_records_count }} 条
                            </p>
                        </div>
                        <div class="flex shrink-0 items-center gap-1">
                            <button type="button" class="btn-ghost !px-2.5 !py-1.5" title="编辑" @click="openProgramEdit(program)">
                                <Pencil class="h-4 w-4" />
                            </button>
                            <button
                                type="button"
                                class="btn-ghost !px-2.5 !py-1.5 hover:!text-rose-600"
                                title="删除"
                                @click="deleteProgramTarget = program"
                            >
                                <Trash2 class="h-4 w-4" />
                            </button>
                        </div>
                    </div>
                </div>
                <EmptyState
                    v-else
                    title="还没有志愿服务项目"
                    description="添加项目后，学生申请志愿服务时即可选择对应项目并按项目规则计次加分"
                >
                    <button v-if="!programFormOpen" type="button" class="btn-primary" @click="openProgramCreate">添加项目</button>
                </EmptyState>

                <div class="flex justify-end border-t border-slate-100 pt-4">
                    <Button variant="secondary" @click="programsOpen = false">关闭</Button>
                </div>
            </div>
        </Modal>

        <ConfirmDialog
            :open="!!deleteTarget"
            title="删除类别"
            :message="`确认删除“${deleteTarget?.name ?? ''}”吗？已有申请或成绩的类别无法删除，可改为停用。`"
            confirm-text="确认删除"
            danger
            :loading="actionLoading"
            @update:open="deleteTarget = null"
            @confirm="destroy"
        />

        <ConfirmDialog
            :open="!!deleteProgramTarget"
            title="删除志愿服务项目"
            :message="`确认删除“${deleteProgramTarget?.name ?? ''}”吗？已有申请或奖励记录的项目无法删除，可改为停用。`"
            confirm-text="确认删除"
            danger
            :loading="programActionLoading"
            @update:open="deleteProgramTarget = null"
            @confirm="destroyProgram"
        />
    </AuthenticatedLayout>
</template>
