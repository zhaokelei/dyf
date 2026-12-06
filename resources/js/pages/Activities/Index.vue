<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft, CalendarRange, Megaphone, PlayCircle, StopCircle, Users } from 'lucide-vue-next';
import AuthenticatedLayout from '@/layouts/AuthenticatedLayout.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import Card from '@/components/ui/Card.vue';
import EmptyState from '@/components/ui/EmptyState.vue';
import Pagination from '@/components/ui/Pagination.vue';
import Field from '@/components/ui/Field.vue';
import Button from '@/components/ui/Button.vue';
import { formatDate } from '@/lib/format';

const props = defineProps({
    activities: { type: Object, required: true },
    categories: { type: Array, default: () => [] },
    semester: { type: Object, default: null },
    classNames: { type: Array, default: () => [] },
    today: { type: String, default: '' },
});

const form = useForm({
    title: '',
    category_id: '',
    score: '',
    applied_on: props.today,
    deadline: '',
    description: '',
});

const togglingId = ref(null);

const selectedCategory = computed(
    () => props.categories.find((item) => String(item.id) === String(form.category_id)) ?? null,
);

function pickCategory() {
    if (selectedCategory.value?.default_score) {
        form.score = selectedCategory.value.default_score;
    }
}

function submit() {
    form.post('/admin/activities', {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            form.applied_on = props.today;
        },
    });
}

function toggle(item) {
    togglingId.value = item.id;
    router.post(`/admin/activities/${item.id}/toggle`, {}, {
        preserveScroll: true,
        onFinish: () => {
            togglingId.value = null;
        },
    });
}

function statusInfo(item) {
    if (item.status !== 'open') {
        return ['已停止', 'bg-slate-100 text-slate-500 ring-slate-200'];
    }

    if (item.deadline && item.deadline < props.today) {
        return ['已截止', 'bg-amber-50 text-amber-700 ring-amber-200'];
    }

    return ['申请中', 'bg-emerald-50 text-emerald-700 ring-emerald-200'];
}
</script>

<template>
    <Head title="发布活动" />

    <AuthenticatedLayout>
        <PageHeader
            title="发布活动"
            description="发布后，你所管辖班级的学生可在提交申请时一键选择该活动，类别、名称、日期与分值由你统一设置，学生不能自行修改"
        >
            <template #actions>
                <Link href="/admin/review" class="btn-secondary">
                    <ArrowLeft class="h-4 w-4" />
                    返回审核中心
                </Link>
            </template>
        </PageHeader>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <Card class="min-w-0 lg:col-span-2" title="发布新活动" :description="semester ? `当前学期：${semester.name}` : '系统尚未设置当前学期'">
                <div class="space-y-4">
                    <Field label="活动名称" :error="form.errors.title" required hint="学生申请时显示该名称">
                        <input v-model="form.title" type="text" maxlength="200" class="input" placeholder="例如：2026 年秋季校园志愿服务日" />
                    </Field>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Field label="活动类别" :error="form.errors.category_id" required hint="决定加分归类与上限">
                            <select v-model="form.category_id" class="input" @change="pickCategory">
                                <option value="">请选择类别</option>
                                <option v-for="category in categories" :key="category.id" :value="category.id">
                                    {{ category.name }}
                                </option>
                            </select>
                        </Field>
                        <Field
                            label="活动分值"
                            :error="form.errors.score"
                            required
                            :hint="selectedCategory?.max_score ? `该类别单次最多 ${selectedCategory.max_score} 分` : '支持 0.5 分'"
                        >
                            <div class="relative">
                                <input v-model="form.score" type="number" min="0.5" step="0.5" inputmode="decimal" class="input !pr-10" placeholder="例如 2" />
                                <span class="absolute right-3.5 top-1/2 -translate-y-1/2 text-xs text-slate-400">分</span>
                            </div>
                        </Field>
                    </div>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Field label="活动日期" :error="form.errors.applied_on" required hint="计入成绩的活动日期">
                            <input v-model="form.applied_on" type="date" :max="today" class="input" />
                        </Field>
                        <Field label="申请截止日期" :error="form.errors.deadline" hint="可选，到期后学生不能再申请">
                            <input v-model="form.deadline" type="date" :min="form.applied_on" class="input" />
                        </Field>
                    </div>

                    <Field label="活动说明" :error="form.errors.description" hint="可选，向学生说明活动内容与要求">
                        <textarea v-model="form.description" rows="3" maxlength="500" class="input resize-none" placeholder="填写活动说明（可选）" />
                    </Field>

                    <div class="flex justify-end">
                        <Button size="lg" :loading="form.processing" :disabled="!semester || !classNames.length" @click="submit">
                            <Megaphone class="h-4 w-4" />
                            发布活动
                        </Button>
                    </div>
                </div>
            </Card>

            <div class="space-y-4">
                <Card title="发布范围">
                    <dl class="space-y-3 text-sm">
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-slate-500">当前学期</dt>
                            <dd class="max-w-[65%] truncate text-right font-medium text-slate-800">{{ semester?.name ?? '未设置' }}</dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-slate-500">管辖班级</dt>
                            <dd class="font-medium text-slate-800">{{ classNames.length }} 个</dd>
                        </div>
                    </dl>
                    <div v-if="classNames.length" class="mt-3 flex flex-wrap gap-1.5">
                        <span v-for="name in classNames" :key="name" class="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600">
                            {{ name }}
                        </span>
                    </div>
                    <p v-else class="mt-3 rounded-xl bg-amber-50 px-3.5 py-3 text-xs leading-relaxed text-amber-700">
                        你的账号尚未分配管辖班级，暂时无法发布活动，请联系学院管理员。
                    </p>
                    <p class="mt-3 rounded-xl bg-slate-50 px-3.5 py-3 text-xs leading-relaxed text-slate-500">
                        学生只能申请、不能修改活动信息；该活动产生的申请仅由你审核。
                    </p>
                </Card>

                <Card title="发布说明">
                    <ul class="space-y-2 text-xs leading-relaxed text-slate-500">
                        <li>· 活动发布后立即生效，学生可在“提交申请”页看到并一键申请。</li>
                        <li>· 每位学生同一活动只能申请一次，需上传证明材料。</li>
                        <li>· 停止申请不会影响已提交的申请，你仍可继续审核。</li>
                        <li>· 活动日期会计入学生德育分记录，请按实际活动日期填写。</li>
                    </ul>
                </Card>
            </div>
        </div>

        <Card class="mt-4" title="我发布的活动" :description="`共 ${activities.total ?? 0} 个`" :padding="false">
            <div v-if="activities.data.length">
                <div class="divide-y divide-slate-100 px-4 md:hidden">
                    <div v-for="item in activities.data" :key="item.id" class="py-3.5">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="text-sm font-semibold text-slate-800">{{ item.title }}</span>
                            <span :class="['inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset', statusInfo(item)[1]]">
                                {{ statusInfo(item)[0] }}
                            </span>
                        </div>
                        <p class="mt-0.5 text-xs text-slate-500">
                            {{ item.category?.name }} · {{ item.score }} 分 · 活动日期 {{ formatDate(item.applied_on) }}
                        </p>
                        <p class="mt-0.5 text-xs text-slate-400">
                            <Users class="mr-1 inline h-3 w-3" />{{ item.applications_count }} 人申请
                            <span v-if="item.deadline"> · 截止 {{ formatDate(item.deadline) }}</span>
                        </p>
                        <p v-if="item.description" class="mt-1 line-clamp-2 text-xs leading-relaxed text-slate-400">{{ item.description }}</p>
                        <div class="mt-2 flex flex-wrap items-center gap-2">
                            <Link :href="`/admin/activities/${item.id}`" class="btn-secondary !px-3 !py-1.5 text-xs">
                                <Users class="h-3.5 w-3.5" />
                                申请人 {{ item.applications_count }}
                            </Link>
                            <button
                                type="button"
                                class="btn-secondary !px-3 !py-1.5 text-xs"
                                :disabled="togglingId === item.id"
                                @click="toggle(item)"
                            >
                                <component :is="item.status === 'open' ? StopCircle : PlayCircle" class="h-3.5 w-3.5" />
                                {{ item.status === 'open' ? '停止申请' : '重新开放' }}
                            </button>
                        </div>
                    </div>
                </div>

                <div class="table-wrap hidden md:block">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>活动名称</th>
                                <th>类别</th>
                                <th class="text-right">分值</th>
                                <th class="hidden lg:table-cell">活动日期</th>
                                <th class="hidden lg:table-cell">截止日期</th>
                                <th class="text-right">申请人数</th>
                                <th>状态</th>
                                <th class="text-right">操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in activities.data" :key="item.id">
                                <td>
                                    <p class="max-w-[280px] truncate font-medium text-slate-800">{{ item.title }}</p>
                                    <p v-if="item.description" class="max-w-[280px] truncate text-xs text-slate-400">{{ item.description }}</p>
                                </td>
                                <td class="whitespace-nowrap text-slate-600">{{ item.category?.name }}</td>
                                <td class="text-right font-semibold text-slate-800">{{ item.score }}</td>
                                <td class="hidden whitespace-nowrap text-slate-500 lg:table-cell">{{ formatDate(item.applied_on) }}</td>
                                <td class="hidden whitespace-nowrap text-slate-500 lg:table-cell">{{ item.deadline ? formatDate(item.deadline) : '不限' }}</td>
                                <td class="text-right text-slate-600">{{ item.applications_count }}</td>
                                <td>
                                    <span :class="['inline-flex items-center whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset', statusInfo(item)[1]]">
                                        {{ statusInfo(item)[0] }}
                                    </span>
                                </td>
                                <td class="text-right">
                                    <div class="flex items-center justify-end gap-1.5">
                                        <Link :href="`/admin/activities/${item.id}`" class="btn-ghost !px-3 !py-1.5 text-xs">
                                            <Users class="h-3.5 w-3.5" />
                                            申请人
                                        </Link>
                                        <button
                                            type="button"
                                            class="btn-secondary !px-3 !py-1.5 text-xs"
                                            :disabled="togglingId === item.id"
                                            @click="toggle(item)"
                                        >
                                            <component :is="item.status === 'open' ? StopCircle : PlayCircle" class="h-3.5 w-3.5" />
                                            {{ item.status === 'open' ? '停止申请' : '重新开放' }}
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div v-else class="p-5">
                <EmptyState title="尚未发布活动" description="填写上方表单发布第一个活动后，学生即可在申请时看到" />
            </div>

            <Pagination :paginator="activities" @change="(url) => router.get(url, {}, { preserveScroll: true })" />
        </Card>
    </AuthenticatedLayout>
</template>
